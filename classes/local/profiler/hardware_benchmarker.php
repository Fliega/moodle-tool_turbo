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

use tool_turbo\local\redis_client;

/**
 * Micro benchmarks of the pieces Moodle depends on.
 *
 * The tests are deliberately small (well under two seconds in total) so they can run
 * from the dashboard's ad hoc task or the CLI on a busy production node without
 * disturbing users. Medians are reported because single outliers are common on shared
 * virtual machines.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hardware_benchmarker {
    /** @var int Round trips per latency test. */
    private const SAMPLES = 25;

    /**
     * Runs all benchmarks.
     *
     * @return array<string, mixed>
     */
    public static function run(): array {
        global $CFG;
        $memory = system_info::memory_mb();
        $localcache = $CFG->localcachedir ?? ($CFG->dataroot . '/localcache');
        return [
            'hostname' => system_info::hostname(),
            'cpucores' => system_info::cpu_cores() ?? 0,
            'ramtotalmb' => $memory['total'] ?? 0,
            'ramfreemb' => $memory['available'] ?? 0,
            'diskscore' => self::disk_ops($localcache),
            'datarootscore' => self::disk_ops($CFG->dataroot . '/temp'),
            'dblatencyus' => self::db_latency(),
            'redislatencyus' => self::redis_latency(),
            'opcachehitrate' => system_info::web_runtime()['opcache']['hitrate'] ?? 0.0,
            'cpuscore' => self::cpu_score(),
        ];
    }

    /**
     * Small file write, read and delete operations per second in a directory.
     *
     * Moodle's local cache consists of thousands of small files, so this mirrors its real
     * access pattern better than a sequential throughput test. A network file system shows
     * up here as a low number, which is the reason localcachedir should be node local.
     *
     * @param string $dir
     * @return int Operations per second, 0 when the directory is not writable.
     */
    public static function disk_ops(string $dir): int {
        $base = rtrim($dir, '/') . '/tool_turbo_bench_' . getmypid();
        if (!@check_dir_exists($base, true, true)) {
            return 0;
        }
        $payload = str_repeat('x', 4096);
        $ops = 0;
        $start = hrtime(true);
        for ($i = 0; $i < 60; $i++) {
            $file = $base . '/f' . $i;
            if (@file_put_contents($file, $payload) === false) {
                break;
            }
            @file_get_contents($file);
            @unlink($file);
            $ops += 3;
        }
        $seconds = (hrtime(true) - $start) / 1e9;
        @rmdir($base);
        return $seconds > 0 ? (int)round($ops / $seconds) : 0;
    }

    /**
     * Median database round trip of a trivial query, in microseconds.
     *
     * @return int
     */
    public static function db_latency(): int {
        global $DB;
        $samples = [];
        for ($i = 0; $i < self::SAMPLES; $i++) {
            $start = hrtime(true);
            $DB->get_field_sql('SELECT 1');
            $samples[] = (hrtime(true) - $start) / 1000;
        }
        return (int)round(self::median($samples));
    }

    /**
     * Median Redis PING round trip of the first reachable endpoint, in microseconds.
     *
     * @return int 0 without Redis.
     */
    public static function redis_latency(): int {
        foreach (cache_inventory::redis_endpoints() as $endpoint) {
            $redis = redis_client::connect($endpoint);
            if (!$redis) {
                continue;
            }
            $samples = [];
            for ($i = 0; $i < self::SAMPLES; $i++) {
                $start = hrtime(true);
                $redis->ping();
                $samples[] = (hrtime(true) - $start) / 1000;
            }
            $redis->close();
            return (int)round(self::median($samples));
        }
        return 0;
    }

    /**
     * Rough single core speed: hashing and array work typical for PHP request handling.
     *
     * @return int Iterations per millisecond.
     */
    public static function cpu_score(): int {
        $start = hrtime(true);
        $data = [];
        for ($i = 0; $i < 20000; $i++) {
            $data[] = sha1((string)$i);
        }
        sort($data);
        $ms = (hrtime(true) - $start) / 1e6;
        return $ms > 0 ? (int)round(20000 / $ms) : 0;
    }

    /**
     * Median of a list.
     *
     * @param float[] $values
     * @return float
     */
    public static function median(array $values): float {
        if (!$values) {
            return 0.0;
        }
        sort($values);
        $mid = intdiv(count($values), 2);
        return count($values) % 2 ? (float)$values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    /**
     * Runs the benchmarks, scores them and stores the result.
     *
     * @return \stdClass The stored benchmark row.
     */
    public static function run_and_store(): \stdClass {
        global $DB;
        $raw = self::run();
        $score = \tool_turbo\local\score\speed_score::calculate($raw);
        $row = (object)[
            'topology' => topology_detector::active_profile(),
            'hostname' => $raw['hostname'],
            'cpucores' => $raw['cpucores'],
            'ramtotalmb' => $raw['ramtotalmb'],
            'ramfreemb' => $raw['ramfreemb'],
            'diskscore' => $raw['diskscore'],
            'datarootscore' => $raw['datarootscore'],
            'dblatencyus' => $raw['dblatencyus'],
            'redislatencyus' => $raw['redislatencyus'],
            'opcachehitrate' => $raw['opcachehitrate'],
            'ttfbavgms' => $score['ttfbavgms'],
            'score' => $score['total'],
            'details' => json_encode(['raw' => $raw, 'categories' => $score['categories'], 'advice' => $score['advice']]),
            'timecreated' => time(),
        ];
        $row->id = $DB->insert_record('tool_turbo_benchmarks', $row);
        \cache::make('tool_turbo', 'status')->delete('dashboard');
        \tool_turbo\event\benchmark_completed::fire((int)$row->id, ['score' => (int)$row->score, 'topology' => $row->topology]);
        return $row;
    }
}
