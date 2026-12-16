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

namespace tool_turbo\local;

/**
 * Opens short-lived connections to the Redis servers Moodle already uses.
 *
 * Only endpoints found in the MUC configuration or the session settings are ever
 * contacted, never an address typed into a form, so this cannot be used to reach
 * arbitrary hosts. Connections use a one second timeout and are closed after use.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class redis_client {

    /**
     * Connects to an endpoint from cache_inventory::redis_endpoints().
     *
     * @param array $endpoint server, password.
     * @return \Redis|null Null when the extension is missing or the server is unreachable.
     */
    public static function connect(array $endpoint): ?\Redis {
        if (!class_exists(\Redis::class)) {
            return null;
        }
        $server = trim((string)$endpoint['server']);
        $redis = new \Redis();
        try {
            if (str_starts_with($server, '/') || str_starts_with($server, 'unix://')) {
                $ok = $redis->connect(preg_replace('#^unix://#', '', $server), 0, 1.0);
            } else {
                $host = $server;
                $port = 6379;
                if (preg_match('/^(.+):(\d+)$/', $server, $m)) {
                    $host = $m[1];
                    $port = (int)$m[2];
                }
                $ok = $redis->connect(trim($host, '[]'), $port, 1.0);
            }
            if ($ok && !empty($endpoint['password'])) {
                $ok = $redis->auth($endpoint['password']);
            }
            return $ok ? $redis : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * INFO sections merged into one flat array.
     *
     * @param \Redis $redis
     * @return array<string, string>
     */
    public static function info(\Redis $redis): array {
        $out = [];
        foreach (['memory', 'stats', 'server', 'keyspace'] as $section) {
            try {
                $out += (array)$redis->info($section);
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $out;
    }
}
