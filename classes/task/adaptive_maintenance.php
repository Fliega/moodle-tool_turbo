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

namespace tool_turbo\task;

/**
 * Database maintenance, pruning and audits, only inside quiet windows.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class adaptive_maintenance extends \core\task\scheduled_task {

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_adaptive_maintenance', 'tool_turbo');
    }

    /**
     * Does the work of the hour when it is quiet; otherwise only prunes old telemetry.
     */
    public function execute() {
        global $DB;
        $days = max(1, (int)(get_config('tool_turbo', 'telemetrydays') ?: 30));
        $DB->delete_records_select('tool_turbo_telemetry', 'timecreated < ?', [time() - $days * DAYSECS]);
        if (!get_config('tool_turbo', 'enabled')) {
            return;
        }
        if (!\tool_turbo\local\engine\task_governor::in_quiet_window()) {
            mtrace('tool_turbo: not a quiet window, maintenance skipped.');
            return;
        }
        $result = \tool_turbo\local\engine\orchestrator::run(['benchmark', 'sessions', 'database', 'bloat', 'dbmaintain',
            'prune']);
        foreach ($result as $engine => $outcome) {
            mtrace("tool_turbo: {$engine} " . (is_array($outcome) && isset($outcome['status']) ? $outcome['status'] : 'done'));
        }
    }
}
