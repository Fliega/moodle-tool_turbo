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
use tool_turbo\local\profiler\topology_detector;

/**
 * Audits the session setup for lock contention.
 *
 * A Moodle page fires several AJAX calls at once. Each call needs the session lock unless
 * it was declared read only, so a slow handler or long lock timeouts turn parallel calls
 * into a queue. The advisor checks the handler against the topology, the Redis lock
 * settings and the session-related core settings, and explains each finding. It changes
 * nothing: session settings live in config.php, which a plugin must not edit.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class session_lock_advisor {

    /**
     * Runs the audit.
     *
     * @return array{handler: string, checks: array[]}
     */
    public static function audit(): array {
        global $CFG;
        $handler = cache_inventory::session_handler();
        $profile = topology_detector::active_profile();
        $cluster = in_array($profile, [topology_detector::CLUSTER_LB, topology_detector::CLOUD_AUTOSCALE], true);
        $checks = [];

        $checks[] = [
            'name' => 'session_handler',
            'value' => $handler,
            'ok' => $handler === 'redis' || (!$cluster && $handler !== 'database'),
            'advice' => $handler === 'redis' ? '' : ($cluster ? 'session_handler_cluster' : 'session_handler_single'),
        ];
        if ($handler === 'redis') {
            $timeout = (int)($CFG->session_redis_acquire_lock_timeout ?? 120);
            $expire = (int)($CFG->session_redis_lock_expire ?? 7200);
            $checks[] = ['name' => 'session_locktimeout', 'value' => $timeout . ' s', 'ok' => $timeout <= 120,
                'advice' => $timeout <= 120 ? '' : 'session_locktimeout_advice'];
            $checks[] = ['name' => 'session_lockexpire', 'value' => $expire . ' s', 'ok' => $expire <= 7200,
                'advice' => $expire <= 7200 ? '' : 'session_lockexpire_advice'];
            $checks[] = ['name' => 'session_lockretry', 'value' => (int)($CFG->session_redis_lock_retry ?? 100) . ' ms',
                'ok' => (int)($CFG->session_redis_lock_retry ?? 100) <= 100, 'advice' => ''];
            $checks[] = ['name' => 'session_serializer', 'value' => (string)($CFG->session_redis_serializer_use_igbinary ?? 0),
                'ok' => !defined('Redis::SERIALIZER_IGBINARY') || !empty($CFG->session_redis_serializer_use_igbinary),
                'advice' => 'session_serializer_advice'];
        }
        $checks[] = ['name' => 'session_timeout', 'value' => format_time((int)($CFG->sessiontimeout ?? 7200)),
            'ok' => (int)($CFG->sessiontimeout ?? 7200) <= 8 * HOURSECS, 'advice' => 'session_timeout_advice'];
        $checks[] = ['name' => 'session_debuglock', 'value' => !empty($CFG->debugsessionlock) ? 'on' : 'off', 'ok' => true,
            'advice' => 'session_debuglock_advice'];
        foreach ($checks as &$check) {
            if ($check['ok']) {
                $check['advice'] = $check['name'] === 'session_debuglock' ? $check['advice'] : '';
            }
        }
        unset($check);
        $result = ['handler' => $handler, 'checks' => $checks];
        \tool_turbo\local\findings::store('sessions', $result);
        return $result;
    }
}
