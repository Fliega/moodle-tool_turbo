<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace tool_turbo\local\engine;

use tool_turbo\local\remediation\snapshot_manager;

/**
 * Exam Shield: quiet background, warm caches and a capacity check for high stakes exams.
 *
 * Arming a window:
 *  1. Checks headroom: Redis free memory, database connections in use versus the limit,
 *     free OPcache memory, current load. Problems are shown before the exam, not during it.
 *  2. Pauses heavy scheduled tasks (backups, analytics, badges, search indexing, Turbo's own
 *     media and maintenance tasks). Each pause goes through snapshot_manager, so the exact
 *     previous state comes back afterwards, including tasks an admin had disabled before.
 *  3. Queues a pre-warm of the exam courses: course cache, quiz settings and question data.
 *
 * Windows are armed and disarmed on time by the exam_shield_watch task (every minute), so
 * an admin can schedule the shield days ahead. Disarming restores the paused tasks, unless
 * another window is still active: that window then takes over and restores them at its end.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exam_shield {
    /** @var string[] Tasks paused by default. Admins can change the list. */
    public const DEFAULT_TASKS = [
        '\core\task\automated_backup_task',
        '\core\task\analytics_cleanup_task',
        '\tool_analytics\task\train_models',
        '\tool_analytics\task\predict_models',
        '\core\task\badges_cron_task',
        '\core\task\badges_message_task',
        '\core\task\search_index_task',
        '\core\task\search_optimize_task',
        '\core\task\stats_cron_task',
        '\core\task\question_stats_cleanup_task',
        '\logstore_standard\task\cleanup_task',
        '\tool_turbo\task\media_optimization',
        '\tool_turbo\task\adaptive_maintenance',
    ];

    /** @var int Space for the comma separated course ids of a window. */
    public const COURSEIDS_LENGTH = 1333;

    /**
     * Whether a window is active right now.
     *
     * @return bool
     */
    public static function is_active(): bool {
        global $DB;
        // One indexed lookup; cheap enough to run before every batch without caching.
        return $DB->record_exists('tool_turbo_exam_windows', ['status' => 'active']);
    }

    /**
     * Schedules a window.
     *
     * @param string $name
     * @param int[] $courseids
     * @param int $timestart
     * @param int $timeend
     * @return int Window id.
     */
    public static function schedule(string $name, array $courseids, int $timestart, int $timeend): int {
        global $DB;
        if ($timeend <= $timestart) {
            throw new \moodle_exception('errorwindow', 'tool_turbo');
        }
        $courseids = array_values(array_filter(
            array_map('intval', $courseids),
            static fn($id) => $id > 0 && $DB->record_exists('course', ['id' => $id])
        ));
        if (strlen(implode(',', $courseids)) > self::COURSEIDS_LENGTH) {
            throw new \moodle_exception('errorwindowcourses', 'tool_turbo');
        }
        $now = time();
        $id = (int)$DB->insert_record('tool_turbo_exam_windows', (object)[
            'name' => \core_text::substr(clean_param($name, PARAM_RAW_TRIMMED), 0, 255),
            'courseids' => implode(',', $courseids),
            'timestart' => $timestart,
            'timeend' => $timeend,
            'status' => 'scheduled',
            'userid' => snapshot_manager::actor(),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        \tool_turbo\event\exam_window_scheduled::fire($id, ['timestart' => $timestart, 'timeend' => $timeend,
            'courses' => count($courseids)]);
        return $id;
    }

    /**
     * Windows for the overview: active ones, then all scheduled ones by start time, then the latest past ones.
     *
     * @param int $past Number of past windows.
     * @return \stdClass[]
     */
    public static function listing(int $past = 30): array {
        global $DB;
        $table = 'tool_turbo_exam_windows';
        $open = "status IN ('active', 'scheduled')";
        return array_merge(
            array_values($DB->get_records_select($table, $open, null, 'status ASC, timestart ASC, id ASC')),
            array_values($DB->get_records_select($table, "NOT ($open)", null, 'timestart DESC, id DESC', '*', 0, $past))
        );
    }

    /**
     * Deletes a window that has not started yet. Active or past windows stay for the record.
     *
     * @param int $windowid
     * @return bool Whether a window was deleted.
     */
    public static function delete(int $windowid): bool {
        return self::exclusively(static function () use ($windowid): bool {
            global $DB;
            $window = $DB->get_record('tool_turbo_exam_windows', ['id' => $windowid, 'status' => 'scheduled']);
            if (!$window) {
                return false;
            }
            if (!empty($window->batchid)) {
                // A start that broke off has paused some tasks already.
                self::restore_tasks($window->batchid);
            }
            $DB->delete_records('tool_turbo_exam_windows', ['id' => $windowid]);
            \tool_turbo\event\exam_window_deleted::fire($windowid);
            return true;
        });
    }

    /**
     * Runs one change of the windows at a time.
     *
     * Cron and a person can start the same window in the same second. The record of the paused tasks would then be lost, and the
     * tasks would stay paused after the exam.
     *
     * @param callable $change
     * @return mixed What the change returns.
     * @throws \moodle_exception When another change takes too long.
     */
    private static function exclusively(callable $change): mixed {
        $lock = \core\lock\lock_config::get_lock_factory('tool_turbo')->get_lock('exam_shield', 10);
        if (!$lock) {
            throw new \moodle_exception('errorshieldbusy', 'tool_turbo');
        }
        try {
            return $change();
        } finally {
            $lock->release();
        }
    }

    /**
     * Arms a window now: headroom check, task pause, pre-warm.
     *
     * @param int $windowid
     * @return array Headroom report.
     */
    public static function arm(int $windowid): array {
        return self::exclusively(static fn() => self::arm_now($windowid));
    }

    /**
     * Arms a window, see arm().
     *
     * @param int $windowid
     * @return array Headroom result.
     */
    private static function arm_now(int $windowid): array {
        global $DB;
        $window = $DB->get_record('tool_turbo_exam_windows', ['id' => $windowid]);
        if (!$window || !in_array($window->status, ['scheduled', 'active'], true)) {
            throw new \moodle_exception('errorwindowchanged', 'tool_turbo');
        }
        if ($window->status === 'active') {
            return json_decode((string)$window->headroom, true) ?: [];
        }
        $headroom = self::headroom();
        // Stored before the first task is paused: after a crash, the next try finds the tasks that are paused already.
        $batch = $window->batchid ?: snapshot_manager::new_batch();
        $DB->set_field('tool_turbo_exam_windows', 'batchid', $batch, ['id' => $window->id]);
        $paused = 0;
        foreach (self::tasks_to_pause() as $classname) {
            $task = \core\task\manager::get_scheduled_task($classname);
            if (!$task || $task->get_disabled()) {
                continue;
            }
            try {
                snapshot_manager::apply('task_state', $classname, ['disabled' => true], 'exam_shield', $batch);
                $paused++;
            } catch (\Throwable $e) {
                $headroom['warnings'][] = ['string' => 'headroom_taskfailed', 'a' => $classname];
            }
        }
        $DB->update_record('tool_turbo_exam_windows', (object)[
            'id' => $window->id,
            'status' => 'active',
            'headroom' => json_encode($headroom),
            'timestart' => min((int)$window->timestart, time()),
            'timemodified' => time(),
        ]);
        $courseids = array_filter(array_map('intval', explode(',', (string)$window->courseids)));
        if ($courseids) {
            $warm = new \tool_turbo\task\exam_prewarm();
            $warm->set_custom_data(['courseids' => array_values($courseids)]);
            \core\task\manager::queue_adhoc_task($warm, true);
        }
        \tool_turbo\local\findings::store('headroom', $headroom);
        \cache::make('tool_turbo', 'status')->delete('dashboard');
        \tool_turbo\event\exam_shield_armed::fire((int)$window->id, ['pausedtasks' => $paused,
            'headroomok' => !empty($headroom['ok'])]);
        return $headroom;
    }

    /**
     * Disarms a window and restores the paused tasks, or hands them to another active window.
     *
     * @param int $windowid
     * @param bool $cancelled True when stopped early by an admin.
     * @return bool False when the window is over already or was deleted.
     */
    public static function disarm(int $windowid, bool $cancelled = false): bool {
        return self::exclusively(static fn() => self::disarm_now($windowid, $cancelled));
    }

    /**
     * Disarms a window, see disarm().
     *
     * @param int $windowid
     * @param bool $cancelled
     * @return bool
     */
    private static function disarm_now(int $windowid, bool $cancelled): bool {
        global $DB;
        $window = $DB->get_record('tool_turbo_exam_windows', ['id' => $windowid]);
        if (!$window || !in_array($window->status, ['scheduled', 'active'], true)) {
            return false;
        }
        if (!empty($window->batchid)) {
            $others = $DB->get_records_select(
                'tool_turbo_exam_windows',
                "status = 'active' AND id <> ?",
                [$window->id],
                'timeend DESC, id DESC',
                'id, batchid',
                0,
                1
            );
            $other = reset($others);
            if ($other && !empty($other->batchid)) {
                $DB->set_field(
                    'tool_turbo_snapshots',
                    'batchid',
                    $other->batchid,
                    ['batchid' => $window->batchid, 'reverted' => 0]
                );
            } else {
                self::restore_tasks($window->batchid);
            }
        }
        $DB->update_record('tool_turbo_exam_windows', (object)[
            'id' => $window->id,
            'status' => $cancelled ? 'cancelled' : 'finished',
            'timeend' => $cancelled ? min((int)$window->timeend, time()) : (int)$window->timeend,
            'timemodified' => time(),
        ]);
        \cache::make('tool_turbo', 'status')->delete('dashboard');
        \tool_turbo\event\exam_shield_disarmed::fire((int)$window->id, ['reason' => $cancelled ? 'cancelled' : 'ended']);
        return true;
    }

    /**
     * Restores the paused tasks of a batch, newest change first.
     *
     * One task that cannot be restored, for example because its plugin was removed, must not keep the
     * others paused. Its change stays in the list of the Command Center.
     *
     * @param string $batchid
     */
    private static function restore_tasks(string $batchid): void {
        global $DB;
        foreach ($DB->get_records('tool_turbo_snapshots', ['batchid' => $batchid, 'reverted' => 0], 'id DESC') as $snapshot) {
            try {
                snapshot_manager::revert((int)$snapshot->id);
            } catch (\Throwable $e) {
                debugging('tool_turbo: could not restore ' . $snapshot->target . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Arms due windows and disarms ended ones. Called every minute.
     *
     * @return array{armed: int, disarmed: int}
     */
    public static function tick(): array {
        global $DB;
        $now = time();
        $armed = 0;
        $disarmed = 0;
        // A planned window with a batch is one whose start broke off. It has paused tasks as well.
        $ended = $DB->get_records_select(
            'tool_turbo_exam_windows',
            "timeend <= ? AND (status = 'active' OR (status = 'scheduled' AND batchid IS NOT NULL))",
            [$now]
        );
        foreach ($ended as $w) {
            try {
                self::disarm((int)$w->id);
                $disarmed++;
            } catch (\Throwable $e) {
                // The other windows still get their turn; this one is tried again in the next minute.
                debugging('tool_turbo: could not disarm window ' . $w->id . ': ' . $e->getMessage());
            }
        }
        // An active window always ends, but with Turbo switched off no other one starts.
        $due = !get_config('tool_turbo', 'enabled') ? [] : $DB->get_records_select(
            'tool_turbo_exam_windows',
            "status = 'scheduled' AND timestart <= ? AND timeend > ?",
            [$now, $now]
        );
        foreach ($due as $w) {
            try {
                self::arm((int)$w->id);
                $armed++;
            } catch (\Throwable $e) {
                debugging('tool_turbo: could not arm window ' . $w->id . ': ' . $e->getMessage());
            }
        }
        // Windows that ended while cron was down never ran: mark them so they do not arm late.
        $DB->set_field_select('tool_turbo_exam_windows', 'status', 'finished', "status = 'scheduled' AND timeend <= ?", [$now]);
        return ['armed' => $armed, 'disarmed' => $disarmed];
    }

    /**
     * Capacity check before an exam.
     *
     * @return array{ok: bool, checks: array[], warnings: array[]}
     */
    public static function headroom(): array {
        $checks = [];
        $warnings = [];

        $op = \tool_turbo\local\profiler\system_info::web_runtime()['opcache'] ?? null;
        if ($op && $op['enabled']) {
            $ok = $op['memorymb'] === 0 || $op['freemb'] >= max(16, $op['memorymb'] * 0.1);
            $checks[] = ['name' => 'headroom_opcache', 'value' => $op['freemb'] . ' MB', 'ok' => $ok];
        } else if ($op) {
            $checks[] = ['name' => 'headroom_opcache', 'value' => '-', 'ok' => false];
        }

        foreach (redis_guardian::status() as $redis) {
            $ok = $redis['reachable'] && ($redis['maxmemorymb'] === 0 || $redis['usedpercent'] < 70);
            $checks[] = ['name' => 'headroom_redis', 'value' => $redis['label'] . ': '
                . ($redis['reachable'] ? $redis['usedpercent'] . ' %' : get_string('unreachable', 'tool_turbo')), 'ok' => $ok];
        }

        $db = self::db_connections();
        if ($db !== null) {
            $ok = $db['max'] === 0 || $db['used'] / max(1, $db['max']) < 0.6;
            $checks[] = ['name' => 'headroom_dbconnections', 'value' => $db['used'] . ' / ' . $db['max'], 'ok' => $ok];
        }

        $load = \tool_turbo\local\profiler\system_info::load_per_core();
        if ($load !== null) {
            $checks[] = ['name' => 'headroom_load', 'value' => (string)$load, 'ok' => $load < 0.5];
        }
        foreach ($checks as $check) {
            if (!$check['ok']) {
                $warnings[] = ['string' => $check['name'] . '_warn', 'a' => $check['value']];
            }
        }
        return ['ok' => !$warnings, 'checks' => $checks, 'warnings' => $warnings, 'time' => time()];
    }

    /**
     * Database connections in use and the configured maximum.
     *
     * @return array{used: int, max: int}|null
     */
    public static function db_connections(): ?array {
        global $DB;
        try {
            if ($DB->get_dbfamily() === 'postgres') {
                $max = (int)$DB->get_field_sql('SHOW max_connections');
                $used = (int)$DB->get_field_sql('SELECT COUNT(1) FROM pg_stat_activity');
                return ['used' => $used, 'max' => $max];
            }
            if ($DB->get_dbfamily() === 'mysql') {
                $max = $DB->get_record_sql("SHOW VARIABLES LIKE 'max_connections'");
                $used = $DB->get_record_sql("SHOW STATUS LIKE 'Threads_connected'");
                return ['used' => (int)($used->value ?? 0), 'max' => (int)($max->value ?? 0)];
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * Configured tasks to pause, only those that exist on this site.
     *
     * @return string[]
     */
    public static function tasks_to_pause(): array {
        $raw = get_config('tool_turbo', 'examtasks');
        $list = $raw === false ? self::DEFAULT_TASKS : preg_split('/\R/', (string)$raw);
        $out = [];
        foreach ($list as $line) {
            $class = '\\' . ltrim(trim($line), '\\');
            // The clock of the windows must go on, or no window would ever end.
            if ($class === '\\' || $class === '\tool_turbo\task\exam_shield_watch') {
                continue;
            }
            if (\core\task\manager::get_scheduled_task($class)) {
                $out[] = $class;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Pre-warms the courses of an exam: course cache, quiz settings, question data.
     *
     * @param int[] $courseids
     * @return array{courses: int, quizzes: int, questions: int}
     */
    public static function prewarm(array $courseids): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/question/engine/lib.php');
        $quizzes = 0;
        $questions = 0;
        foreach ($courseids as $courseid) {
            if (!$DB->record_exists('course', ['id' => $courseid])) {
                continue;
            }
            $modinfo = get_fast_modinfo($courseid);
            foreach ($modinfo->get_instances_of('quiz') as $cm) {
                $quizzes++;
                $qids = $DB->get_fieldset_sql("SELECT DISTINCT qv.questionid
                                                 FROM {quiz_slots} qs
                                                 JOIN {question_references} qr ON qr.itemid = qs.id
                                                      AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
                                                 JOIN {question_versions} qv ON qv.questionbankentryid = qr.questionbankentryid
                                                WHERE qs.quizid = ?", [$cm->instance]);
                foreach ($qids as $qid) {
                    try {
                        \question_bank::load_question_data((int)$qid);
                        $questions++;
                    } catch (\Throwable $e) {
                        continue;
                    }
                }
            }
        }
        return ['courses' => count($courseids), 'quizzes' => $quizzes, 'questions' => $questions];
    }
}
