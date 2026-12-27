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
 * Inventory of the MUC configuration and the session handler.
 *
 * Wraps \core_cache\config so the engines and the detector share one view of which store
 * instances exist (APCu, Redis, file), where they point to, and how definitions are mapped.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cache_inventory {
    /**
     * The configuration as it is saved. On a running site, the object that core reads from does not
     * know what was changed earlier in the same request. Only the writer does.
     *
     * @return \core_cache\config
     */
    private static function config(): \core_cache\config {
        return \core_cache\config_writer::instance();
    }

    /**
     * Store instances grouped by plugin.
     *
     * @return array<string, array> name => ['plugin' => string, 'configuration' => array, 'default' => bool]
     */
    public static function stores(): array {
        $config = self::config();
        $out = [];
        foreach ($config->get_all_stores() as $name => $store) {
            $out[$name] = [
                'plugin' => (string)$store['plugin'],
                'configuration' => (array)($store['configuration'] ?? []),
                'default' => !empty($store['default']),
                'modes' => (int)($store['modes'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Names of store instances of one plugin type.
     *
     * @param string $plugin apcu, redis or file.
     * @param int|null $mode Only stores that support this cache mode.
     * @return string[]
     */
    public static function stores_of(string $plugin, ?int $mode = null): array {
        $names = [];
        foreach (self::stores() as $name => $store) {
            if ($store['plugin'] !== $plugin) {
                continue;
            }
            if ($mode !== null && $store['modes'] && !($store['modes'] & $mode)) {
                continue;
            }
            $names[] = $name;
        }
        return $names;
    }

    /**
     * Current explicit mappings per definition id; definitions using the mode default are absent.
     *
     * @return array<string, string[]>
     */
    public static function definition_mappings(): array {
        $out = [];
        foreach (self::config()->get_definition_mappings() as $mapping) {
            $out[$mapping['definition']][(int)$mapping['sort']] = $mapping['store'];
        }
        foreach ($out as &$stores) {
            krsort($stores);
            $stores = array_values($stores);
        }
        return $out;
    }

    /**
     * Redis endpoints in use: MUC stores and the session handler.
     *
     * @return array[] Each with label, server, password, tls, context (TLS stream options), source.
     */
    public static function redis_endpoints(): array {
        global $CFG;
        $out = [];
        foreach (self::stores() as $name => $store) {
            $tls = !empty($store['configuration']['encryption']);
            // Without a CA file core does not verify the certificate either, see cachestore_redis::new_redis().
            $context = empty($store['configuration']['cafile']) ? ['verify_peer' => false, 'verify_peer_name' => false]
                : ['cafile' => (string)$store['configuration']['cafile']];
            if ($store['plugin'] === 'redis' && !empty($store['configuration']['server'])) {
                $out[] = [
                    'label' => $name,
                    'server' => (string)$store['configuration']['server'],
                    'password' => (string)($store['configuration']['password'] ?? ''),
                    'tls' => $tls,
                    'context' => $tls ? $context : [],
                    'source' => 'muc',
                ];
            }
        }
        if (self::session_handler() === 'redis' && !empty($CFG->session_redis_host)) {
            $out[] = [
                'label' => 'sessions',
                'server' => $CFG->session_redis_host . (!empty($CFG->session_redis_port) ? ':' . $CFG->session_redis_port : ''),
                'password' => (string)($CFG->session_redis_auth ?? ''),
                'tls' => !empty($CFG->session_redis_encrypt),
                'context' => is_array($CFG->session_redis_encrypt ?? null) ? $CFG->session_redis_encrypt : [],
                'source' => 'session',
            ];
        }
        return $out;
    }

    /**
     * Short name of the session handler: database, file, redis or memcached.
     *
     * @return string
     */
    public static function session_handler(): string {
        global $CFG;
        $class = (string)($CFG->session_handler_class ?? '');
        if ($class === '') {
            return empty($CFG->dbsessions) ? 'file' : 'database';
        }
        if (stripos($class, 'redis') !== false) {
            return 'redis';
        }
        if (stripos($class, 'memcached') !== false) {
            return 'memcached';
        }
        if (stripos($class, 'database') !== false) {
            return 'database';
        }
        return 'file';
    }
}
