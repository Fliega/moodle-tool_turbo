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

namespace tool_turbo\local\profiler;

/**
 * Low overhead sampling profiler for page requests.
 *
 * A configurable share of page views (default 1 %) records one row at footer time:
 * server time so far, database reads and writes, time spent in the database and peak
 * memory. Admins can switch on "profile my requests" for a debugging session, which
 * samples every page they open.
 *
 * Attribution works by page type and owning component (mod_quiz, block_x, local_y), which
 * is what Moodle can measure without instrumenting every callback. Rows hold no user
 * data: no user id, no query string.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bottleneck_profiler {
    /**
     * Whether the current request should be sampled.
     *
     * @return bool
     */
    public static function should_sample(): bool {
        if (!get_config('tool_turbo', 'profiler')) {
            return false;
        }
        if (
            isloggedin() && get_user_preferences('tool_turbo_profileme', 0)
                && has_capability('tool/turbo:benchmark', \context_system::instance())
        ) {
            return true;
        }
        $rate = max(0.0, min(100.0, (float)get_config('tool_turbo', 'samplerate')));
        return $rate > 0 && (mt_rand(1, 10000) <= (int)round($rate * 100));
    }

    /**
     * Records the current request.
     *
     * @param \moodle_page $page
     */
    public static function record(\moodle_page $page): void {
        global $DB;
        // Not $PERF->starttime: this is the text form of microtime(), with the fraction first.
        $start = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
        $pagetype = \core_text::substr(self::without_numbers((string)$page->pagetype, '-'), 0, 100);
        $path = $page->has_set_url() ? parse_url((string)$page->url->out_as_local_url(false), PHP_URL_PATH) : '';
        $path = self::without_numbers((string)$path, '/');
        $DB->insert_record('tool_turbo_telemetry', (object)[
            'pagetype' => $pagetype,
            'component' => self::component_of($pagetype),
            'urlpath' => \core_text::substr($path, 0, 255),
            'ttfbms' => (int)round((microtime(true) - (float)$start) * 1000),
            'dbreads' => (int)$DB->perf_get_reads(),
            'dbwrites' => (int)$DB->perf_get_writes(),
            'dbtimems' => (int)round($DB->perf_get_queries_time() * 1000),
            'memorypeakmb' => (int)round(memory_get_peak_usage(true) / 1048576),
            'hostname' => system_info::hostname(),
            'timecreated' => time(),
        ]);
    }

    /**
     * Replaces the numbers in an address or a page type by 0.
     *
     * Addresses such as /user/123/profile name a person, and so does a page type that Moodle derives from them. The profiler
     * must not know who was there.
     *
     * @param string $text
     * @param string $separator Sign between the parts, / or -.
     * @return string
     */
    private static function without_numbers(string $text, string $separator): string {
        return preg_replace('~' . $separator . '\d+(?=' . $separator . '|$)~', $separator . '0', $text);
    }

    /**
     * Cleans the numbers out of what earlier versions have stored.
     */
    public static function clean_stored_numbers(): void {
        global $DB;
        foreach (['urlpath' => '/', 'pagetype' => '-'] as $column => $separator) {
            // Each address once: a busy site has many rows, but few different addresses.
            $values = $DB->get_fieldset_sql("SELECT DISTINCT $column FROM {tool_turbo_telemetry}");
            foreach ($values as $value) {
                $clean = self::without_numbers($value, $separator);
                if ($clean !== $value) {
                    $DB->set_field('tool_turbo_telemetry', $column, $clean, [$column => $value]);
                }
            }
        }
    }

    /**
     * Owning component of a page type: mod-quiz-attempt is mod_quiz, course-view-topics is core_course.
     *
     * @param string $pagetype
     * @return string
     */
    public static function component_of(string $pagetype): string {
        $parts = explode('-', $pagetype);
        if (
            count($parts) >= 2 && in_array($parts[0], ['mod', 'block', 'local', 'report', 'tool', 'theme', 'format', 'admin',
                'enrol', 'auth', 'qtype', 'gradereport'], true)
        ) {
            if ($parts[0] === 'admin' && ($parts[1] ?? '') === 'tool' && isset($parts[2])) {
                return 'tool_' . $parts[2];
            }
            if ($parts[0] === 'grade' || $parts[0] === 'gradereport') {
                return 'gradereport_' . $parts[1];
            }
            return $parts[0] . '_' . $parts[1];
        }
        return 'core_' . ($parts[0] ?: 'unknown');
    }

    /**
     * Slowest page types of a period, with percentiles worked out in PHP to stay portable.
     *
     * @param int $since
     * @param int $limit
     * @return array[]
     */
    public static function slow_pages(int $since, int $limit = 15): array {
        global $DB;
        $rows = $DB->get_records_sql("SELECT pagetype, component, COUNT(1) AS samples, AVG(ttfbms) AS avgms,
                                             MAX(ttfbms) AS maxms, AVG(dbreads) AS avgreads, AVG(dbwrites) AS avgwrites,
                                             AVG(dbtimems) AS avgdbms, AVG(memorypeakmb) AS avgmem
                                        FROM {tool_turbo_telemetry}
                                       WHERE timecreated > ?
                                    GROUP BY pagetype, component
                                    ORDER BY AVG(ttfbms) DESC", [$since], 0, $limit);
        $out = [];
        foreach ($rows as $row) {
            $times = $DB->get_fieldset_select(
                'tool_turbo_telemetry',
                'ttfbms',
                'pagetype = ? AND timecreated > ?',
                [$row->pagetype, $since]
            );
            sort($times);
            // The slowest sample until there are more than twenty: a lower one could lie below the average.
            $p95 = $times ? (int)$times[(int)ceil(0.95 * count($times)) - 1] : 0;
            $avgms = (float)$row->avgms;
            $out[] = [
                'pagetype' => $row->pagetype,
                'component' => $row->component,
                'samples' => (int)$row->samples,
                'avgms' => (int)round($avgms),
                'p95ms' => $p95,
                'maxms' => (int)$row->maxms,
                'avgreads' => (int)round((float)$row->avgreads),
                'avgwrites' => (int)round((float)$row->avgwrites),
                'dbshare' => $avgms > 0 ? (int)round(100 * (float)$row->avgdbms / $avgms) : 0,
                'avgmem' => (int)round((float)$row->avgmem),
            ];
        }
        return $out;
    }

    /**
     * Components ranked by total server time they cause, the "who is slowing us down" view.
     *
     * @param int $since
     * @param int $limit
     * @return array[]
     */
    public static function slow_components(int $since, int $limit = 10): array {
        global $DB;
        $rows = $DB->get_records_sql("SELECT component, COUNT(1) AS samples, SUM(ttfbms) AS totalms, AVG(ttfbms) AS avgms
                                        FROM {tool_turbo_telemetry}
                                       WHERE timecreated > ?
                                    GROUP BY component
                                    ORDER BY SUM(ttfbms) DESC", [$since], 0, $limit);
        $grand = max(1, (int)$DB->get_field_sql('SELECT SUM(ttfbms) FROM {tool_turbo_telemetry} WHERE timecreated > ?', [$since]));
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'component' => $row->component,
                'samples' => (int)$row->samples,
                'avgms' => (int)round((float)$row->avgms),
                'share' => (int)round(100 * (int)$row->totalms / $grand),
            ];
        }
        return $out;
    }
}
