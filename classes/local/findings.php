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

namespace tool_turbo\local;

/**
 * Stores and reads the latest result of each audit.
 *
 * Audits (database schema, Redis, sessions, bloat, warm-up runs, Exam Shield headroom) run
 * in tasks and the CLI. The dashboard only reads their stored result, so no page view
 * ever waits for an audit. Only the last 20 results per kind are kept.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class findings {
    /** @var int Results kept per kind. */
    private const KEEP = 20;

    /**
     * Stores a result.
     *
     * @param string $kind database, redis, sessions, bloat, warm, headroom, media.
     * @param array $data
     */
    public static function store(string $kind, array $data): void {
        global $DB;
        $DB->insert_record('tool_turbo_findings', (object)[
            'kind' => $kind,
            'hostname' => profiler\system_info::hostname(),
            'data' => json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR),
            'timecreated' => time(),
        ]);
        $ids = $DB->get_fieldset_select('tool_turbo_findings', 'id', 'kind = ? ORDER BY timecreated DESC, id DESC', [$kind]);
        if (count($ids) > self::KEEP) {
            $DB->delete_records_list('tool_turbo_findings', 'id', array_slice($ids, self::KEEP));
        }
        \cache::make('tool_turbo', 'status')->delete('dashboard');
    }

    /**
     * Latest result of a kind, with its time under "_time".
     *
     * @param string $kind
     * @return array|null
     */
    public static function latest(string $kind): ?array {
        global $DB;
        $rows = $DB->get_records('tool_turbo_findings', ['kind' => $kind], 'timecreated DESC, id DESC', '*', 0, 1);
        if (!$rows) {
            return null;
        }
        return self::decode(reset($rows));
    }

    /**
     * Results of a kind from all servers since a time, newest first.
     *
     * @param string $kind
     * @param int $since
     * @return array[] As returned by latest().
     */
    public static function since(string $kind, int $since): array {
        global $DB;
        return array_values(array_map(self::decode(...), $DB->get_records_select(
            'tool_turbo_findings',
            'kind = ? AND timecreated > ?',
            [$kind, $since],
            'timecreated DESC, id DESC'
        )));
    }

    /**
     * The result of a record, with its time and server.
     *
     * @param \stdClass $row
     * @return array
     */
    private static function decode(\stdClass $row): array {
        $data = json_decode($row->data, true) ?: [];
        $data['_time'] = (int)$row->timecreated;
        $data['_host'] = $row->hostname;
        return $data;
    }
}
