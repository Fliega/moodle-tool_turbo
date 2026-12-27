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
 * Uninstall: restores every change Turbo made that is still active, so removing the plugin leaves Moodle exactly as before.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Reverts active snapshots (cache mappings, paused tasks, store settings) and restores optimised
 * images from the vault before the tables and files go.
 *
 * @return bool
 */
function xmldb_tool_turbo_uninstall(): bool {
    global $DB;

    try {
        \tool_turbo\local\remediation\snapshot_manager::revert_all();
        // Originals live in the vault file area, which Moodle deletes with the plugin.
        \tool_turbo\local\engine\media_optimizer::revert_all();
    } catch (\Throwable $e) {
        // Uninstall must not fail half way; the admin is told on the next page.
        debugging('tool_turbo: could not revert all changes on uninstall: ' . $e->getMessage(), DEBUG_NORMAL);
    }
    // Moodle does not delete preferences together with a plugin.
    $DB->delete_records('user_preferences', ['name' => 'tool_turbo_profileme']);
    return true;
}
