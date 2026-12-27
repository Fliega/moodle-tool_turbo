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

/**
 * Audits storage bloat and prunes what core does not already clean.
 *
 * Moodle cleans many things itself (task logs after task_logretention, old drafts, the
 * file trash, sessions). Turbo does not repeat that work; the audit shows where those core
 * settings are off or generous. Active pruning, in small batches during quiet windows:
 *  - standard log rows older than Turbo's own retention, only when the core log lifetime
 *    is "never delete" and the admin set a Turbo retention;
 *  - files in $CFG->tempdir older than seven days, which core only removes on purge.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bloat_cleaner {
    /** @var int Log rows deleted per statement. */
    private const LOG_BATCH = 5000;

    /**
     * Storage audit.
     *
     * @return array
     */
    public static function audit(): array {
        global $DB, $CFG;
        $loglifetime = (int)get_config('logstore_standard', 'loglifetime');
        $haslog = $DB->get_manager()->table_exists('logstore_standard_log');
        $oldest = $haslog ? (int)$DB->get_field_sql('SELECT MIN(timecreated) FROM {logstore_standard_log}') : 0;
        $result = [
            'logrows' => $haslog ? db_tuner::approximate_rows('logstore_standard_log') : 0,
            'logoldestdays' => $oldest ? (int)floor((time() - $oldest) / DAYSECS) : 0,
            'loglifetime' => $loglifetime,
            'tasklogretention' => (int)($CFG->task_logretention ?? 0),
            'tasklogrows' => db_tuner::approximate_rows('task_log'),
            'drafts' => $DB->count_records_select('files', "component = 'user' AND filearea = 'draft' AND filename <> '.'"),
            'sessions' => $DB->count_records('sessions'),
            'tempmb' => self::dir_size_mb($CFG->tempdir ?? ($CFG->dataroot . '/temp'), 20000),
            'trashmb' => self::dir_size_mb($CFG->trashdir ?? ($CFG->dataroot . '/trashdir'), 20000),
            'turboretention' => (int)get_config('tool_turbo', 'logretention'),
        ];
        \tool_turbo\local\findings::store('bloat', $result);
        return $result;
    }

    /**
     * Prunes within a time budget.
     *
     * @param int $budget Seconds.
     * @return array{logrows: int, tempfiles: int}
     */
    public static function prune(int $budget = 300): array {
        global $DB, $CFG;
        $deadline = time() + $budget;
        $deleted = ['logrows' => 0, 'tempfiles' => 0];

        $days = (int)get_config('tool_turbo', 'logretention');
        $corelifetime = (int)get_config('logstore_standard', 'loglifetime');
        if ($days > 0 && $corelifetime === 0 && $DB->get_manager()->table_exists('logstore_standard_log')) {
            $cutoff = time() - $days * DAYSECS;
            while (time() < $deadline && !task_governor::should_pause()) {
                $ids = $DB->get_fieldset_select(
                    'logstore_standard_log',
                    'id',
                    'timecreated < ?',
                    [$cutoff],
                    'id ASC',
                    0,
                    self::LOG_BATCH
                );
                if (!$ids) {
                    break;
                }
                [$insql, $params] = $DB->get_in_or_equal($ids);
                $DB->delete_records_select('logstore_standard_log', "id $insql", $params);
                $deleted['logrows'] += count($ids);
            }
        }

        $tempdir = $CFG->tempdir ?? ($CFG->dataroot . '/temp');
        // Never earlier than the site itself would do it.
        $cutoff = time() - max(7 * DAYSECS, (int)($CFG->tempdatafoldercleanup ?? 0) * HOURSECS);
        if (is_dir($tempdir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $tempdir,
                \FilesystemIterator::SKIP_DOTS
            ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($iterator as $item) {
                if (time() >= $deadline) {
                    break;
                }
                if ($item->isFile() && $item->getMTime() < $cutoff && !str_contains($item->getPathname(), '/tool_turbo_')) {
                    if (@unlink($item->getPathname())) {
                        $deleted['tempfiles']++;
                    }
                }
            }
        }
        if ($deleted['logrows'] || $deleted['tempfiles']) {
            \tool_turbo\event\data_pruned::fire(null, $deleted);
        }
        return $deleted;
    }

    /**
     * Approximate size of a directory, stopping after a number of files.
     *
     * @param string $dir
     * @param int $maxfiles
     * @return float
     */
    public static function dir_size_mb(string $dir, int $maxfiles): float {
        if (!is_dir($dir)) {
            return 0.0;
        }
        $bytes = 0;
        $count = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $item) {
                if ($item->isFile()) {
                    $bytes += $item->getSize();
                }
                if (++$count >= $maxfiles) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            return 0.0;
        }
        return round($bytes / 1048576, 1);
    }
}
