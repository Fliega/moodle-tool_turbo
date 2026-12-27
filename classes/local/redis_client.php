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
     * Host and port to connect to. Endpoints with encryption always get a tls:// address, so the
     * password never leaves this server in clear text.
     *
     * @param array $endpoint server, tls.
     * @return array{0: string, 1: int} Port 0 for a UNIX socket.
     */
    public static function address(array $endpoint): array {
        $server = trim((string)$endpoint['server']);
        if (str_starts_with($server, '/') || str_starts_with($server, 'unix://')) {
            return [preg_replace('#^unix://#', '', $server), 0];
        }
        $host = $server;
        $port = 6379;
        if (preg_match('/^(.+):(\d+)$/', $server, $m)) {
            $host = $m[1];
            $port = (int)$m[2];
        }
        if (empty($endpoint['tls'])) {
            return [trim($host, '[]'), $port];
        }
        return ['tls://' . preg_replace('#^(tls|ssl|tcp)://#i', '', $host), $port];
    }

    /**
     * Connects to an endpoint from cache_inventory::redis_endpoints().
     *
     * @param array $endpoint server, password, tls, context.
     * @return \Redis|null Null when the extension is missing or the server is unreachable.
     */
    public static function connect(array $endpoint): ?\Redis {
        if (!class_exists(\Redis::class)) {
            return null;
        }
        [$host, $port] = self::address($endpoint);
        $redis = new \Redis();
        try {
            if (!empty($endpoint['tls']) && $port !== 0) {
                // The same stream options as core. The read timeout ends a handshake the server does not answer.
                $context = !empty($endpoint['context']) ? ['stream' => $endpoint['context']] : [];
                $ok = $redis->connect($host, $port, 1.0, null, 100, 1.0, $context);
            } else {
                $ok = $redis->connect($host, $port, 1.0, null, 0, 1.0);
            }
            if ($ok && !empty($endpoint['password'])) {
                $ok = $redis->auth($endpoint['password']);
            }
            // Connecting proves little: a server that hangs accepts it, too. It has to answer.
            if ($ok) {
                $ok = (bool)$redis->ping('Ping');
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
