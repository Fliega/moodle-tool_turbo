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

/**
 * Upgrade steps.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps between the installed version and this release.
 *
 * A step that changes a column must drop and recreate the indexes covering it (see install.xml)
 * and must be safe to run again after a partial run.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_tool_turbo_upgrade(int $oldversion): bool {
    global $DB;

    // Automatically generated Moodle v5.0.0 release upgrade line.
    // Put any upgrade step following this.

    if ($oldversion < 2026122300) {
        // Earlier releases recorded the complete configuration of a cache store, including its password.
        \tool_turbo\local\remediation\snapshot_manager::clean_store_snapshots();

        upgrade_plugin_savepoint(true, 2026122300, 'tool', 'turbo');
    }

    if ($oldversion < 2026122500) {
        // Earlier releases stored the current time instead of the duration of the request.
        $DB->delete_records_select('tool_turbo_telemetry', 'ttfbms > ?', [DAYSECS * 1000]);

        upgrade_plugin_savepoint(true, 2026122500, 'tool', 'turbo');
    }

    if ($oldversion < 2026122700) {
        // Earlier releases mirrored some photos and lost the movement or colour profile of others.
        $untilid = (int)$DB->get_field_sql("SELECT MAX(id) FROM {tool_turbo_media_log} WHERE status = 'optimised'");
        if ($untilid) {
            $task = new \tool_turbo\task\repair_images();
            $task->set_custom_data(['untilid' => $untilid]);
            \core\task\manager::queue_adhoc_task($task);
        }

        upgrade_plugin_savepoint(true, 2026122700, 'tool', 'turbo');
    }

    if ($oldversion < 2027010100) {
        // Earlier releases stored the number of a user when it was part of the address of a page.
        \tool_turbo\local\profiler\bottleneck_profiler::clean_stored_numbers();

        upgrade_plugin_savepoint(true, 2027010100, 'tool', 'turbo');
    }

    return true;
}
