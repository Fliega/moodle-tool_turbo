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

namespace tool_turbo\output;

use moodle_url;
use renderer_base;
use tool_turbo\local\engine\cache_warmer;
use tool_turbo\local\engine\exam_shield;
use tool_turbo\local\engine\media_optimizer;
use tool_turbo\local\engine\muc_optimizer;
use tool_turbo\local\engine\task_governor;
use tool_turbo\local\findings;
use tool_turbo\local\profiler\topology_detector;
use tool_turbo\local\score\speed_score;

/**
 * Turbo Command Center data.
 *
 * Reads stored results only (benchmarks, findings, snapshots). The page never runs a
 * benchmark or audit itself, so it renders in a few milliseconds even on a struggling
 * server, which is exactly when admins open it.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard implements \renderable, \templatable {
    /**
     * Template data.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $context = \context_system::instance();
        $canoptimize = has_capability('tool/turbo:optimize', $context);
        $canbenchmark = has_capability('tool/turbo:benchmark', $context);
        $action = (new moodle_url('/admin/tool/turbo/action.php'))->out(false);

        $benchmarks = array_values($DB->get_records('tool_turbo_benchmarks', null, 'timecreated DESC', '*', 0, 20));
        $latest = $benchmarks[0] ?? null;
        $details = $latest ? (json_decode((string)$latest->details, true) ?: []) : [];
        $categories = [];
        foreach (speed_score::WEIGHTS as $name => $max) {
            $value = (int)($details['categories'][$name] ?? 0);
            $categories[] = [
                'name' => get_string('cat_' . $name, 'tool_turbo'),
                'value' => $value,
                'max' => $max,
                'percent' => $latest ? (int)round(100 * $value / $max) : 0,
                'low' => $latest && $value < $max * 0.5,
            ];
        }
        $score = $latest ? (int)$latest->score : null;

        $advice = [];
        foreach (array_slice((array)($details['advice'] ?? []), 0, 6) as $item) {
            $advice[] = [
                'text' => get_string($item['string'], 'tool_turbo', $item['a'] ?? null),
                'severity' => $item['severity'],
                'iserror' => $item['severity'] === 'error',
                'iswarning' => $item['severity'] === 'warning',
                'url' => self::target_url($item['target']),
                'category' => get_string('cat_' . $item['category'], 'tool_turbo'),
            ];
        }

        $detected = topology_detector::detect();
        $active = topology_detector::active_profile();
        $plan = muc_optimizer::plan($active);
        $media = media_optimizer::totals();
        $redis = findings::latest('redis');
        $db = findings::latest('database');
        $warm = findings::latest('warm');
        $shield = $DB->get_records_select(
            'tool_turbo_exam_windows',
            "status IN ('active', 'scheduled')",
            null,
            'timestart ASC',
            '*',
            0,
            1
        );
        $shield = $shield ? reset($shield) : null;
        $ttfb = speed_score::ttfb_average();

        $redistext = get_string('redis_none', 'tool_turbo');
        $redisstate = 'muted';
        if ($redis && !empty($redis['status'])) {
            $worst = max(array_map(static fn($r) => (int)$r['usedpercent'], $redis['status']));
            $redistext = get_string('redis_summary', 'tool_turbo', (object)['count' => count($redis['status']),
                'used' => $worst]);
            $limit = (int)get_config('tool_turbo', 'redisthreshold') ?: 85;
            $redisstate = $worst >= $limit ? 'bad' : ($worst >= 70 ? 'warn' : 'good');
            $lost = array_column(array_filter($redis['status'], static fn($r) => !$r['reachable']), 'label');
            if ($lost) {
                $redistext = implode(', ', $lost) . ': ' . get_string('unreachable', 'tool_turbo');
                $redisstate = 'bad';
            }
        }

        $spark = self::sparkline(array_reverse(array_map(static fn($b) => (int)$b->score, $benchmarks)));
        $snapshots = [];
        foreach (\tool_turbo\local\remediation\snapshot_manager::recent(8) as $snap) {
            $snapshots[] = [
                'id' => $snap->id,
                'type' => get_string('snap_' . $snap->actiontype, 'tool_turbo'),
                'target' => $snap->target,
                'source' => get_string('engine_' . $snap->source, 'tool_turbo'),
                'time' => userdate($snap->timecreated, get_string('strftimedatetimeshort', 'core_langconfig')),
                'reverted' => (bool)$snap->reverted,
                'canrevert' => $canoptimize && !$snap->reverted,
            ];
        }

        $queued = 0;
        foreach (['warm_caches', 'run_benchmark', 'exam_prewarm'] as $task) {
            $queued += count(\core\task\manager::get_adhoc_tasks('\\tool_turbo\\task\\' . $task));
        }

        $engines = [
            [
                'key' => 'warm', 'title' => get_string('engine_cache_warmer', 'tool_turbo'),
                'state' => cache_warmer::is_ready() ? 'good' : 'warn',
                'statetext' => get_string(cache_warmer::is_ready() ? 'state_warm' : 'state_cold', 'tool_turbo'),
                'detail' => $warm ? get_string('lastrun', 'tool_turbo', userdate(
                    $warm['_time'],
                    get_string('strftimedatetimeshort', 'core_langconfig')
                )) : get_string('neverrun', 'tool_turbo'),
                'action' => $canoptimize ? 'warm' : '', 'actionlabel' => get_string('warmnow', 'tool_turbo'),
            ],
            [
                'key' => 'muc', 'title' => get_string('engine_muc_optimizer', 'tool_turbo'),
                'state' => $plan['changes'] ? 'warn' : 'good',
                'statetext' => $plan['changes'] ? get_string('muc_pending', 'tool_turbo', count($plan['changes']))
                    : get_string('muc_ok', 'tool_turbo'),
                'detail' => get_string('muc_stores', 'tool_turbo', (object)['apcu' => count($plan['stores']['apcu']),
                    'redis' => count($plan['stores']['redis'])]),
                'link' => (new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'muc']))->out(false),
                'linklabel' => get_string('previewplan', 'tool_turbo'),
            ],
            [
                'key' => 'redis', 'title' => get_string('engine_redis_guardian', 'tool_turbo'),
                'state' => $redisstate, 'statetext' => $redistext,
                'detail' => get_config('tool_turbo', 'redisguard') ? get_string('guard_on', 'tool_turbo')
                    : get_string('guard_off', 'tool_turbo'),
                'link' => (new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'redis']))->out(false),
                'linklabel' => get_string('details', 'tool_turbo'),
            ],
            [
                'key' => 'media', 'title' => get_string('engine_media_optimizer', 'tool_turbo'),
                'state' => get_config('tool_turbo', 'media') ? 'good' : 'muted',
                'statetext' => get_string('media_summary', 'tool_turbo', (object)['done' => $media['optimised'],
                    'saved' => display_size($media['saved'])]),
                'detail' => get_string('media_pending', 'tool_turbo', $media['pending']),
                'link' => (new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'media']))->out(false),
                'linklabel' => get_string('details', 'tool_turbo'),
            ],
            [
                'key' => 'database', 'title' => get_string('engine_db_tuner', 'tool_turbo'),
                'state' => $db === null ? 'muted' : ((int)$db['missingindexes'] > 0 ? 'bad' : 'good'),
                'statetext' => $db === null ? get_string('neverrun', 'tool_turbo')
                    : get_string('db_summary', 'tool_turbo', (int)$db['missingindexes']),
                'detail' => task_governor::in_quiet_window() ? get_string('quietnow', 'tool_turbo')
                    : get_string('notquietnow', 'tool_turbo'),
                'action' => $canbenchmark ? 'audit' : '', 'actionlabel' => get_string('runaudit', 'tool_turbo'),
                'link' => (new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'database']))->out(false),
                'linklabel' => get_string('details', 'tool_turbo'),
            ],
            [
                'key' => 'frontend', 'title' => get_string('engine_frontend_accelerator', 'tool_turbo'),
                'state' => get_config('tool_turbo', 'lazyload') ? 'good' : 'muted',
                'statetext' => get_string(get_config('tool_turbo', 'lazyload') ? 'lazy_on' : 'lazy_off', 'tool_turbo'),
                'detail' => get_string(
                    'hints_count',
                    'tool_turbo',
                    count(\tool_turbo\local\engine\frontend_accelerator::origins())
                ),
                'link' => (new moodle_url('/admin/settings.php', ['section' => 'tool_turbo_frontend']))->out(false),
                'linklabel' => get_string('settings', 'core'),
            ],
            [
                'key' => 'profiler', 'title' => get_string('engine_bottleneck_profiler', 'tool_turbo'),
                'state' => get_config('tool_turbo', 'profiler') ? 'good' : 'muted',
                'statetext' => $ttfb ? get_string('ttfb_avg', 'tool_turbo', $ttfb) : get_string('nosamples', 'tool_turbo'),
                'detail' => get_string('samplerate_now', 'tool_turbo', (string)get_config('tool_turbo', 'samplerate')),
                'link' => (new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'bottlenecks']))->out(false),
                'linklabel' => get_string('details', 'tool_turbo'),
            ],
        ];
        foreach ($engines as &$engine) {
            $engine += ['action' => '', 'actionlabel' => '', 'link' => '', 'linklabel' => ''];
            $engine['isgood'] = $engine['state'] === 'good';
            $engine['iswarn'] = $engine['state'] === 'warn';
            $engine['isbad'] = $engine['state'] === 'bad';
        }
        unset($engine);

        return [
            'actionurl' => $action,
            'sesskey' => sesskey(),
            'hasscore' => $score !== null,
            'score' => $score ?? 0,
            'scoreclass' => $score === null ? 'none' : ($score >= 80 ? 'good' : ($score >= 55 ? 'warn' : 'bad')),
            'dash' => $score === null ? 0 : round(2 * M_PI * 54 * $score / 100, 1),
            'circumference' => round(2 * M_PI * 54, 1),
            'scoretime' => $latest ? userdate($latest->timecreated, get_string('strftimedatetimeshort', 'core_langconfig')) : '',
            'scorehost' => $latest->hostname ?? '',
            'categories' => $categories,
            'advice' => $advice,
            'hasadvice' => !empty($advice),
            'canbenchmark' => $canbenchmark,
            'canoptimize' => $canoptimize,
            'queued' => $queued,
            'profile' => get_string('topology_' . $active, 'tool_turbo'),
            'profilekey' => $active,
            'profileoverride' => (string)get_config('tool_turbo', 'topology') !== '',
            'detected' => get_string('topology_' . $detected['profile'], 'tool_turbo'),
            'confidence' => $detected['confidence'],
            'topologyurl' => (new moodle_url('/admin/tool/turbo/index.php', ['view' => 'topology']))->out(false),
            'warm' => cache_warmer::is_ready(),
            'shieldactive' => $shield && $shield->status === 'active',
            'shieldscheduled' => $shield && $shield->status === 'scheduled',
            'shieldname' => $shield ? $shield->name : '',
            'shieldtime' => $shield ? userdate(
                $shield->status === 'active' ? $shield->timeend : $shield->timestart,
                get_string('strftimedatetimeshort', 'core_langconfig')
            ) : '',
            'shieldurl' => (new moodle_url('/admin/tool/turbo/examshield.php'))->out(false),
            'engines' => $engines,
            'spark' => $spark,
            'hasspark' => count($benchmarks) > 1,
            'snapshots' => $snapshots,
            'hassnapshots' => !empty($snapshots),
            'enabled' => (bool)get_config('tool_turbo', 'enabled'),
            'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'tool_turbo_general']))->out(false),
            'profileme' => (bool)get_user_preferences('tool_turbo_profileme', 0),
        ];
    }

    /**
     * Where an advice item is fixed.
     *
     * @param string $target
     * @return string
     */
    public static function target_url(string $target): string {
        $url = match ($target) {
            'blueprint' => new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'blueprint']),
            'muc' => new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'muc']),
            'database' => new moodle_url('/admin/tool/turbo/report.php', ['tab' => 'database']),
            'media' => new moodle_url('/admin/settings.php', ['section' => 'tool_turbo_media']),
            default => new moodle_url('/admin/settings.php', ['section' => 'tool_turbo_frontend']),
        };
        return $url->out(false);
    }

    /**
     * SVG polyline points for the score history.
     *
     * @param int[] $scores Oldest first.
     * @return string
     */
    public static function sparkline(array $scores): string {
        $n = count($scores);
        if ($n < 2) {
            return '';
        }
        $points = [];
        foreach ($scores as $i => $score) {
            $points[] = round($i * 300 / ($n - 1), 1) . ',' . round(60 - max(0, min(100, $score)) * 0.56, 1);
        }
        return implode(' ', $points);
    }
}
