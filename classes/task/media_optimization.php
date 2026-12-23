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
 * Optimises oversized course images in small batches.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class media_optimization extends \core\task\scheduled_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_media_optimization', 'tool_turbo');
    }

    /**
     * Cleans up after deleted images, then processes one batch when enabled and the server is not busy.
     */
    public function execute() {
        // Also when the optimiser is switched off: originals must not outlive the image.
        $deleted = \tool_turbo\local\engine\media_optimizer::delete_orphans();
        if ($deleted) {
            mtrace("tool_turbo: removed {$deleted} records of deleted images.");
        }
        if (!get_config('tool_turbo', 'enabled') || !get_config('tool_turbo', 'media')) {
            return;
        }
        if (
            get_config('tool_turbo', 'mediaquietonly')
                && !\tool_turbo\local\engine\task_governor::in_quiet_window()
        ) {
            return;
        }
        $r = \tool_turbo\local\engine\media_optimizer::run();
        mtrace("tool_turbo: images optimised {$r['optimised']}, skipped {$r['skipped']}, failed {$r['failed']}, "
            . display_size($r['saved']) . ' saved' . ($r['paused'] ? ', paused by load' : '') . '.');
    }
}
