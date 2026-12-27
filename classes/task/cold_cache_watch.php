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

use tool_turbo\local\engine\cache_warmer;
use tool_turbo\local\findings;
use tool_turbo\local\profiler\system_info;

/**
 * Notices purged caches by a changed theme or JS revision and queues a warm-up.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cold_cache_watch extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_cold_cache_watch', 'tool_turbo');
    }

    /**
     * Queues a warm-up when this node is not warm for the current revisions.
     *
     * The task runs on whichever node cron picks. On clusters each node should also run
     * cli/warm_node.php at boot, which the README explains, because a scheduled task cannot
     * choose the node it runs on.
     */
    public function execute() {
        if (!get_config('tool_turbo', 'enabled') || !get_config('tool_turbo', 'autowarm')) {
            return;
        }
        if (!cache_warmer::is_ready()) {
            $here = system_info::hostname();
            foreach (findings::since('warm', time() - HOURSECS) as $last) {
                // Each server counts for itself. Any of them may have run the warm-up that this one asked for.
                $own = $last['_host'] === $here || ($last['requestedby'] ?? '') === $here;
                if ($own && !$last['ready'] && ($last['key'] ?? '') === cache_warmer::revision_key()) {
                    // For example a server that cannot reach its own public address. It would fail every two minutes.
                    mtrace('tool_turbo: the last warm-up failed, the next one follows an hour later.');
                    return;
                }
            }
            warm_caches::queue(cache_warmer::STAGES, $here);
            mtrace('tool_turbo: caches are cold for revision ' . cache_warmer::revision_key()
                . ', warm-up queued.');
        }
    }
}
