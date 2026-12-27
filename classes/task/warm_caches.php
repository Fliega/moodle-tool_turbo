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
 * Warms caches after a purge, a theme change or on request.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class warm_caches extends \core\task\adhoc_task {
    /**
     * Queues a warm-up, merging with one already waiting.
     *
     * @param string[] $stages
     * @param string $requestedby Server that has cold caches, when that is the reason.
     */
    public static function queue(array $stages, string $requestedby = ''): void {
        $task = new self();
        $task->set_custom_data(['stages' => array_values($stages)] + ($requestedby === '' ? [] : ['requestedby' => $requestedby]));
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_warm_caches', 'tool_turbo');
    }

    /**
     * Runs the warm-up.
     */
    public function execute() {
        $data = $this->get_custom_data();
        $stages = array_values(array_intersect(\tool_turbo\local\engine\cache_warmer::STAGES, (array)($data->stages ?? [])));
        $result = \tool_turbo\local\engine\cache_warmer::warm(
            $stages ?: \tool_turbo\local\engine\cache_warmer::STAGES,
            null,
            static function (string $stage, array $r) {
                mtrace("tool_turbo: warm {$stage}: " . ($r['ok'] ? 'ok' : 'failed') . ' ' . (string)$r['detail']);
            },
            (string)($data->requestedby ?? '')
        );
        mtrace('tool_turbo: warm-up finished in ' . $result['seconds'] . ' s.');
    }
}
