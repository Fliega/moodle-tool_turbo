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
 * Exam Shield: schedule, arm and disarm windows, with the capacity check.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use tool_turbo\local\engine\exam_shield;

admin_externalpage_setup('tool_turbo_examshield');
$context = context_system::instance();
require_capability('tool/turbo:examshield', $context);
$url = new moodle_url('/admin/tool/turbo/examshield.php');

$action = optional_param('action', '', PARAM_ALPHA);
if ($action !== '') {
    require_sesskey();
    $id = required_param('id', PARAM_INT);
    try {
        // Cron or another person may have been quicker than the button on this page.
        $headroom = $action === 'arm' ? exam_shield::arm($id) : [];
        $changed = match ($action) {
            'disarm' => exam_shield::disarm($id, true),
            'delete' => exam_shield::delete($id),
            default => true,
        };
        $problem = $changed ? '' : get_string('errorwindowchanged', 'tool_turbo');
    } catch (moodle_exception $e) {
        $problem = $e->getMessage();
    }
    if ($problem !== '') {
        redirect($url, $problem, null, \core\output\notification::NOTIFY_ERROR);
    }
    if ($action === 'arm') {
        redirect(
            $url,
            get_string($headroom['ok'] ? 'shieldarmed' : 'shieldarmedwarn', 'tool_turbo'),
            null,
            $headroom['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    } else if ($action === 'disarm') {
        redirect($url, get_string('shielddisarmed', 'tool_turbo'), null, \core\output\notification::NOTIFY_SUCCESS);
    } else if ($action === 'delete') {
        redirect($url, get_string('deleted'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

$form = new \tool_turbo\form\exam_window($url);
if ($data = $form->get_data()) {
    $id = exam_shield::schedule(
        $data->name,
        (array)$data->courseids,
        (int)$data->timestart,
        (int)$data->timestart + (int)$data->duration * MINSECS
    );
    if ($data->timestart <= time()) {
        exam_shield::arm($id);
    }
    redirect($url, get_string('windowscheduled', 'tool_turbo'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$fmt = get_string('strftimedatetimeshort', 'core_langconfig');
$rows = exam_shield::listing();
$courseids = array_merge(...array_map(static fn($w) => explode(',', (string)$w->courseids), $rows));
$shortnames = [];
foreach (array_chunk(array_unique(array_filter($courseids)), 1000) as $chunk) {
    $shortnames += $DB->get_records_list('course', 'id', $chunk, '', 'id, shortname');
}
$windows = [];
foreach ($rows as $w) {
    $courses = [];
    foreach (array_filter(explode(',', (string)$w->courseids)) as $cid) {
        if (isset($shortnames[$cid])) {
            $courses[] = format_string($shortnames[$cid]->shortname, true, ['escape' => false]);
        }
    }
    $headroom = json_decode((string)$w->headroom, true) ?: [];
    $windows[] = [
        'id' => $w->id,
        'name' => $w->name,
        'courses' => implode(', ', $courses) ?: '-',
        'start' => userdate($w->timestart, $fmt),
        'end' => userdate($w->timeend, $fmt),
        'status' => get_string('shieldstatus_' . $w->status, 'tool_turbo'),
        'isactive' => $w->status === 'active',
        'isscheduled' => $w->status === 'scheduled',
        'checks' => array_map(static fn($c) => ['name' => get_string($c['name'], 'tool_turbo'), 'value' => $c['value'],
            'ok' => $c['ok']], $headroom['checks'] ?? []),
    ];
}
$headroom = exam_shield::headroom();

$PAGE->requires->js_call_amd('tool_turbo/dashboard', 'init', ['[data-region="tturbo-root"]']);
\tool_turbo\local\profiler\system_info::remember_runtime();
\tool_turbo\event\report_viewed::fire(null, ['tab' => 'examshield']);
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('examshield', 'tool_turbo'));
if (!get_config('tool_turbo', 'enabled')) {
    echo $OUTPUT->notification(get_string('shieldoff', 'tool_turbo'), \core\output\notification::NOTIFY_WARNING);
}
echo $OUTPUT->render_from_template('tool_turbo/examshield', [
    'windows' => $windows,
    'haswindows' => !empty($windows),
    'checks' => array_map(static fn($c) => ['name' => get_string($c['name'], 'tool_turbo'), 'value' => $c['value'],
        'ok' => $c['ok']], $headroom['checks']),
    'headroomok' => $headroom['ok'],
    'tasks' => array_map(static fn($t) => ['name' => $t], exam_shield::tasks_to_pause()),
    'sesskey' => sesskey(),
    'url' => $url->out(false),
    'settingsurl' => (new moodle_url('/admin/settings.php', ['section' => 'tool_turbo_maintenance']))->out(false),
    'form' => $form->render(),
]);
echo $OUTPUT->footer();
