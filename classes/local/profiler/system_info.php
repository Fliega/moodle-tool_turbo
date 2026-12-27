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
 * Read-only access to the runtime and host facts every engine needs.
 *
 * Everything here works without shell access: Linux values come from /proc, PHP values
 * from the extensions themselves. On hosts where /proc is not readable (open_basedir,
 * some shared hosts) the methods return null and callers degrade to "unknown" instead
 * of guessing.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class system_info {
    /**
     * Number of CPU cores visible to this PHP process.
     *
     * @return int|null
     */
    public static function cpu_cores(): ?int {
        $info = self::read('/proc/cpuinfo');
        if ($info !== null) {
            $count = preg_match_all('/^processor\s*:/m', $info);
            if ($count > 0) {
                return $count;
            }
        }
        $env = getenv('NUMBER_OF_PROCESSORS');
        return $env !== false ? max(1, (int)$env) : null;
    }

    /**
     * Total and available RAM in MB.
     *
     * In a container the cgroup memory limit is used when it is lower than the host RAM,
     * because that is the real budget of the process.
     *
     * @return array{total: int|null, available: int|null}
     */
    public static function memory_mb(): array {
        $total = null;
        $available = null;
        $info = self::read('/proc/meminfo');
        if ($info !== null) {
            if (preg_match('/^MemTotal:\s+(\d+)/m', $info, $m)) {
                $total = intdiv((int)$m[1], 1024);
            }
            if (preg_match('/^MemAvailable:\s+(\d+)/m', $info, $m)) {
                $available = intdiv((int)$m[1], 1024);
            }
        }
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            $limit = self::read($file);
            if ($limit !== null && ctype_digit(trim($limit))) {
                $limitmb = intdiv((int)trim($limit), 1048576);
                if ($limitmb > 0 && ($total === null || $limitmb < $total)) {
                    $total = $limitmb;
                    // The host may have more free memory than the container may use.
                    $available = $available === null ? null : min($available, $limitmb);
                }
                break;
            }
        }
        return ['total' => $total, 'available' => $available];
    }

    /**
     * Load average per core over the last minute, or null where unsupported.
     *
     * @return float|null
     */
    public static function load_per_core(): ?float {
        if (!function_exists('sys_getloadavg')) {
            return null;
        }
        $load = sys_getloadavg();
        if (!is_array($load) || !isset($load[0])) {
            return null;
        }
        return round((float)$load[0] / max(1, self::cpu_cores() ?? 1), 2);
    }

    /**
     * Whether the process runs in a container (Docker, Kubernetes, Podman).
     *
     * @return bool
     */
    public static function in_container(): bool {
        if (getenv('KUBERNETES_SERVICE_HOST') !== false || file_exists('/.dockerenv') || file_exists('/run/.containerenv')) {
            return true;
        }
        $cgroup = self::read('/proc/1/cgroup');
        return $cgroup !== null && (bool)preg_match('/docker|kubepods|containerd|libpod/', $cgroup);
    }

    /**
     * File system type of the mount that holds a path, e.g. ext4, xfs, nfs4.
     *
     * @param string $path
     * @return string|null
     */
    public static function filesystem_type(string $path): ?string {
        $mounts = self::read('/proc/mounts');
        $real = realpath($path);
        if ($mounts === null || $real === false) {
            return null;
        }
        $best = '';
        $type = null;
        foreach (explode("\n", $mounts) as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (count($parts) < 3) {
                continue;
            }
            $mountpoint = str_replace('\040', ' ', $parts[1]);
            if (str_starts_with($real . '/', rtrim($mountpoint, '/') . '/') && strlen($mountpoint) > strlen($best)) {
                $best = $mountpoint;
                $type = $parts[2];
            }
        }
        return $type;
    }

    /**
     * Whether a file system type is a network or cluster file system.
     *
     * @param string|null $type
     * @return bool
     */
    public static function is_network_fs(?string $type): bool {
        return $type !== null && (bool)preg_match(
            '/^(nfs|nfs4|cifs|smb|smbfs|glusterfs|fuse\.glusterfs|ceph|fuse\.s3fs|efs|lustre|gpfs|ocfs2|gfs2)/i',
            $type
        );
    }

    /**
     * APCu status.
     *
     * @return array{enabled: bool, memorymb: int, freemb: int}
     */
    public static function apcu(): array {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            return ['enabled' => false, 'memorymb' => 0, 'freemb' => 0];
        }
        $info = @apcu_sma_info(true);
        $total = (int)(($info['num_seg'] ?? 1) * ($info['seg_size'] ?? 0));
        return [
            'enabled' => true,
            'memorymb' => intdiv($total, 1048576),
            'freemb' => intdiv((int)($info['avail_mem'] ?? 0), 1048576),
        ];
    }

    /**
     * OPcache status of this PHP pool.
     *
     * @return array{enabled: bool, hitrate: float, memorymb: int, freemb: int, files: int, maxfiles: int,
     *     internedmb: int, internedfreemb: int, validate: bool}
     */
    public static function opcache(): array {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (!is_array($status) || empty($status['opcache_enabled'])) {
            return ['enabled' => false, 'hitrate' => 0.0, 'memorymb' => 0, 'freemb' => 0, 'files' => 0, 'maxfiles' => 0,
                'internedmb' => 0, 'internedfreemb' => 0, 'validate' => (bool)ini_get('opcache.validate_timestamps')];
        }
        $mem = $status['memory_usage'] ?? [];
        $strings = $status['interned_strings_usage'] ?? [];
        return [
            'enabled' => true,
            'hitrate' => round((float)($status['opcache_statistics']['opcache_hit_rate'] ?? 0), 2),
            'memorymb' => intdiv(
                (int)(($mem['used_memory'] ?? 0) + ($mem['free_memory'] ?? 0) + ($mem['wasted_memory'] ?? 0)),
                1048576
            ),
            'freemb' => intdiv((int)($mem['free_memory'] ?? 0), 1048576),
            'files' => (int)($status['opcache_statistics']['num_cached_scripts'] ?? 0),
            'maxfiles' => (int)ini_get('opcache.max_accelerated_files'),
            'internedmb' => intdiv((int)($strings['buffer_size'] ?? 0), 1048576),
            'internedfreemb' => intdiv((int)($strings['free_memory'] ?? 0), 1048576),
            'validate' => (bool)ini_get('opcache.validate_timestamps'),
        ];
    }

    /**
     * PHP settings and memory caches of this process.
     *
     * @return array{opcache: array, apcu: bool, realpath: int, maxinputvars: int}
     */
    public static function runtime(): array {
        return [
            'opcache' => self::opcache(),
            'apcu' => self::apcu()['enabled'],
            'realpath' => self::ini_bytes(ini_get('realpath_cache_size')),
            'maxinputvars' => (int)ini_get('max_input_vars'),
        ];
    }

    /**
     * The same facts for the web server. Cron and the command line have PHP settings of their own, usually without OPcache
     * and APCu, so they use what a Turbo page saw last.
     *
     * @param bool $cli
     * @return array|null Null when no page has been opened yet.
     */
    public static function web_runtime(bool $cli = CLI_SCRIPT): ?array {
        return $cli ? \tool_turbo\local\findings::latest('runtime') : self::runtime();
    }

    /**
     * Keeps the facts of the web server for cron. Called by the pages of the tool.
     *
     * @param int $maxage Seconds a stored result stays good enough.
     */
    public static function remember_runtime(int $maxage = HOURSECS): void {
        $last = \tool_turbo\local\findings::latest('runtime');
        if (!$last || $last['_time'] <= time() - $maxage) {
            \tool_turbo\local\findings::store('runtime', self::runtime());
        }
    }

    /**
     * Converts a php.ini size such as 256M to bytes.
     *
     * @param string|false $value
     * @return int -1 for unlimited.
     */
    public static function ini_bytes(string|false $value): int {
        if ($value === false || $value === '') {
            return 0;
        }
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        $unit = strtolower(substr($value, -1));
        $number = (int)$value;
        return match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Whether a host string points to this machine.
     *
     * @param string $host Host, host:port or socket path.
     * @return bool
     */
    public static function is_local_host(string $host): bool {
        $name = preg_replace('/:\d+$/', '', strtolower(trim($host)));
        return self::is_loopback($host) || $name === strtolower(gethostname() ?: '');
    }

    /**
     * Whether an address means another server on every machine: localhost or a socket. A Redis cluster has several addresses.
     *
     * @param string $address
     * @return bool
     */
    public static function is_loopback(string $address): bool {
        foreach (preg_split('/[\s,]+/', strtolower(trim($address))) as $host) {
            $host = preg_replace('#^(tls|ssl|tcp|redis|rediss)://#', '', $host);
            if ($host === '' || $host[0] === '/' || str_starts_with($host, 'unix:')) {
                return true;
            }
            if (preg_match('/^(localhost|127(\.\d+){3}|\[::1\])(:\d+)?$|^::1$/', $host)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Name of this web node, used to tell cluster nodes apart in reports.
     *
     * @return string
     */
    public static function hostname(): string {
        return \core_text::substr((string)(gethostname() ?: 'unknown'), 0, 255);
    }

    /**
     * Reads a small system file, null when unreadable.
     *
     * @param string $path
     * @return string|null
     */
    private static function read(string $path): ?string {
        if (!@is_readable($path)) {
            return null;
        }
        $content = @file_get_contents($path, false, null, 0, 1048576);
        return $content === false ? null : $content;
    }
}
