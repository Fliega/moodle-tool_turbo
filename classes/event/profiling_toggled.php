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

namespace tool_turbo\event;

/**
 * An admin started or stopped profiling of their own requests.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class profiling_toggled extends turbo_event_base {
    /**
     * Init.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventprofilingtoggled', 'tool_turbo');
    }

    /**
     * Description for the logs.
     *
     * @return string
     */
    public function get_description() {
        return "{$this->actor_text()} " . ($this->other['enabled'] ? 'started' : 'stopped') .
            ' profiling of their own page requests.';
    }

    /**
     * Where to see it.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/admin/tool/turbo/report.php', ['tab' => 'bottlenecks']);
    }

    /**
     * Validates other and objectid.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        $this->require_other(['enabled']);
    }
}
