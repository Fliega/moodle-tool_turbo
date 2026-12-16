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
 * Runs the benchmark and the audits requested from the dashboard.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_benchmark extends \core\task\adhoc_task {

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_run_benchmark', 'tool_turbo');
    }

    /**
     * Runs the selected engines in audit mode.
     */
    public function execute() {
        $data = $this->get_custom_data();
        $engines = (array)($data->engines ?? ['benchmark', 'sessions', 'database', 'bloat', 'redis']);
        \tool_turbo\local\engine\orchestrator::run($engines, true, static function(string $engine, $r) {
            mtrace("tool_turbo: {$engine} done.");
        });
    }
}
