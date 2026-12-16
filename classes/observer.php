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

namespace tool_turbo;

/**
 * Event observers.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {

    /** @var string[] Settings whose change leaves caches cold. */
    private const WARM_TRIGGERS = ['theme', 'themelist', 'allowcoursethemes', 'allowcategorythemes', 'lang'];

    /**
     * A config value changed: queue a warm-up when it was a theme or language setting.
     *
     * @param \core\event\config_log_created $event
     */
    public static function config_changed(\core\event\config_log_created $event): void {
        $name = (string)($event->other['name'] ?? '');
        $plugin = (string)($event->other['plugin'] ?? '');
        if (!get_config('tool_turbo', 'enabled') || !get_config('tool_turbo', 'autowarm')) {
            return;
        }
        if (in_array($name, self::WARM_TRIGGERS, true) || str_starts_with($plugin, 'theme_')) {
            \tool_turbo\task\warm_caches::queue(['theme', 'js']);
        }
    }

    /**
     * A course was deleted: remove it from scheduled Exam Shield windows.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $courseid = (int)$event->objectid;
        foreach ($DB->get_records_select('tool_turbo_exam_windows', "status = 'scheduled'") as $window) {
            $ids = array_filter(explode(',', (string)$window->courseids), static fn($id) => (int)$id !== $courseid);
            $DB->set_field('tool_turbo_exam_windows', 'courseids', implode(',', $ids), ['id' => $window->id]);
        }
    }
}
