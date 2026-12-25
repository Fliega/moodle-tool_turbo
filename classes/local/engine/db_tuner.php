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
 * Database schema check, bloat inspection and safe maintenance.
 *
 * Missing indexes: the installed schema is compared with every component's install.xml
 * through Moodle's own check_database_schema(), the same check as
 * admin/cli/check_database_schema.php. Turbo never adds indexes itself: an index Moodle
 * does not know about breaks later upgrades. It reports what is missing and how to fix it.
 *
 * Bloat: table and index sizes plus free space (MySQL, MariaDB) or dead tuples (PostgreSQL)
 * of the Moodle tables, largest first.
 *
 * Maintenance in quiet windows only, smallest tables first, with a size cap:
 *  - ANALYZE refreshes planner statistics, cheap and safe.
 *  - OPTIMIZE TABLE (MySQL) or VACUUM (PostgreSQL, never VACUUM FULL) only when enabled,
 *    because OPTIMIZE rebuilds the table.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class db_tuner {
    /** @var string[] Tables that grow fastest on busy sites. */
    public const HOT_TABLES = ['logstore_standard_log', 'course_modules_completion', 'grade_grades', 'grade_grades_history',
        'question_attempts', 'question_attempt_steps', 'question_attempt_step_data', 'files', 'sessions', 'task_log',
        'events_queue', 'notifications', 'messages', 'quiz_attempts', 'user_lastaccess', 'context', 'cache_flags'];

    /**
     * Runs the schema check and the bloat inspection and stores the finding.
     *
     * @return array
     */
    public static function audit(): array {
        $schema = self::schema_check();
        $tables = self::table_stats();
        $result = [
            'missingindexes' => $schema['missingindexes'],
            'issues' => $schema['issues'],
            'tables' => array_slice($tables, 0, 25),
            'dbfamily' => self::family(),
        ];
        \tool_turbo\local\findings::store('database', $result);
        return $result;
    }

    /**
     * Compares the database with the install.xml files.
     *
     * @return array{missingindexes: int, issues: array[]}
     */
    public static function schema_check(): array {
        global $DB;
        $dbman = $DB->get_manager();
        $schema = $dbman->get_install_xml_schema();
        $errors = $dbman->check_database_schema($schema, ['extracolumns' => false, 'changedcolumns' => false,
            'missingindexes' => true, 'extraindexes' => false]);
        $issues = [];
        $missing = 0;
        foreach ($errors as $table => $list) {
            foreach ($list as $error) {
                $issues[] = ['table' => $table, 'message' => \core_text::substr((string)$error, 0, 400),
                    'hot' => in_array($table, self::HOT_TABLES, true)];
                if (stripos((string)$error, 'index') !== false) {
                    $missing++;
                }
            }
        }
        usort($issues, static fn($a, $b) => $b['hot'] <=> $a['hot']);
        return ['missingindexes' => $missing, 'issues' => array_slice($issues, 0, 100)];
    }

    /**
     * Size and bloat per Moodle table, largest first.
     *
     * @return array[] table, rows, datamb, indexmb, freemb, deadtuples, lastmaintenance.
     */
    public static function table_stats(): array {
        global $DB, $CFG;
        $prefix = $CFG->prefix;
        $out = [];
        try {
            if (self::family() === 'mysql') {
                $rows = $DB->get_records_sql(
                    "SELECT table_name AS tname, table_rows AS trows, data_length AS dlen,
                                                     index_length AS ilen, data_free AS dfree
                                                FROM information_schema.tables
                                               WHERE table_schema = DATABASE() AND table_name LIKE ?",
                    [$DB->sql_like_escape($prefix) . '%']
                );
                foreach ($rows as $row) {
                    $out[] = ['table' => substr($row->tname, strlen($prefix)), 'rows' => (int)$row->trows,
                        'datamb' => round($row->dlen / 1048576, 1), 'indexmb' => round($row->ilen / 1048576, 1),
                        'freemb' => round($row->dfree / 1048576, 1), 'deadtuples' => 0, 'lastmaintenance' => ''];
                }
            } else if (self::family() === 'postgres') {
                $rows = $DB->get_records_sql("SELECT relname AS tname, n_live_tup AS trows, n_dead_tup AS dead,
                                                     pg_table_size(relid) AS dlen, pg_indexes_size(relid) AS ilen,
                                                     GREATEST(last_vacuum, last_autovacuum) AS lastvac
                                                FROM pg_stat_user_tables
                                               WHERE relname LIKE ?", [$DB->sql_like_escape($prefix) . '%']);
                foreach ($rows as $row) {
                    $out[] = ['table' => substr($row->tname, strlen($prefix)), 'rows' => (int)$row->trows,
                        'datamb' => round($row->dlen / 1048576, 1), 'indexmb' => round($row->ilen / 1048576, 1),
                        'freemb' => 0, 'deadtuples' => (int)$row->dead, 'lastmaintenance' => (string)$row->lastvac];
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        usort($out, static fn($a, $b) => ($b['datamb'] + $b['indexmb']) <=> ($a['datamb'] + $a['indexmb']));
        return $out;
    }

    /**
     * Number of rows without counting a large table.
     *
     * Small tables are counted. For larger ones the range of the ids is used, which the primary key answers at once.
     * It is slightly too high when single rows were deleted.
     *
     * @param string $table
     * @param int $exact Tables with up to this many rows are counted.
     * @return int
     */
    public static function approximate_rows(string $table, int $exact = 10000): int {
        global $DB;
        $rows = count($DB->get_records($table, null, 'id', 'id', 0, $exact + 1));
        if ($rows <= $exact) {
            return $rows;
        }
        $range = $DB->get_record_sql('SELECT MIN(id) AS lowest, MAX(id) AS highest FROM {' . $table . '}');
        return (int)$range->highest - (int)$range->lowest + 1;
    }

    /**
     * Runs ANALYZE, and OPTIMIZE or VACUUM when enabled, on tables below the size cap.
     *
     * @param int $budget Seconds available.
     * @return array{analysed: string[], optimised: string[], skipped: string[]}
     */
    public static function maintain(int $budget = 600): array {
        global $DB, $CFG;
        $deadline = time() + $budget;
        $maxmb = (int)(get_config('tool_turbo', 'dbmaxtablemb') ?: 2048);
        $optimise = (bool)get_config('tool_turbo', 'dboptimize');
        $known = array_flip($DB->get_tables(false));
        $tables = array_filter(self::table_stats(), static fn($t) => isset($known[$t['table']]));
        usort($tables, static fn($a, $b) => ($a['datamb'] + $a['indexmb']) <=> ($b['datamb'] + $b['indexmb']));
        $done = ['analysed' => [], 'optimised' => [], 'skipped' => []];
        foreach ($tables as $t) {
            if (time() >= $deadline || task_governor::should_pause()) {
                break;
            }
            $name = $t['table'];
            if (!preg_match('/^[a-z0-9_]+$/', $name) || ($t['datamb'] + $t['indexmb']) > $maxmb) {
                $done['skipped'][] = $name;
                continue;
            }
            $full = $CFG->prefix . $name;
            try {
                if (self::family() === 'postgres') {
                    $needsvacuum = $optimise && $t['deadtuples'] > max(1000, $t['rows'] * 0.2);
                    $DB->execute(($needsvacuum ? 'VACUUM ANALYZE ' : 'ANALYZE ') . $full);
                    $done[$needsvacuum ? 'optimised' : 'analysed'][] = $name;
                } else {
                    $needsoptimise = $optimise && $t['freemb'] > max(50, ($t['datamb'] + $t['indexmb']) * 0.2);
                    $DB->execute(($needsoptimise ? 'OPTIMIZE TABLE ' : 'ANALYZE TABLE ') . $full);
                    $done[$needsoptimise ? 'optimised' : 'analysed'][] = $name;
                }
            } catch (\Throwable $e) {
                $done['skipped'][] = $name;
            }
        }
        if ($done['analysed'] || $done['optimised']) {
            \tool_turbo\event\database_maintained::fire(null, ['analysed' => count($done['analysed']),
                'optimised' => count($done['optimised']), 'skipped' => count($done['skipped'])]);
        }
        return $done;
    }

    /**
     * Database family: mysql, postgres or other.
     *
     * @return string
     */
    private static function family(): string {
        global $DB;
        $family = $DB->get_dbfamily();
        return in_array($family, ['mysql', 'postgres'], true) ? $family : 'other';
    }
}
