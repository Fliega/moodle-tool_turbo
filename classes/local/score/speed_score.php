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

namespace tool_turbo\local\score;

use tool_turbo\local\profiler\system_info;
use tool_turbo\local\profiler\topology_detector;

/**
 * Turbo speed score: 0 to 100, from five weighted categories.
 *
 * Every point has a reason the admin can act on, and each missing point produces an advice
 * item that links to the fix. The weights reflect where Moodle sites usually lose time:
 * caching and runtime first, then the database, then the front end and media.
 *
 *   Caching   30   OPcache, a memory cache that fits the topology, the MUC plan applied
 *   Runtime   20   OPcache sizing, timestamp validation, realpath cache, max_input_vars
 *   Database  20   Round trip latency, missing indexes from the last schema check
 *   Front end 15   JS caching, theme designer mode, lazy loading
 *   Media     15   Share of oversized course images already optimised
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class speed_score {
    /** @var array<string, int> Category weights. */
    public const WEIGHTS = ['caching' => 30, 'runtime' => 20, 'database' => 20, 'frontend' => 15, 'media' => 15];

    /**
     * Calculates the score.
     *
     * @param array $raw Benchmark measurements (see hardware_benchmarker::run()).
     * @param array|null $facts Optional overrides for tests: opcache (null: unknown), apcu, profile, mucpending, missingindexes,
     *     cachejs, themedesigner, lazy, mediacandidates, mediadone, ini.
     * @return array{total: int, categories: array, advice: array, ttfbavgms: int}
     */
    public static function calculate(array $raw, ?array $facts = null): array {
        $f = $facts ?? self::facts();
        $advice = [];
        $cat = [];

        // Caching.
        $points = 0;
        $op = $f['opcache'];
        if ($op === null) {
            $advice[] = self::advice('runtime', 'advice_webunknown', 'warning', 'blueprint');
        } else if ($op['enabled']) {
            $points += 12;
            $points += $op['hitrate'] >= 95 ? 6 : ($op['hitrate'] >= 85 ? 3 : 0);
            if ($op['hitrate'] < 95) {
                $advice[] = self::advice('caching', 'advice_opcachehitrate', 'warning', 'blueprint');
            }
        } else {
            $advice[] = self::advice('caching', 'advice_opcacheoff', 'error', 'blueprint');
        }
        $needsmemcache = $f['profile'] !== topology_detector::SHARED_LOW;
        if (!$needsmemcache || $f['apcu'] || $f['redis']) {
            $points += 7;
        } else if ($op !== null) {
            $advice[] = self::advice('caching', 'advice_nomemcache', 'warning', 'blueprint');
        }
        if ($f['mucpending'] === 0) {
            $points += 5;
        } else {
            $advice[] = self::advice('caching', 'advice_mucplan', 'info', 'muc');
        }
        $cat['caching'] = min(self::WEIGHTS['caching'], $points);

        // Runtime.
        $points = 0;
        $ini = $f['ini'];
        $enabled = !empty($op['enabled']);
        if ($enabled && $op['maxfiles'] >= 20000 && $op['memorymb'] >= 192) {
            $points += 6;
        } else if ($enabled) {
            $advice[] = self::advice('runtime', 'advice_opcachesize', 'warning', 'blueprint');
        }
        if ($enabled && !$op['validate']) {
            $points += 4;
        } else if ($enabled) {
            $advice[] = self::advice('runtime', 'advice_validatetimestamps', 'info', 'blueprint');
        }
        if ($ini['realpath'] >= 4 * 1048576) {
            $points += 4;
        } else if ($op !== null) {
            $advice[] = self::advice('runtime', 'advice_realpath', 'info', 'blueprint');
        }
        if ($ini['maxinputvars'] >= 5000) {
            $points += 6;
        } else if ($op !== null) {
            $advice[] = self::advice('runtime', 'advice_maxinputvars', 'error', 'blueprint');
        }
        $cat['runtime'] = min(self::WEIGHTS['runtime'], $points);

        // Database.
        $points = 0;
        $latency = (int)($raw['dblatencyus'] ?? 0);
        if ($latency > 0) {
            $points += $latency < 500 ? 12 : ($latency < 1500 ? 8 : ($latency < 4000 ? 4 : 1));
            if ($latency >= 1500) {
                $advice[] = self::advice('database', 'advice_dblatency', 'warning', 'blueprint');
            }
        }
        if ($f['missingindexes'] === null) {
            $points += 4;
            $advice[] = self::advice('database', 'advice_dbcheck', 'info', 'database');
        } else if ($f['missingindexes'] === 0) {
            $points += 8;
        } else {
            $advice[] = self::advice('database', 'advice_missingindexes', 'error', 'database');
        }
        $cat['database'] = min(self::WEIGHTS['database'], $points);

        // Front end.
        $points = 0;
        if ($f['cachejs']) {
            $points += 6;
        } else {
            $advice[] = self::advice('frontend', 'advice_cachejs', 'error', 'settings');
        }
        if (!$f['themedesigner']) {
            $points += 6;
        } else {
            $advice[] = self::advice('frontend', 'advice_themedesigner', 'error', 'settings');
        }
        if ($f['lazy']) {
            $points += 3;
        } else {
            $advice[] = self::advice('frontend', 'advice_lazy', 'info', 'settings');
        }
        $cat['frontend'] = min(self::WEIGHTS['frontend'], $points);

        // Media.
        $candidates = (int)$f['mediacandidates'];
        $done = (int)$f['mediadone'];
        $cat['media'] = $candidates + $done === 0 ? self::WEIGHTS['media']
            : (int)round(self::WEIGHTS['media'] * $done / max(1, $candidates + $done));
        if ($candidates > 0) {
            $advice[] = self::advice('media', 'advice_media', 'info', 'media', $candidates);
        }

        $severity = ['error' => 0, 'warning' => 1, 'info' => 2];
        usort($advice, static fn($a, $b) => $severity[$a['severity']] <=> $severity[$b['severity']]);

        return [
            'total' => (int)array_sum($cat),
            'categories' => $cat,
            'advice' => $advice,
            'ttfbavgms' => self::ttfb_average(),
        ];
    }

    /**
     * Collects the live facts the score depends on.
     *
     * @return array
     */
    public static function facts(): array {
        global $CFG, $DB;
        $dbfinding = \tool_turbo\local\findings::latest('database');
        $web = system_info::web_runtime();
        return [
            'opcache' => $web['opcache'] ?? null,
            'apcu' => !empty($web['apcu']),
            'redis' => (bool)\tool_turbo\local\profiler\cache_inventory::redis_endpoints(),
            'profile' => topology_detector::active_profile(),
            'mucpending' => count(\tool_turbo\local\engine\muc_optimizer::plan()['changes']),
            'missingindexes' => $dbfinding ? (int)($dbfinding['missingindexes'] ?? 0) : null,
            'cachejs' => !empty($CFG->cachejs),
            'themedesigner' => !empty($CFG->themedesignermode),
            'lazy' => (bool)get_config('tool_turbo', 'lazyload'),
            'mediacandidates' => \tool_turbo\local\engine\media_optimizer::count_candidates(),
            'mediadone' => $DB->count_records('tool_turbo_media_log', ['status' => 'optimised']),
            'ini' => [
                'realpath' => (int)($web['realpath'] ?? 0),
                'maxinputvars' => (int)($web['maxinputvars'] ?? 0),
            ],
        ];
    }

    /**
     * Average sampled server time of the last 24 hours.
     *
     * @return int Milliseconds, 0 without samples.
     */
    public static function ttfb_average(): int {
        global $DB;
        return (int)round((float)$DB->get_field_sql(
            'SELECT AVG(ttfbms) FROM {tool_turbo_telemetry} WHERE timecreated > ?',
            [time() - DAYSECS]
        ));
    }

    /**
     * Builds an advice item.
     *
     * @param string $category
     * @param string $string Language string key.
     * @param string $severity error, warning or info.
     * @param string $target Where the fix lives: blueprint, muc, database, settings or media.
     * @param mixed $a String placeholder value.
     * @return array
     */
    private static function advice(string $category, string $string, string $severity, string $target, $a = null): array {
        return ['category' => $category, 'string' => $string, 'severity' => $severity, 'target' => $target, 'a' => $a];
    }
}
