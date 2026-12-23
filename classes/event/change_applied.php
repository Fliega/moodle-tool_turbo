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
 * A configuration change (cache mapping, store setting, task state or setting) was applied and recorded for undo.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class change_applied extends turbo_event_base {
    /**
     * Init.
     */
    protected function init() {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'tool_turbo_snapshots';
    }

    /**
     * Event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventchangeapplied', 'tool_turbo');
    }

    /**
     * Description for the logs.
     *
     * @return string
     */
    public function get_description() {
        return "{$this->actor_text()} applied a Turbo change (snapshot '{$this->objectid}'): " .
            "{$this->other['actiontype']} of '{$this->other['target']}' by {$this->other['source']}.";
    }

    /**
     * Validates other and objectid.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        $this->require_other(['actiontype', 'target', 'source']);
        if (empty($this->objectid)) {
            throw new \coding_exception('The objectid must be set.');
        }
    }
}
