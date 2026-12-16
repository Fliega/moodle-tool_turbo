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

namespace tool_turbo\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Live status for the Command Center: queued jobs, latest score, Exam Shield state.
 *
 * The dashboard polls this while jobs it started are queued, so admins see a job finish
 * without reloading the page.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_status extends external_api {

    /**
     * No parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * Returns the status.
     *
     * @return array
     */
    public static function execute(): array {
        global $DB;
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('tool/turbo:view', $context);
        $latest = $DB->get_records('tool_turbo_benchmarks', null, 'timecreated DESC', 'id, score, timecreated', 0, 1);
        $latest = $latest ? reset($latest) : null;
        $queued = 0;
        foreach (['warm_caches', 'run_benchmark', 'exam_prewarm'] as $task) {
            $queued += count(\core\task\manager::get_adhoc_tasks('\\tool_turbo\\task\\' . $task));
        }
        return [
            'score' => $latest ? (int)$latest->score : -1,
            'scoretime' => $latest ? (int)$latest->timecreated : 0,
            'queued' => $queued,
            'shieldactive' => \tool_turbo\local\engine\exam_shield::is_active(),
            'warm' => \tool_turbo\local\engine\cache_warmer::is_ready(),
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'score' => new external_value(PARAM_INT, 'Latest score, -1 without benchmark'),
            'scoretime' => new external_value(PARAM_INT, 'Time of the latest benchmark'),
            'queued' => new external_value(PARAM_INT, 'Turbo jobs waiting for cron'),
            'shieldactive' => new external_value(PARAM_BOOL, 'Exam Shield active'),
            'warm' => new external_value(PARAM_BOOL, 'This node is warm for the current revisions'),
        ]);
    }
}
