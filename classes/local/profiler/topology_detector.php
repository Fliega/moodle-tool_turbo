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

namespace tool_turbo\local\profiler;

/**
 * Classifies the deployment into one of five topology profiles.
 *
 * The detector scores each profile from observable evidence and returns the best match
 * together with the evidence, so the admin sees why a profile was chosen and can
 * override it. Signals, strongest first:
 *
 *  - Container markers (/.dockerenv, Kubernetes env vars, cgroup names): cloud_autoscale.
 *  - dataroot on a network file system, or Redis sessions plus a remote database: cluster_lb.
 *  - Remote database host on a single node: standalone_extdb.
 *  - Local database, local Redis or APCu: standalone_aio.
 *  - Neither APCu nor Redis, little RAM or few cores: shared_low.
 *
 * A load balancer itself is invisible from PHP, so the cluster profile relies on the
 * shared infrastructure a cluster needs (shared dataroot, shared sessions). That is why
 * the admin can always override the result.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class topology_detector {
    /** @var string Shared or low resource host. */
    public const SHARED_LOW = 'shared_low';
    /** @var string Web, database and cache on one machine. */
    public const STANDALONE_AIO = 'standalone_aio';
    /** @var string One web node, database elsewhere. */
    public const STANDALONE_EXTDB = 'standalone_extdb';
    /** @var string Several web nodes behind a load balancer. */
    public const CLUSTER_LB = 'cluster_lb';
    /** @var string Ephemeral containers. */
    public const CLOUD_AUTOSCALE = 'cloud_autoscale';

    /** @var string[] All profiles in display order. */
    public const PROFILES = [self::SHARED_LOW, self::STANDALONE_AIO, self::STANDALONE_EXTDB, self::CLUSTER_LB,
        self::CLOUD_AUTOSCALE];

    /**
     * Collects the raw signals. Separate from classify() so tests can feed fixtures.
     *
     * @return array<string, mixed>
     */
    public static function signals(): array {
        global $CFG;
        $memory = system_info::memory_mb();
        $redis = cache_inventory::redis_endpoints();
        $redislocal = $redis && array_reduce(
            $redis,
            static fn($carry, $r) => $carry && system_info::is_local_host($r['server']),
            true
        );
        $datarootfs = system_info::filesystem_type($CFG->dataroot);
        $localcache = $CFG->localcachedir ?? ($CFG->dataroot . '/localcache');
        return [
            'container' => system_info::in_container(),
            'cpucores' => system_info::cpu_cores(),
            'rammb' => $memory['total'],
            'apcu' => !empty(system_info::web_runtime()['apcu']),
            'redis' => (bool)$redis,
            'redislocal' => $redislocal,
            'redissessions' => cache_inventory::session_handler() === 'redis',
            'dblocal' => system_info::is_local_host((string)($CFG->dbhost ?? '')),
            'datarootfs' => $datarootfs,
            'datarootnetwork' => system_info::is_network_fs($datarootfs),
            'localcacheseparate' => realpath($localcache) !== false
                && !str_starts_with((string)realpath($localcache), (string)realpath($CFG->dataroot)),
            'memorylimitmb' => intdiv(max(0, system_info::ini_bytes(ini_get('memory_limit'))), 1048576),
        ];
    }

    /**
     * Scores the profiles for a set of signals.
     *
     * @param array $s Signals as returned by signals().
     * @return array{profile: string, confidence: int, scores: array<string, int>, evidence: string[]}
     */
    public static function classify(array $s): array {
        $scores = array_fill_keys(self::PROFILES, 0);
        $evidence = [];

        if (!empty($s['container'])) {
            $scores[self::CLOUD_AUTOSCALE] += 75;
            $evidence[] = 'evidence_container';
        }
        if (!empty($s['datarootnetwork'])) {
            // Outweighs a remote database with APCu. A single server taken for a cluster loses some speed, a cluster taken for a
            // single server could keep other roles on each node.
            $scores[self::CLUSTER_LB] += 55;
            $scores[self::CLOUD_AUTOSCALE] += 10;
            $evidence[] = 'evidence_networkfs';
        }
        if (!empty($s['redissessions']) && empty($s['dblocal'])) {
            $scores[self::CLUSTER_LB] += 25;
            $evidence[] = 'evidence_sharedsessions';
        }
        if (!empty($s['localcacheseparate'])) {
            $scores[self::CLUSTER_LB] += 10;
            $evidence[] = 'evidence_localcache';
        }
        if (empty($s['dblocal'])) {
            $scores[self::STANDALONE_EXTDB] += 40;
            $evidence[] = 'evidence_remotedb';
        } else {
            $scores[self::STANDALONE_AIO] += 35;
            $scores[self::SHARED_LOW] += 10;
            $evidence[] = 'evidence_localdb';
        }
        if (!empty($s['redislocal'])) {
            $scores[self::STANDALONE_AIO] += 20;
            $evidence[] = 'evidence_localredis';
        }
        if (!empty($s['apcu'])) {
            $scores[self::STANDALONE_AIO] += 5;
            $scores[self::STANDALONE_EXTDB] += 5;
            $evidence[] = 'evidence_apcu';
        }
        $small = ($s['rammb'] !== null && $s['rammb'] < 2048) || ($s['cpucores'] !== null && $s['cpucores'] <= 1);
        if (empty($s['apcu']) && empty($s['redis'])) {
            $scores[self::SHARED_LOW] += 40;
            $evidence[] = 'evidence_nomemcache';
        }
        if ($small) {
            $scores[self::SHARED_LOW] += 30;
            $evidence[] = 'evidence_smallhost';
        }

        arsort($scores);
        $profile = (string)array_key_first($scores);
        $values = array_values($scores);
        $total = max(1, array_sum($values));
        // Confidence grows with the lead over the runner-up, capped to keep it honest.
        $confidence = (int)min(95, round(50 + (($values[0] - ($values[1] ?? 0)) / $total) * 100));
        return ['profile' => $profile, 'confidence' => $confidence, 'scores' => $scores, 'evidence' => $evidence];
    }

    /**
     * Detected profile of this node.
     *
     * @return array As classify(), plus the raw signals.
     */
    public static function detect(): array {
        $signals = self::signals();
        return self::classify($signals) + ['signals' => $signals];
    }

    /**
     * Profile in use: the admin override when set, otherwise the detected one.
     *
     * @return string
     */
    public static function active_profile(): string {
        $override = (string)get_config('tool_turbo', 'topology');
        if (in_array($override, self::PROFILES, true)) {
            return $override;
        }
        $cache = \cache::make('tool_turbo', 'status');
        $profile = $cache->get('detectedprofile');
        if ($profile === false) {
            $profile = self::detect()['profile'];
            $cache->set('detectedprofile', $profile);
        }
        return $profile;
    }
}
