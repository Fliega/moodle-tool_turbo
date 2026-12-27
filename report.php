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

/**
 * Turbo reports: bottlenecks, cache routing, Redis, database, media, traffic, blueprint, sessions.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use tool_turbo\local\engine\media_optimizer;
use tool_turbo\local\engine\muc_optimizer;
use tool_turbo\local\engine\task_governor;
use tool_turbo\local\findings;
use tool_turbo\local\profiler\bottleneck_profiler;
use tool_turbo\local\profiler\runtime_advisor;

$tabs = ['bottlenecks', 'muc', 'redis', 'database', 'media', 'traffic', 'blueprint', 'sessions'];
$tab = optional_param('tab', 'bottlenecks', PARAM_ALPHA);
$tab = in_array($tab, $tabs, true) ? $tab : 'bottlenecks';
$period = optional_param('period', 1, PARAM_INT);
$period = in_array($period, [1, 7, 30], true) ? $period : 1;

admin_externalpage_setup('tool_turbo_report', '', ['tab' => $tab]);
$context = context_system::instance();
require_capability('tool/turbo:view', $context);
$canoptimize = has_capability('tool/turbo:optimize', $context);
$canbenchmark = has_capability('tool/turbo:benchmark', $context);
$PAGE->requires->js_call_amd('tool_turbo/dashboard', 'init', ['[data-region="tturbo-root"]']);

$tabrow = [];
foreach ($tabs as $name) {
    $tabrow[] = new tabobject(
        $name,
        new moodle_url('/admin/tool/turbo/report.php', ['tab' => $name]),
        get_string('tab_' . $name, 'tool_turbo')
    );
}
$fmt = get_string('strftimedatetimeshort', 'core_langconfig');
$ctx = ['actionurl' => (new moodle_url('/admin/tool/turbo/action.php'))->out(false), 'sesskey' => sesskey(),
    'canoptimize' => $canoptimize, 'canbenchmark' => $canbenchmark];

switch ($tab) {
    case 'bottlenecks':
        $since = time() - $period * DAYSECS;
        $ctx += [
            'pages' => bottleneck_profiler::slow_pages($since),
            'components' => bottleneck_profiler::slow_components($since),
            'periods' => array_map(static fn($d) => ['days' => $d, 'label' => get_string('numdays', '', $d),
                'selected' => $d === $period, 'url' => (new moodle_url(
                    '/admin/tool/turbo/report.php',
                    ['tab' => 'bottlenecks', 'period' => $d]
                ))->out(false)], [1, 7, 30]),
            'profileme' => (bool)get_user_preferences('tool_turbo_profileme', 0),
            'samplerate' => (string)get_config('tool_turbo', 'samplerate'),
        ];
        $ctx['haspages'] = !empty($ctx['pages']);
        break;

    case 'muc':
        $plan = muc_optimizer::plan();
        $label = static fn(array $stores): string => $stores ? implode(', ', $stores) : get_string('modedefault', 'tool_turbo');
        $ctx += [
            'profile' => get_string('topology_' . $plan['profile'], 'tool_turbo'),
            'changes' => array_map(static fn($c) => ['definition' => $c['definition'], 'tier' => get_string(
                'tier_' . $c['tier'],
                'tool_turbo'
            ), 'from' => $label($c['from']), 'to' => $label($c['to'])], $plan['changes']),
            'unchanged' => array_map(static fn($c) => ['definition' => $c['definition'], 'tier' => get_string(
                'tier_' . $c['tier'],
                'tool_turbo'
            ), 'store' => $c['store']], $plan['unchanged']),
            'skipped' => array_map(static fn($c) => ['definition' => $c['definition'],
                'reason' => get_string($c['reason'], 'tool_turbo')], $plan['skipped']),
            'apcu' => implode(', ', $plan['stores']['apcu']) ?: '-',
            'redis' => implode(', ', $plan['stores']['redis']) ?: '-',
            'oneserver' => $plan['oneserver'],
            'topologyurl' => (new moodle_url('/admin/tool/turbo/index.php', ['view' => 'topology']))->out(false),
            'storesurl' => (new moodle_url('/cache/admin.php'))->out(false),
        ];
        $ctx['haschanges'] = !empty($ctx['changes']);
        break;

    case 'redis':
        $finding = findings::latest('redis');
        $ctx += [
            'status' => $finding['status'] ?? [],
            'serializer' => array_map(static fn($r) => $r + ['canfix' => !$r['optimal']], $finding['serializer'] ?? []),
            'checked' => $finding ? userdate($finding['_time'], $fmt) : '',
            'demoted' => $finding['demoted'] ?? [],
            'threshold' => (int)(get_config('tool_turbo', 'redisthreshold') ?: 85),
            'hasredis' => (bool)\tool_turbo\local\profiler\cache_inventory::redis_endpoints(),
        ];
        foreach ($ctx['status'] as &$row) {
            $row['state'] = !$row['reachable'] ? 'bad' : ($row['usedpercent'] >= $ctx['threshold'] ? 'bad'
                : ($row['usedpercent'] >= 70 ? 'warn' : 'good'));
            $row['policywarn'] = $row['source'] === 'session' && !in_array($row['policy'], ['noeviction', ''], true);
        }
        unset($row);
        break;

    case 'database':
        $finding = findings::latest('database');
        $ctx += [
            'checked' => $finding ? userdate($finding['_time'], $fmt) : '',
            'missingindexes' => (int)($finding['missingindexes'] ?? 0),
            'issues' => $finding['issues'] ?? [],
            'tables' => array_slice($finding['tables'] ?? [], 0, 15),
            'bloat' => findings::latest('bloat'),
            'quiet' => task_governor::in_quiet_window(),
            'dboptimize' => (bool)get_config('tool_turbo', 'dboptimize'),
        ];
        $ctx['hasfinding'] = $finding !== null;
        $ctx['hasissues'] = !empty($ctx['issues']);
        break;

    case 'media':
        $totals = media_optimizer::totals();
        $rows = $DB->get_records('tool_turbo_media_log', null, 'timemodified DESC', '*', 0, 30);
        $fs = get_file_storage();
        $ctx += [
            'optimised' => $totals['optimised'],
            'saved' => display_size($totals['saved']),
            'pending' => $totals['pending'],
            'enabled' => (bool)get_config('tool_turbo', 'media'),
            'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'tool_turbo_media']))->out(false),
            'rows' => array_values(array_map(static function ($r) use ($fs, $fmt) {
                $file = $fs->get_file_by_id((int)$r->fileid);
                return [
                    'id' => $r->id,
                    'filename' => $file ? $file->get_filename() : '#' . $r->fileid,
                    'area' => $file ? $file->get_component() . '/' . $file->get_filearea() : '',
                    'before' => display_size((int)$r->filesizeold),
                    'after' => display_size((int)$r->filesizenew),
                    'width' => $r->widthold . ($r->widthnew && $r->widthnew != $r->widthold ? ' → ' . $r->widthnew : '') . ' px',
                    'status' => get_string('mediastatus_' . $r->status, 'tool_turbo'),
                    'note' => media_optimizer::note_text((string)$r->note),
                    'canrevert' => $r->status === 'optimised',
                    'time' => userdate($r->timemodified, $fmt),
                ];
            }, $rows)),
        ];
        $ctx['hasrows'] = !empty($ctx['rows']);
        break;

    case 'traffic':
        $grid = task_governor::heatmap();
        $max = 1;
        foreach ($grid as $day) {
            foreach ($day as $cell) {
                $max = max($max, $cell['avgrequests']);
            }
        }
        $days = [];
        foreach ([1, 2, 3, 4, 5, 6, 0] as $d) {
            $cells = [];
            foreach ($grid[$d] as $h => $cell) {
                $cells[] = ['hour' => $h, 'value' => $cell['avgrequests'], 'quiet' => $cell['quiet'],
                    'level' => (int)min(5, ceil(5 * $cell['avgrequests'] / $max)), 'load' => $cell['avgload']];
            }
            $days[] = ['name' => get_string(
                ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'][$d],
                'calendar'
            ), 'cells' => $cells];
        }
        $ctx += ['days' => $days, 'hours' => array_map(static fn($h) => ['h' => sprintf('%02d', $h)], range(0, 23)),
            'learned' => $DB->record_exists('tool_turbo_traffic_map', []),
            'mode' => get_string('windowmode_' . (get_config('tool_turbo', 'windowmode') ?: 'learned'), 'tool_turbo'),
            'timezone' => core_date::get_server_timezone()];
        break;

    case 'blueprint':
        $bp = runtime_advisor::blueprint();
        $ctx += [
            'rows' => array_map(static fn($r) => $r + ['whytext' => get_string($r['why'], 'tool_turbo')], $bp['rows']),
            'php' => $bp['php'], 'redis' => $bp['redis'], 'database' => $bp['database'],
            'dblabel' => $bp['dbfamily'] === 'postgres' ? 'postgresql.conf' : 'my.cnf',
        ];
        break;

    case 'sessions':
        $finding = findings::latest('sessions') ?? \tool_turbo\local\engine\session_lock_advisor::audit();
        $ctx += [
            'handler' => $finding['handler'],
            'checks' => array_map(static fn($c) => [
                'name' => get_string($c['name'], 'tool_turbo'),
                'value' => $c['value'],
                'ok' => $c['ok'],
                'advice' => $c['advice'] !== '' ? get_string($c['advice'], 'tool_turbo') : '',
            ], $finding['checks']),
        ];
        break;
}

\tool_turbo\local\profiler\system_info::remember_runtime();
\tool_turbo\event\report_viewed::fire(null, ['tab' => $tab]);
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reports', 'tool_turbo'));
echo $OUTPUT->tabtree($tabrow, $tab);
echo $OUTPUT->render_from_template('tool_turbo/report_' . $tab, $ctx);
echo $OUTPUT->footer();
