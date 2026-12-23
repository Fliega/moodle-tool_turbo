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
 * Generates server configuration blueprints from the measured hardware.
 *
 * The advisor never edits php.ini, redis.conf or database files; it produces copy-paste
 * snippets and a comparison table (current, recommended, why). Values follow Moodle's
 * performance documentation and are sized to the detected RAM and topology. Where the
 * right value depends on facts PHP cannot see (the RAM of a remote database or Redis
 * server), the snippet says which machine it belongs to and how it was calculated.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class runtime_advisor {
    /**
     * Builds all blueprints.
     *
     * @param array|null $facts For tests: rammb, cores, profile, dbfamily, ini (name => current value).
     * @return array{rows: array, php: string, redis: string, database: string, dbfamily: string}
     */
    public static function blueprint(?array $facts = null): array {
        global $DB;
        $memory = system_info::memory_mb();
        $f = $facts ?? [
            'rammb' => $memory['total'] ?? 4096,
            'cores' => system_info::cpu_cores() ?? 2,
            'profile' => topology_detector::active_profile(),
            'dbfamily' => $DB->get_dbfamily(),
            'ini' => self::current_ini(),
        ];
        $ram = max(1024, (int)$f['rammb']);
        $profile = $f['profile'];
        $aio = in_array($profile, [topology_detector::STANDALONE_AIO, topology_detector::SHARED_LOW], true);

        $opcachemem = $ram >= 16384 ? 512 : ($ram >= 4096 ? 256 : 128);
        $interned = $opcachemem >= 256 ? 32 : 16;
        $rec = [
            'opcache.enable' => '1',
            'opcache.memory_consumption' => (string)$opcachemem,
            'opcache.interned_strings_buffer' => (string)$interned,
            'opcache.max_accelerated_files' => '32531',
            'opcache.validate_timestamps' => '0',
            'opcache.revalidate_freq' => '60',
            'opcache.save_comments' => '1',
            'realpath_cache_size' => '4096K',
            'realpath_cache_ttl' => '600',
            'max_input_vars' => '5000',
            'memory_limit' => $ram >= 4096 ? '512M' : '256M',
        ];
        $why = [
            'opcache.enable' => 'why_opcache',
            'opcache.memory_consumption' => 'why_opcachememory',
            'opcache.interned_strings_buffer' => 'why_interned',
            'opcache.max_accelerated_files' => 'why_maxfiles',
            'opcache.validate_timestamps' => 'why_validate',
            'opcache.revalidate_freq' => 'why_revalidate',
            'opcache.save_comments' => 'why_savecomments',
            'realpath_cache_size' => 'why_realpath',
            'realpath_cache_ttl' => 'why_realpath',
            'max_input_vars' => 'why_maxinputvars',
            'memory_limit' => 'why_memorylimit',
        ];
        $rows = [];
        foreach ($rec as $name => $value) {
            $current = (string)($f['ini'][$name] ?? '');
            $rows[] = [
                'name' => $name,
                'current' => $current === '' ? '-' : $current,
                'recommended' => $value,
                'ok' => self::satisfies($name, $current, $value),
                'why' => $why[$name],
            ];
        }

        $php = "; Moodle PHP and OPcache settings, sized for {$ram} MB RAM ({$profile}).\n"
            . "; validate_timestamps=0 needs 'opcache_reset' or a PHP-FPM reload after every code deployment.\n";
        foreach ($rec as $name => $value) {
            $php .= "{$name} = {$value}\n";
        }

        $redisram = $aio ? max(256, (int)round($ram * 0.15)) : 0;
        $redis = $aio
            ? "# Redis on this server: about 15% of {$ram} MB RAM.\nmaxmemory {$redisram}mb\n"
            : "# Redis on its own server: about 70% of that server's RAM, e.g. for 8 GB:\nmaxmemory 5600mb\n";
        $redis .= "# Use separate Redis databases or instances for sessions and MUC.\n"
            . "# Sessions instance: never evict, a lost session logs a student out mid-quiz.\n"
            . "maxmemory-policy noeviction\n"
            . "# MUC instance (separate config file): evict least recently used cache keys.\n"
            . "# maxmemory-policy allkeys-lru\n"
            . "activedefrag yes\n"
            . "tcp-keepalive 60\n"
            . ($aio ? "# Local Redis: a UNIX socket avoids TCP overhead.\n"
                . "unixsocket /run/redis/redis.sock\nunixsocketperm 770\n" : '');

        $dbram = $aio ? (int)round($ram * 0.35) : 0;
        if ($f['dbfamily'] === 'postgres') {
            $database = $aio
                ? "# PostgreSQL on this server (shares RAM with PHP and Redis).\n"
                    . 'shared_buffers = ' . max(256, (int)round($ram * 0.15)) . "MB\n"
                    . 'effective_cache_size = ' . max(512, (int)round($ram * 0.35)) . "MB\n"
                : "# PostgreSQL on a dedicated server: 25% of its RAM, e.g. for 16 GB:\n"
                    . "shared_buffers = 4096MB\neffective_cache_size = 12288MB\n";
            $database .= "work_mem = 16MB\nmaintenance_work_mem = 256MB\nrandom_page_cost = 1.1\n"
                . "max_connections = " . max(100, ($f['cores'] ?? 2) * 50) . "\n";
        } else {
            $database = $aio
                ? "# MariaDB/MySQL on this server (shares RAM with PHP and Redis).\n"
                    . 'innodb_buffer_pool_size = ' . max(256, (int)$dbram) . "M\n"
                : "# MariaDB/MySQL on a dedicated server: about 70% of its RAM, e.g. for 16 GB:\n"
                    . "innodb_buffer_pool_size = 11G\n";
            $database .= "innodb_log_file_size = 512M\ninnodb_flush_log_at_trx_commit = 2\n"
                . "innodb_file_per_table = 1\nmax_connections = " . max(150, ($f['cores'] ?? 2) * 50) . "\n"
                . "character-set-server = utf8mb4\ncollation-server = utf8mb4_unicode_ci\n";
        }

        return ['rows' => $rows, 'php' => $php, 'redis' => $redis, 'database' => $database, 'dbfamily' => $f['dbfamily']];
    }

    /**
     * Current values of the settings the blueprint covers.
     *
     * @return array<string, string>
     */
    public static function current_ini(): array {
        $names = ['opcache.enable', 'opcache.memory_consumption', 'opcache.interned_strings_buffer',
            'opcache.max_accelerated_files', 'opcache.validate_timestamps', 'opcache.revalidate_freq', 'opcache.save_comments',
            'realpath_cache_size', 'realpath_cache_ttl', 'max_input_vars', 'memory_limit'];
        $out = [];
        foreach ($names as $name) {
            $value = ini_get($name);
            $out[$name] = $value === false ? '' : (string)$value;
        }
        return $out;
    }

    /**
     * Whether a current value meets the recommendation.
     *
     * Sizes and counts are "at least", switches must match. validate_timestamps=1 is
     * accepted as fine on non-production sites, so it is reported but never marked red.
     *
     * @param string $name
     * @param string $current
     * @param string $recommended
     * @return bool
     */
    public static function satisfies(string $name, string $current, string $recommended): bool {
        if ($current === '') {
            return false;
        }
        if ($name === 'opcache.validate_timestamps' || $name === 'opcache.revalidate_freq') {
            return true;
        }
        if (in_array($name, ['opcache.enable', 'opcache.save_comments'], true)) {
            return (bool)$current === (bool)$recommended;
        }
        $cur = system_info::ini_bytes($current);
        $rec = system_info::ini_bytes($recommended);
        return $cur === -1 || $cur >= $rec;
    }
}
