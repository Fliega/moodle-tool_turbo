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
 * Gives images their original back that an earlier version changed wrongly, 200 per run.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class repair_images extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_repair_images', 'tool_turbo');
    }

    /**
     * Looks at one batch and queues the next, later when the server is busy.
     */
    public function execute() {
        raise_memory_limit(MEMORY_HUGE);
        $data = $this->get_custom_data();
        $untilid = (int)($data->untilid ?? PHP_INT_MAX);
        $next = \tool_turbo\local\engine\media_optimizer::repair((int)($data->afterid ?? 0), $untilid);
        if ($next !== null) {
            $task = new self();
            $task->set_custom_data(['afterid' => $next, 'untilid' => $untilid]);
            if (\tool_turbo\local\engine\task_governor::should_pause()) {
                mtrace('tool_turbo: the server is busy, the images wait for ten minutes.');
                $task->set_next_run_time(time() + 10 * MINSECS);
            }
            \core\task\manager::queue_adhoc_task($task);
        }
    }
}
