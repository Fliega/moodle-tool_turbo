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

use tool_turbo\local\profiler\system_info;

/**
 * Traffic learner and load circuit breaker for all Turbo background work.
 *
 * Learning: once a day the governor counts log events per hour for the last 30 days and
 * averages them per weekday and hour in the site timezone. The quietest quarter of the
 * week becomes the maintenance window. Counting uses one indexed range query per hour, so
 * it works the same on every database and never scans the whole log table at once.
 *
 * Circuit breaker: before every batch, engines call should_pause(). It returns true when
 * the load per core or the PHP memory use is above the admin limits, or while Exam
 * Shield is active. Engines then stop and continue on their next run.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class task_governor {
    /** @var int Days of history used for learning. */
    public const HISTORY_DAYS = 30;

    /**
     * Load per core above which background work waits. Anything that is no number counts as not set.
     *
     * @return float
     */
    public static function load_limit(): float {
        return (float)get_config('tool_turbo', 'maxloadpercore') ?: 0.8;
    }

    /**
     * Whether background work should stop right now.
     *
     * @param bool $ignoreshield True for work that is part of Exam Shield itself (the pre-warm).
     * @return bool
     */
    public static function should_pause(bool $ignoreshield = false): bool {
        $limit = self::load_limit();
        $load = system_info::load_per_core();
        if ($load !== null && $load > $limit) {
            return true;
        }
        $memlimit = system_info::ini_bytes(ini_get('memory_limit'));
        if ($memlimit > 0 && memory_get_usage(true) > $memlimit * 0.8) {
            return true;
        }
        return !$ignoreshield && exam_shield::is_active();
    }

    /**
     * Whether the current hour is a maintenance window.
     *
     * Admins can force fixed hours instead of learned ones; before the first learning run
     * the night hours 1:00 to 5:00 are used.
     *
     * @param int|null $time
     * @return bool
     */
    public static function in_quiet_window(?int $time = null): bool {
        global $DB;
        $time = $time ?? time();
        $date = new \DateTime('@' . $time);
        $date->setTimezone(\core_date::get_server_timezone_object());
        $dow = (int)$date->format('w');
        $hour = (int)$date->format('G');

        $mode = (string)(get_config('tool_turbo', 'windowmode') ?: 'learned');
        if ($mode === 'fixed') {
            $start = (int)get_config('tool_turbo', 'windowstart');
            $end = (int)get_config('tool_turbo', 'windowend');
            return $start <= $end ? ($hour >= $start && $hour < $end) : ($hour >= $start || $hour < $end);
        }
        $row = $DB->get_record('tool_turbo_traffic_map', ['dayofweek' => $dow, 'hourofday' => $hour], 'quiet');
        if (!$row) {
            return $hour >= 1 && $hour < 5;
        }
        return (bool)$row->quiet;
    }

    /**
     * Rebuilds the weekly traffic map from the standard log.
     *
     * @param callable|null $progress
     * @return array 7 x 24 matrix of averages.
     */
    public static function learn(?callable $progress = null): array {
        global $DB;
        $tz = \core_date::get_server_timezone_object();
        $end = (int)(floor(time() / HOURSECS) * HOURSECS);
        $start = $end - self::HISTORY_DAYS * DAYSECS;
        $sums = array_fill(0, 7, array_fill(0, 24, 0));
        $counts = array_fill(0, 7, array_fill(0, 24, 0));
        $haslog = $DB->get_manager()->table_exists('logstore_standard_log');

        for ($t = $start; $t < $end; $t += HOURSECS) {
            $date = new \DateTime('@' . $t);
            $date->setTimezone($tz);
            $dow = (int)$date->format('w');
            $hour = (int)$date->format('G');
            $events = $haslog ? $DB->count_records_select(
                'logstore_standard_log',
                'timecreated >= ? AND timecreated < ?',
                [$t, $t + HOURSECS]
            ) : 0;
            $sums[$dow][$hour] += $events;
            $counts[$dow][$hour]++;
            if ($progress && $hour === 0) {
                $progress($date->format('Y-m-d'));
            }
        }

        $averages = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $averages[$d][$h] = $counts[$d][$h] ? (int)round($sums[$d][$h] / $counts[$d][$h]) : 0;
            }
        }
        $flat = array_merge(...$averages);
        sort($flat);
        // Quietest quarter of the week, at least 4 and at most 6 hours per day so every day has a window.
        $threshold = $flat[(int)floor(count($flat) * 0.25)];
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        for ($d = 0; $d < 7; $d++) {
            $order = $averages[$d];
            asort($order);
            $quietest = array_slice(array_keys($order), 0, 4, true);
            for ($h = 0; $h < 24; $h++) {
                $quiet = ($averages[$d][$h] <= $threshold && count(array_filter(
                    $averages[$d],
                    static fn($v) => $v <= $threshold
                )) <= 6) || in_array($h, $quietest, true);
                $row = $DB->get_record('tool_turbo_traffic_map', ['dayofweek' => $d, 'hourofday' => $h]);
                $data = (object)['dayofweek' => $d, 'hourofday' => $h, 'avgrequests' => $averages[$d][$h],
                    'quiet' => $quiet ? 1 : 0, 'timemodified' => $now];
                if ($row) {
                    $data->id = $row->id;
                    $data->avgload = $row->avgload;
                    $DB->update_record('tool_turbo_traffic_map', $data);
                } else {
                    $data->avgload = 0;
                    $DB->insert_record('tool_turbo_traffic_map', $data);
                }
            }
        }
        $transaction->allow_commit();
        return $averages;
    }

    /**
     * Records the load seen right now into the map, as a moving average.
     */
    public static function sample_load(): void {
        global $DB;
        $load = system_info::load_per_core();
        if ($load === null) {
            return;
        }
        $date = new \DateTime('now', \core_date::get_server_timezone_object());
        $row = $DB->get_record('tool_turbo_traffic_map', ['dayofweek' => (int)$date->format('w'),
            'hourofday' => (int)$date->format('G')]);
        if ($row) {
            $DB->set_field(
                'tool_turbo_traffic_map',
                'avgload',
                round(((float)$row->avgload * 0.8) + ($load * 0.2), 2),
                ['id' => $row->id]
            );
        }
    }

    /**
     * The traffic map for the heat map view.
     *
     * @return array[] 7 rows of 24 cells: avgrequests, avgload, quiet.
     */
    public static function heatmap(): array {
        global $DB;
        $grid = [];
        for ($d = 0; $d < 7; $d++) {
            for ($h = 0; $h < 24; $h++) {
                $grid[$d][$h] = ['avgrequests' => 0, 'avgload' => 0.0, 'quiet' => false];
            }
        }
        foreach ($DB->get_records('tool_turbo_traffic_map') as $row) {
            $grid[(int)$row->dayofweek][(int)$row->hourofday] = ['avgrequests' => (int)$row->avgrequests,
                'avgload' => (float)$row->avgload, 'quiet' => (bool)$row->quiet];
        }
        return $grid;
    }
}
