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
 * Arms and disarms Exam Shield windows on time.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam_shield_watch extends \core\task\scheduled_task {

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_exam_shield_watch', 'tool_turbo');
    }

    /**
     * Runs the shield clock.
     */
    public function execute() {
        $result = \tool_turbo\local\engine\exam_shield::tick();
        if ($result['armed'] || $result['disarmed']) {
            mtrace("tool_turbo: Exam Shield armed {$result['armed']}, disarmed {$result['disarmed']} window(s).");
        }
        \tool_turbo\local\engine\task_governor::sample_load();
    }
}
