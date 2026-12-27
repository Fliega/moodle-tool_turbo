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

namespace tool_turbo\local\engine;

use tool_turbo\local\profiler\cache_inventory;
use tool_turbo\local\profiler\system_info;
use tool_turbo\local\profiler\topology_detector;
use tool_turbo\local\remediation\snapshot_manager;

/**
 * Three tier MUC router: node-local APCu, shared Redis, local disk.
 *
 * The optimizer only maps definitions to store instances the admin already created in
 * Site administration > Plugins > Caching. It never creates stores or handles credentials.
 * Each mapping change is written through snapshot_manager, so the whole plan can be undone
 * with one click.
 *
 * Tier rules per topology:
 *  - Tier 1 APCu: read-heavy definitions that core marks with canuselocalstore. Only their keys
 *    change with the content, so a copy per node is safe. A purge clears APCu only in the process
 *    pool that runs it: other nodes, cron and CLI scripts do not notice. All other definitions of
 *    this tier (settings, capabilities, observers) therefore never go to APCu, not even on a single node.
 *  - Tier 2 Redis: mutable definitions every node must see the same way. On several nodes, a Redis on localhost or a socket
 *    exists once per node and is therefore left out.
 *  - Tier 3 disk: large, rarely read definitions, so RAM stays for hot data.
 *
 * A definition that already has a store of the right kind stays as it is, also when others come before it: somebody chose that.
 *
 * On shared_low hosts without APCu or Redis nothing is remapped: the file store is already
 * the default and the plan says so. A definition is only mapped to a store that supports
 * all its requirements (mode, data guarantee, locking), checked through core_cache.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class muc_optimizer {
    /** @var string[] Read-heavy definitions: node-local RAM where core allows it, see target_store(). */
    public const TIER_LOCAL = ['core/string', 'core/langmenu', 'core/databasemeta', 'core/plugin_manager', 'core/plugin_functions',
        'core/capabilities', 'core/config', 'core/observers', 'core/hooks', 'core/htmlpurifier_definitions',
        'core/externalfunctions',
        'core/navigation_cache', 'core/presignup', 'core/yuimodules', 'core/fontawesomeiconmapping', 'core/theme_usedincontext'];

    /** @var string[] Mutable definitions that must be identical on every node. */
    public const TIER_SHARED = ['core/coursemodinfo', 'core/completion', 'core/coursecompletion', 'core/grade_categories',
        'core/coursecat', 'core/coursecattree', 'core/coursecontacts', 'core/courseeditorstate', 'core/calendar_categories',
        'core/user_favorite_course_content_items', 'core/questiondata', 'core/userselections', 'core/gradesetting',
        'core/message_time_last_message_between_users', 'core/contextwithinsights', 'core/roledefs'];

    /** @var string[] Large, rarely read definitions: local disk. */
    public const TIER_DISK = ['core/htmlpurifier', 'core/postprocessedcss', 'core/h5p_content_type_translations',
        'core/h5p_library_files'];

    /**
     * Builds the plan for the active topology.
     *
     * @param string|null $profile Defaults to the active profile.
     * @return array{profile: string, changes: array[], unchanged: array[], skipped: array[], stores: array, oneserver: bool}
     *         oneserver tells that a change uses a Redis on localhost and is wrong when several web servers run the site.
     */
    public static function plan(?string $profile = null): array {
        $profile = $profile ?? topology_detector::active_profile();
        $apcu = cache_inventory::stores_of('apcu', \cache_store::MODE_APPLICATION);
        $redis = cache_inventory::stores_of('redis', \cache_store::MODE_APPLICATION);
        $stores = cache_inventory::stores();
        $near = array_filter($redis, static fn($name) => system_info::is_loopback(
            (string)($stores[$name]['configuration']['server'] ?? '')
        ));
        $usable = self::is_cluster($profile) ? array_values(array_diff($redis, $near)) : $redis;
        $files = cache_inventory::stores_of('file', \cache_store::MODE_APPLICATION);
        $current = cache_inventory::definition_mappings();
        $definitions = \core_cache\config::instance()->get_definitions();

        $targets = [];
        if ($profile !== topology_detector::SHARED_LOW) {
            foreach (self::TIER_LOCAL as $id) {
                $targets[$id] = ['tier' => 'local', 'store' => self::target_store(
                    'local',
                    $definitions[$id] ?? [],
                    $profile,
                    $apcu,
                    $usable
                )];
            }
            foreach (self::TIER_SHARED as $id) {
                $targets[$id] = ['tier' => 'shared', 'store' => self::target_store(
                    'shared',
                    $definitions[$id] ?? [],
                    $profile,
                    $apcu,
                    $usable
                )];
            }
        }
        foreach (self::TIER_DISK as $id) {
            $targets[$id] = ['tier' => 'disk', 'store' => null];
        }

        $changes = [];
        $unchanged = [];
        $skipped = [];
        foreach ($targets as $id => $target) {
            if (!isset($definitions[$id])) {
                continue;
            }
            $definition = $definitions[$id];
            if ((int)$definition['mode'] !== \cache_store::MODE_APPLICATION) {
                $skipped[] = ['definition' => $id, 'reason' => 'skip_mode'];
                continue;
            }
            $have = $current[$id] ?? [];
            if ($target['tier'] === 'disk') {
                // Disk tier means "back to the default store", which is the local file store.
                if ($have && !array_intersect($have, $files)) {
                    $changes[] = ['definition' => $id, 'tier' => 'disk', 'from' => $have, 'to' => []];
                } else {
                    $unchanged[] = ['definition' => $id, 'tier' => 'disk', 'store' => implode(', ', $have) ?: 'default'];
                }
                continue;
            }
            if ($target['store'] === null) {
                $reason = $target['tier'] === 'shared' && $redis ? 'skip_localredis' : 'skip_nostore';
                $skipped[] = ['definition' => $id, 'reason' => $reason, 'tier' => $target['tier']];
                continue;
            }
            if (array_intersect($have, in_array($target['store'], $apcu, true) ? $apcu : $usable)) {
                $unchanged[] = ['definition' => $id, 'tier' => $target['tier'], 'store' => implode(', ', $have)];
                continue;
            }
            if (!self::store_suitable($id, $definition, $target['store'])) {
                $skipped[] = ['definition' => $id, 'reason' => 'skip_unsuitable', 'tier' => $target['tier']];
                continue;
            }
            $changes[] = ['definition' => $id, 'tier' => $target['tier'], 'from' => $have, 'to' => [$target['store']]];
        }
        return [
            'profile' => $profile,
            'changes' => $changes,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
            'stores' => ['apcu' => $apcu, 'redis' => $redis, 'file' => $files],
            'oneserver' => (bool)array_intersect(array_merge([], ...array_column($changes, 'to')), $near),
        ];
    }

    /**
     * Store a definition of the local or shared tier belongs to.
     *
     * @param string $tier local or shared.
     * @param array $definition Definition as in db/caches.php.
     * @param string $profile Topology profile.
     * @param string[] $apcu Names of APCu stores.
     * @param string[] $redis Names of the Redis stores that fit the profile.
     * @return string|null Null to leave the definition where it is.
     */
    public static function target_store(string $tier, array $definition, string $profile, array $apcu, array $redis): ?string {
        if ($tier === 'shared') {
            return $redis[0] ?? null;
        }
        if ($apcu && !empty($definition['canuselocalstore'])) {
            return $apcu[0];
        }
        return self::is_cluster($profile) ? null : ($redis[0] ?? null);
    }

    /**
     * Whether several web servers run the site.
     *
     * @param string $profile Topology profile.
     * @return bool
     */
    private static function is_cluster(string $profile): bool {
        return in_array($profile, [topology_detector::CLUSTER_LB, topology_detector::CLOUD_AUTOSCALE], true);
    }

    /**
     * Applies the plan with snapshots.
     *
     * @param array|null $plan Defaults to a fresh plan.
     * @return array{batchid: string, applied: int, failed: array}
     */
    public static function apply(?array $plan = null): array {
        $plan = $plan ?? self::plan();
        $batch = snapshot_manager::new_batch();
        $applied = 0;
        $failed = [];
        foreach ($plan['changes'] as $change) {
            try {
                snapshot_manager::apply('muc_mapping', $change['definition'], $change['to'], 'muc_optimizer', $batch);
                $applied++;
            } catch (\Throwable $e) {
                $failed[] = ['definition' => $change['definition'], 'error' => $e->getMessage()];
            }
        }
        \cache::make('tool_turbo', 'status')->delete('dashboard');
        return ['batchid' => $batch, 'applied' => $applied, 'failed' => $failed];
    }

    /**
     * Whether a store can hold a definition (mode and requirements) and answers at the moment.
     *
     * @param string $id
     * @param array $definitionarray
     * @param string $storename
     * @return bool
     */
    public static function store_suitable(string $id, array $definitionarray, string $storename): bool {
        try {
            $definition = \core_cache\definition::load($id, $definitionarray);
            $possible = \core_cache\config::instance()
                ->get_stores($definition->get_mode(), $definition->get_requirements_bin());
            if (!isset($possible[$storename])) {
                return false;
            }
            if (CLI_SCRIPT && $possible[$storename]['plugin'] === 'apcu') {
                // The command line usually has no APCu. That says nothing about the web server.
                return true;
            }
            // A cache on a server that does not answer would be off, so such a store is not used.
            return (bool)\core_cache\factory::instance()
                ->create_store_from_config($storename, $possible[$storename], $definition);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
