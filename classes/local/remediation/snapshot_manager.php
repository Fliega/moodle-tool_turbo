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

namespace tool_turbo\local\remediation;

use tool_turbo\local\profiler\cache_inventory;

/**
 * Records the state before every automated change and restores it on request.
 *
 * Supported change types:
 *  - muc_mapping   store mapping of one cache definition (empty list = mode default)
 *  - store_config  serializer and compressor of one cache store instance
 *  - task_state    disabled flag of one scheduled task
 *  - config        one plugin or core config value
 *
 * The snapshot is written before the change is applied. If applying fails, the snapshot is
 * removed again, so the history only shows changes that really happened. Reverting a
 * target whose newer change is still active is refused: changes must be undone newest
 * first, otherwise an old snapshot would silently overwrite a later fix.
 *
 * Image replacements have their own vault (media_optimizer) because they hold file content.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot_manager {
    /** @var string[] Supported action types. */
    public const TYPES = ['muc_mapping', 'store_config', 'task_state', 'config'];

    /** @var string[] Store settings Turbo changes. Nothing else of a store, such as its password, is recorded. */
    private const STORE_SETTINGS = ['serializer', 'compressor'];

    /**
     * New batch id, groups the snapshots of one run so they can be undone together.
     *
     * @return string
     */
    public static function new_batch(): string {
        return \core\uuid::generate();
    }

    /**
     * Applies a change with a snapshot.
     *
     * @param string $type One of self::TYPES.
     * @param string $target
     * @param mixed $newstate
     * @param string $source Engine name.
     * @param string $batchid
     * @return int Snapshot id.
     * @throws \moodle_exception When applying fails. It is only recorded then if the state has changed.
     */
    public static function apply(string $type, string $target, $newstate, string $source, string $batchid): int {
        global $DB;
        if (!in_array($type, self::TYPES, true)) {
            throw new \coding_exception('Unknown snapshot type ' . $type);
        }
        if ($type === 'store_config') {
            $newstate = self::store_settings((array)$newstate);
        }
        $previous = self::read_state($type, $target);
        $id = $DB->insert_record('tool_turbo_snapshots', (object)[
            'actiontype' => $type,
            'target' => \core_text::substr($target, 0, 255),
            'source' => $source,
            'batchid' => $batchid,
            'previousstate' => json_encode($previous),
            'newstate' => json_encode($newstate),
            'userid' => self::actor(),
            'reverted' => 0,
            'timereverted' => 0,
            'timecreated' => time(),
        ]);
        try {
            self::write_state($type, $target, $newstate);
        } catch (\Throwable $e) {
            // When only emptying the cache failed, the change itself is made and must stay on record.
            if (self::read_state($type, $target) === $previous) {
                $DB->delete_records('tool_turbo_snapshots', ['id' => $id]);
            }
            throw new \moodle_exception('errorapply', 'tool_turbo', '', $e->getMessage());
        }
        \tool_turbo\event\change_applied::fire((int)$id, ['actiontype' => $type,
            'target' => \core_text::substr($target, 0, 255), 'source' => $source, 'batchid' => $batchid]);
        return (int)$id;
    }

    /**
     * Reverts one snapshot.
     *
     * @param int $id
     * @throws \moodle_exception When a newer change of the same target is still active.
     */
    public static function revert(int $id): void {
        global $DB;
        $snap = $DB->get_record('tool_turbo_snapshots', ['id' => $id], '*', MUST_EXIST);
        if ($snap->reverted) {
            return;
        }
        $newer = $DB->record_exists_select(
            'tool_turbo_snapshots',
            'actiontype = ? AND target = ? AND reverted = 0 AND id > ?',
            [$snap->actiontype, $snap->target, $snap->id]
        );
        if ($newer) {
            throw new \moodle_exception('errorrevertorder', 'tool_turbo', '', s($snap->target));
        }
        // Nothing is left to undo when the cache, store or task went away with its plugin.
        if (!self::is_gone($snap->actiontype, $snap->target)) {
            $previous = json_decode($snap->previousstate, true);
            if ($snap->actiontype === 'muc_mapping') {
                // Without a store that was deleted since then. With none left, the cache uses the default store.
                $previous = array_values(array_intersect((array)$previous, array_keys(cache_inventory::stores())));
            }
            try {
                self::write_state($snap->actiontype, $snap->target, $previous);
            } catch (\Throwable $e) {
                // When only emptying the cache failed, the old state is back all the same.
                if (self::read_state($snap->actiontype, $snap->target) != $previous) {
                    throw new \moodle_exception('errorapply', 'tool_turbo', '', $e->getMessage());
                }
            }
        }
        $DB->update_record('tool_turbo_snapshots', (object)['id' => $snap->id, 'reverted' => 1, 'timereverted' => time()]);
        \tool_turbo\event\change_reverted::fire((int)$snap->id, ['actiontype' => $snap->actiontype, 'target' => $snap->target]);
    }

    /**
     * Reverts a whole batch, newest change first.
     *
     * @param string $batchid
     * @return int Number of reverted snapshots.
     */
    public static function revert_batch(string $batchid): int {
        global $DB;
        $count = 0;
        foreach ($DB->get_records('tool_turbo_snapshots', ['batchid' => $batchid, 'reverted' => 0], 'id DESC') as $snap) {
            try {
                self::revert((int)$snap->id);
                $count++;
            } catch (\Throwable $e) {
                // One change that cannot be undone must not keep the others.
                debugging('tool_turbo: revert of snapshot ' . $snap->id . ' failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $count;
    }

    /**
     * Stores that an undo would need and that were deleted since the change.
     *
     * @param int[] $ids Snapshots; those already undone do not count.
     * @return string[]
     */
    public static function missing_stores(array $ids): array {
        global $DB;
        $names = [];
        foreach ($DB->get_records_list('tool_turbo_snapshots', 'id', $ids, 'id') as $snap) {
            if ($snap->actiontype === 'muc_mapping' && !$snap->reverted && !self::is_gone('muc_mapping', $snap->target)) {
                $names = array_merge($names, (array)json_decode($snap->previousstate, true));
            }
        }
        return array_values(array_unique(array_diff($names, array_keys(cache_inventory::stores()))));
    }

    /**
     * Whether the thing that was changed no longer exists.
     *
     * @param string $type
     * @param string $target
     * @return bool
     */
    private static function is_gone(string $type, string $target): bool {
        return match ($type) {
            'muc_mapping' => !isset(\core_cache\config::instance()->get_definitions()[$target]),
            'store_config', 'task_state' => self::read_state($type, $target) === null,
            default => false,
        };
    }

    /**
     * Reverts every active snapshot, newest first. Used on uninstall.
     *
     * @return int
     */
    public static function revert_all(): int {
        global $DB;
        $count = 0;
        foreach ($DB->get_records('tool_turbo_snapshots', ['reverted' => 0], 'id DESC') as $snap) {
            try {
                self::revert((int)$snap->id);
                $count++;
            } catch (\Throwable $e) {
                debugging('tool_turbo: revert of snapshot ' . $snap->id . ' failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $count;
    }

    /**
     * Reads the current state of a target.
     *
     * @param string $type
     * @param string $target
     * @return mixed
     */
    public static function read_state(string $type, string $target) {
        switch ($type) {
            case 'muc_mapping':
                return cache_inventory::definition_mappings()[$target] ?? [];
            case 'store_config':
                $stores = cache_inventory::stores();
                if (!isset($stores[$target])) {
                    return null;
                }
                // Null stands for a setting the store does not have.
                return self::store_settings($stores[$target]['configuration']) + array_fill_keys(self::STORE_SETTINGS, null);
            case 'task_state':
                $task = \core\task\manager::get_scheduled_task($target);
                return $task ? ['disabled' => (bool)$task->get_disabled()] : null;
            case 'config':
                [$plugin, $name] = self::split_config($target);
                $value = get_config($plugin, $name);
                return $value === false ? null : $value;
        }
        return null;
    }

    /**
     * Writes a state to a target.
     *
     * @param string $type
     * @param string $target
     * @param mixed $state
     * @throws \moodle_exception
     */
    public static function write_state(string $type, string $target, $state): void {
        global $DB;
        switch ($type) {
            case 'muc_mapping':
                $writer = \core_cache\config_writer::instance();
                $writer->set_definition_mappings($target, array_values((array)$state));
                [$component, $area] = explode('/', $target, 2);
                // Purge so no stale entry survives in the store the definition moved away from.
                // The cache of the table structure can only be opened with the kind of database.
                $needed = \core_cache\config::instance()->get_definitions()[$target]['requireidentifiers'] ?? [];
                $identifiers = array_intersect_key(['dbfamily' => $DB->get_dbfamily()], array_flip($needed));
                \core_cache\helper::purge_by_definition($component, $area, $identifiers);
                return;
            case 'store_config':
                if (!is_array($state)) {
                    throw new \moodle_exception('errorapply', 'tool_turbo', '', $target);
                }
                $stores = cache_inventory::stores();
                if (!isset($stores[$target])) {
                    throw new \moodle_exception('errorapply', 'tool_turbo', '', $target);
                }
                // Merged into the current configuration, so an undo keeps a server or password changed in between.
                $configuration = $stores[$target]['configuration'];
                foreach (self::store_settings($state) as $name => $value) {
                    if ($value === null) {
                        unset($configuration[$name]);
                    } else {
                        $configuration[$name] = $value;
                    }
                }
                \core_cache\config_writer::instance()->edit_store_instance(
                    $target,
                    $stores[$target]['plugin'],
                    $configuration
                );
                \core_cache\helper::purge_store($target);
                return;
            case 'task_state':
                $task = \core\task\manager::get_scheduled_task($target);
                if (!$task || !is_array($state)) {
                    throw new \moodle_exception('errorapply', 'tool_turbo', '', $target);
                }
                $task->set_disabled(!empty($state['disabled']));
                \core\task\manager::configure_scheduled_task($task);
                return;
            case 'config':
                [$plugin, $name] = self::split_config($target);
                set_config($name, $state, $plugin);
                return;
        }
        throw new \coding_exception('Unknown snapshot type ' . $type);
    }

    /**
     * The settings of a store that Turbo changes.
     *
     * @param array $configuration
     * @return array
     */
    private static function store_settings(array $configuration): array {
        return array_intersect_key($configuration, array_flip(self::STORE_SETTINGS));
    }

    /**
     * Removes everything but the changed settings from store snapshots. Earlier releases recorded the
     * complete configuration, including the password. Used by the upgrade.
     *
     * @return int Number of cleaned snapshots.
     */
    public static function clean_store_snapshots(): int {
        global $DB;
        $count = 0;
        foreach ($DB->get_records('tool_turbo_snapshots', ['actiontype' => 'store_config'], 'id ASC') as $snap) {
            $previous = self::store_settings((array)json_decode($snap->previousstate, true))
                + array_fill_keys(self::STORE_SETTINGS, null);
            $DB->update_record('tool_turbo_snapshots', (object)[
                'id' => $snap->id,
                'previousstate' => json_encode($previous),
                'newstate' => json_encode(self::store_settings((array)json_decode($snap->newstate, true))),
            ]);
            $count++;
        }
        return $count;
    }

    /**
     * Recent snapshots for the dashboard.
     *
     * @param int $limit
     * @return \stdClass[]
     */
    public static function recent(int $limit = 25): array {
        global $DB;
        return $DB->get_records('tool_turbo_snapshots', null, 'id DESC', '*', 0, $limit);
    }

    /**
     * The person behind a change, for the audit trail.
     *
     * Cron and CLI scripts run as the admin account, but no person clicked anything, so they are recorded as 0.
     *
     * @return int User id, or 0 for automatic changes.
     */
    public static function actor(): int {
        global $USER;
        $cli = CLI_SCRIPT && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST);
        return (isloggedin() && !isguestuser() && !$cli) ? (int)$USER->id : 0;
    }

    /**
     * Splits "plugin/name" (core settings use "core/name").
     *
     * @param string $target
     * @return array{0: string|null, 1: string}
     */
    private static function split_config(string $target): array {
        [$plugin, $name] = array_pad(explode('/', $target, 2), 2, '');
        return [$plugin === 'core' ? null : $plugin, $name];
    }
}
