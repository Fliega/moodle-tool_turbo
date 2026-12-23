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
 * Prevents Redis memory exhaustion and eviction storms.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class redis_health_guard extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_redis_health_guard', 'tool_turbo');
    }

    /**
     * Runs one guard pass when Redis is in use.
     */
    public function execute() {
        if (
            !get_config('tool_turbo', 'enabled') || !get_config('tool_turbo', 'redisguard')
                || !\tool_turbo\local\profiler\cache_inventory::redis_endpoints()
        ) {
            return;
        }
        $result = \tool_turbo\local\engine\redis_guardian::guard();
        if ($result['demoted']) {
            mtrace('tool_turbo: Redis under pressure, moved to disk: ' . implode(', ', $result['demoted']));
        }
        if ($result['restored']) {
            mtrace('tool_turbo: Redis calm again, restored: ' . implode(', ', $result['restored']));
        }
    }
}
