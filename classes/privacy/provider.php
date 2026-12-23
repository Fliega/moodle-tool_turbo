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

namespace tool_turbo\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API implementation.
 *
 * Turbo stores no data about learners. Telemetry samples hold page types and timings only,
 * never a user id or a query string. The only personal data is the admin who applied a
 * change or scheduled an Exam Shield window. On deletion the user reference is removed and
 * the record kept, because it documents a change to the site configuration.
 *
 * The user preference for "profile my requests" is exported too.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /**
     * Describes the stored personal data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('tool_turbo_snapshots', [
            'userid' => 'privacy:metadata:snapshots:userid',
            'actiontype' => 'privacy:metadata:snapshots:actiontype',
            'target' => 'privacy:metadata:snapshots:target',
            'timecreated' => 'privacy:metadata:timecreated',
        ], 'privacy:metadata:snapshots');
        $collection->add_database_table('tool_turbo_exam_windows', [
            'userid' => 'privacy:metadata:exam:userid',
            'name' => 'privacy:metadata:exam:name',
            'timecreated' => 'privacy:metadata:timecreated',
        ], 'privacy:metadata:exam');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_user_preference('tool_turbo_profileme', 'privacy:metadata:preference:profileme');
        return $collection;
    }

    /**
     * Contexts with data of a user: always the system context.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $list = new contextlist();
        if (
            $DB->record_exists('tool_turbo_snapshots', ['userid' => $userid])
                || $DB->record_exists('tool_turbo_exam_windows', ['userid' => $userid])
        ) {
            $list->add_system_context();
        }
        return $list;
    }

    /**
     * Users with data in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        $userlist->add_from_sql('userid', 'SELECT userid FROM {tool_turbo_snapshots} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {tool_turbo_exam_windows} WHERE userid > 0', []);
    }

    /**
     * Exports the user's changes and windows.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_system) {
                continue;
            }
            $sub = [get_string('pluginname', 'tool_turbo')];
            $changes = array_map(static fn($s) => [
                'action' => $s->actiontype,
                'target' => $s->target,
                'reverted' => transform::yesno($s->reverted),
                'timecreated' => transform::datetime($s->timecreated),
            ], array_values($DB->get_records('tool_turbo_snapshots', ['userid' => $userid], 'id ASC')));
            $windows = array_map(static fn($w) => [
                'name' => $w->name,
                'timestart' => transform::datetime($w->timestart),
                'timeend' => transform::datetime($w->timeend),
            ], array_values($DB->get_records('tool_turbo_exam_windows', ['userid' => $userid], 'id ASC')));
            if ($changes || $windows) {
                writer::with_context($context)->export_data($sub, (object)['changes' => $changes, 'examwindows' => $windows]);
            }
        }
    }

    /**
     * Exports the user preference.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid): void {
        $value = get_user_preferences('tool_turbo_profileme', null, $userid);
        if ($value !== null) {
            writer::export_user_preference(
                'tool_turbo',
                'tool_turbo_profileme',
                transform::yesno($value),
                get_string('privacy:metadata:preference:profileme', 'tool_turbo')
            );
        }
    }

    /**
     * Removes all user references in the system context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context instanceof \context_system) {
            $DB->set_field_select('tool_turbo_snapshots', 'userid', 0, 'userid > 0');
            $DB->set_field_select('tool_turbo_exam_windows', 'userid', 0, 'userid > 0');
        }
    }

    /**
     * Removes the references of one user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                $DB->set_field('tool_turbo_snapshots', 'userid', 0, ['userid' => $userid]);
                $DB->set_field('tool_turbo_exam_windows', 'userid', 0, ['userid' => $userid]);
            }
        }
    }

    /**
     * Removes the references of several users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        if (!$userlist->get_context() instanceof \context_system || !$userlist->get_userids()) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userlist->get_userids());
        $DB->set_field_select('tool_turbo_snapshots', 'userid', 0, "userid $insql", $params);
        $DB->set_field_select('tool_turbo_exam_windows', 'userid', 0, "userid $insql", $params);
    }
}
