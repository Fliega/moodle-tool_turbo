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

use tool_turbo\local\remediation\snapshot_manager;

/**
 * Shared behaviour of Turbo events.
 *
 * Turbo acts both on an admin's click and on its own (cron, CLI). The actor rule matches the audit tables: a person
 * when one clicked, user 0 with other['automatic'] = true otherwise, so the logs never blame the admin account for
 * what cron did. Events carry ids and short codes only; descriptions build the readable text.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class turbo_event_base extends \core\event\base {

    /**
     * Creates and triggers the event with Turbo's actor rule.
     *
     * Call after the change is written, so a failed change never leaves a log entry.
     *
     * @param int|null $objectid Row id in the event's object table, if any.
     * @param array $other Scalars only.
     * @param \context|null $context Defaults to the system context.
     * @return static The triggered event.
     */
    public static function fire(?int $objectid = null, array $other = [], ?\context $context = null): static {
        $actor = snapshot_manager::actor();
        $data = [
            'context' => $context ?? \context_system::instance(),
            'userid' => $actor,
            'other' => $other + ['automatic' => $actor === 0],
        ];
        if ($objectid !== null) {
            $data['objectid'] = $objectid;
        }
        $event = static::create($data);
        $event->trigger();
        return $event;
    }

    /**
     * Readable actor for descriptions.
     *
     * @return string
     */
    protected function actor_text(): string {
        return empty($this->other['automatic']) ? "The user with id '{$this->userid}'" : 'Turbo (automatic)';
    }

    /**
     * Checks that required keys of other are present.
     *
     * @param string[] $keys
     * @throws \coding_exception
     */
    protected function require_other(array $keys): void {
        foreach ($keys as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }

    /**
     * Turbo rows are site performance data and are not part of course backups.
     *
     * @return int|array
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }

    /**
     * Nothing in other refers to course data that restore would map.
     *
     * @return array|false
     */
    public static function get_other_mapping() {
        return false;
    }

    /**
     * The Command Center, unless an event knows a better page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/admin/tool/turbo/index.php');
    }
}
