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
use tool_turbo\local\redis_client;
use tool_turbo\local\remediation\snapshot_manager;

/**
 * Watches Redis memory and evictions and protects sessions from eviction storms.
 *
 * Every five minutes the guardian reads INFO from each Redis endpoint Moodle uses. When
 * memory use passes the threshold (default 85 %) or the eviction counter rises, it moves
 * the configured "demotable" cache definitions from Redis to the local file store. Those
 * caches are rebuildable and large; moving them frees memory for sessions and quiz state,
 * which must never be evicted. Every move is a snapshot, so it can be undone. With
 * auto-restore enabled, demoted definitions move back once memory has been below the
 * threshold minus 15 points for an hour.
 *
 * It also reports whether the Redis stores use binary serialisation and compression, which
 * typically cuts Redis memory by a third or more, and can switch it on per store.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class redis_guardian {
    /** @var string[] Default definitions that may leave Redis under pressure. */
    public const DEFAULT_DEMOTABLE = ['core/questiondata', 'core/coursecat', 'core/coursecattree', 'core/htmlpurifier',
        'core/calendar_categories', 'core/user_favorite_course_content_items', 'core/coursecontacts', 'core/courseeditorstate'];

    /**
     * Status of every Redis endpoint.
     *
     * @return array[]
     */
    public static function status(): array {
        $out = [];
        foreach (cache_inventory::redis_endpoints() as $endpoint) {
            $redis = redis_client::connect($endpoint);
            if (!$redis) {
                $out[] = ['label' => $endpoint['label'], 'source' => $endpoint['source'], 'reachable' => false,
                    'usedmb' => 0, 'maxmemorymb' => 0, 'usedpercent' => 0, 'fragmentation' => 0.0, 'evicted' => 0,
                    'hitrate' => 0.0, 'policy' => '', 'local' => false];
                continue;
            }
            $info = redis_client::info($redis);
            $policy = '';
            try {
                $policy = (string)($redis->config('GET', 'maxmemory-policy')['maxmemory-policy'] ?? '');
            } catch (\Throwable $e) {
                $policy = (string)($info['maxmemory_policy'] ?? '');
            }
            $redis->close();
            $used = (int)($info['used_memory'] ?? 0);
            $max = (int)($info['maxmemory'] ?? 0);
            $hits = (int)($info['keyspace_hits'] ?? 0);
            $misses = (int)($info['keyspace_misses'] ?? 0);
            $out[] = [
                'label' => $endpoint['label'],
                'source' => $endpoint['source'],
                'reachable' => true,
                'usedmb' => intdiv($used, 1048576),
                'maxmemorymb' => intdiv($max, 1048576),
                'usedpercent' => $max > 0 ? (int)round(100 * $used / $max) : 0,
                'fragmentation' => (float)($info['mem_fragmentation_ratio'] ?? 0),
                'evicted' => (int)($info['evicted_keys'] ?? 0),
                'hitrate' => ($hits + $misses) > 0 ? round(100 * $hits / ($hits + $misses), 1) : 0.0,
                'policy' => $policy,
                'local' => \tool_turbo\local\profiler\system_info::is_local_host($endpoint['server']),
            ];
        }
        return $out;
    }

    /**
     * One guard run: check pressure, demote or restore.
     *
     * @return array{status: array, demoted: string[], restored: string[], pressure: bool}
     */
    public static function guard(): array {
        $threshold = (int)(get_config('tool_turbo', 'redisthreshold') ?: 85);
        $status = self::status();
        $pressure = false;
        $calm = (bool)$status;
        foreach ($status as $s) {
            if ($s['source'] !== 'muc') {
                continue;
            }
            if (!$s['reachable']) {
                // Caches must not return to a server that does not answer.
                $calm = false;
                continue;
            }
            $key = 'redisevicted_' . md5($s['label']);
            $lastevicted = (int)get_config('tool_turbo', $key);
            set_config($key, $s['evicted'], 'tool_turbo');
            if (($s['maxmemorymb'] > 0 && $s['usedpercent'] >= $threshold) || ($lastevicted > 0 && $s['evicted'] > $lastevicted)) {
                $pressure = true;
            }
            if ($s['maxmemorymb'] === 0 || $s['usedpercent'] >= $threshold - 15) {
                $calm = false;
            }
        }

        $demoted = [];
        $restored = [];
        if ($pressure) {
            $demoted = self::demote();
            set_config('redicalmsince', 0, 'tool_turbo');
        } else if ($calm && get_config('tool_turbo', 'redisautorestore')) {
            $since = (int)get_config('tool_turbo', 'redicalmsince');
            if ($since === 0) {
                set_config('redicalmsince', time(), 'tool_turbo');
            } else if (time() - $since >= HOURSECS) {
                $restored = self::restore();
            }
        } else if (!$calm) {
            // The hour starts again.
            set_config('redicalmsince', 0, 'tool_turbo');
        }
        $result = ['status' => $status, 'demoted' => $demoted, 'restored' => $restored, 'pressure' => $pressure];
        \tool_turbo\local\findings::store('redis', $result + ['serializer' => self::serializer_report()]);
        return $result;
    }

    /**
     * Moves demotable definitions that live on Redis to the default (file) store.
     *
     * @return string[] Demoted definition ids.
     */
    public static function demote(): array {
        $redisstores = cache_inventory::stores_of('redis');
        $mappings = cache_inventory::definition_mappings();
        $batch = snapshot_manager::new_batch();
        $done = [];
        foreach (self::demotable() as $id) {
            $have = $mappings[$id] ?? [];
            if (!$have || !array_intersect($have, $redisstores)) {
                continue;
            }
            try {
                snapshot_manager::apply('muc_mapping', $id, [], 'redis_guardian', $batch);
                $done[] = $id;
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $done;
    }

    /**
     * Reverts the guardian's own demotions, newest first.
     *
     * @return string[] Restored definition ids.
     */
    public static function restore(): array {
        global $DB;
        $restored = [];
        $snaps = $DB->get_records('tool_turbo_snapshots', ['source' => 'redis_guardian', 'reverted' => 0], 'id DESC');
        foreach ($snaps as $snap) {
            try {
                snapshot_manager::revert((int)$snap->id);
                $restored[] = $snap->target;
            } catch (\Throwable $e) {
                continue;
            }
        }
        set_config('redicalmsince', 0, 'tool_turbo');
        return $restored;
    }

    /**
     * Definitions allowed to leave Redis.
     *
     * @return string[]
     */
    public static function demotable(): array {
        $raw = get_config('tool_turbo', 'redisdemotable');
        $list = $raw === false ? self::DEFAULT_DEMOTABLE : preg_split('/[\s,]+/', (string)$raw, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($list, static fn($id) => (bool)preg_match('#^[a-z0-9_]+/[a-z0-9_]+$#', $id)));
    }

    /**
     * Serializer and compression state of each Redis store, with what the PHP extension supports.
     *
     * @return array[]
     */
    public static function serializer_report(): array {
        $igbinary = defined('Redis::SERIALIZER_IGBINARY');
        $zstd = defined('Redis::COMPRESSION_ZSTD');
        $out = [];
        foreach (cache_inventory::stores() as $name => $store) {
            if ($store['plugin'] !== 'redis') {
                continue;
            }
            $config = $store['configuration'];
            $serializer = (int)($config['serializer'] ?? 1);
            $compressor = (int)($config['compressor'] ?? 0);
            $out[] = [
                'store' => $name,
                'serializer' => $serializer,
                'compressor' => $compressor,
                'canigbinary' => $igbinary,
                'canzstd' => $zstd,
                'optimal' => (!$igbinary || $serializer === 2) && (!$zstd || $compressor === 2),
            ];
        }
        return $out;
    }

    /**
     * Switches one Redis store to igbinary and zstd where supported, with a snapshot.
     *
     * The store is purged by snapshot_manager, because entries written with the old
     * serializer cannot be read with the new one.
     *
     * @param string $storename
     * @return int Snapshot id.
     */
    public static function optimise_serializer(string $storename): int {
        $stores = cache_inventory::stores();
        if (($stores[$storename]['plugin'] ?? '') !== 'redis') {
            throw new \moodle_exception('errorapply', 'tool_turbo', '', $storename);
        }
        $config = [];
        if (defined('Redis::SERIALIZER_IGBINARY')) {
            $config['serializer'] = 2;
        }
        if (defined('Redis::COMPRESSION_ZSTD')) {
            $config['compressor'] = 2;
        }
        return snapshot_manager::apply('store_config', $storename, $config, 'redis_guardian', snapshot_manager::new_batch());
    }
}
