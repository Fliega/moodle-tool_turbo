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
 * Arms, disarms and lists Exam Shield windows from the command line.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_turbo\local\engine\exam_shield;

[$options, $unrecognised] = cli_get_params(
    ['enable' => false, 'disable' => false, 'status' => false, 'courseid' => '', 'duration' => 120, 'start' => '',
        'name' => 'CLI', 'id' => 0, 'help' => false],
    ['e' => 'enable', 'd' => 'disable', 's' => 'status', 'c' => 'courseid', 'h' => 'help']
);
if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognised)));
}
if ($options['help'] || (!$options['enable'] && !$options['disable'] && !$options['status'])) {
    echo "Exam Shield: pause heavy background tasks and pre-warm exam courses.

Options:
  -e, --enable           Schedule a window (arms now unless --start is in the future)
  -c, --courseid=LIST    Comma separated course ids to pre-warm
      --duration=MIN     Window length in minutes (default 120)
      --start=DATETIME   Start time, e.g. \"2026-12-14 08:30\" (default now)
      --name=TEXT        Window name
  -d, --disable          Disarm the active window(s), or --id=N
  -s, --status           List windows and their headroom check
  -h, --help             Print this help

Example:
  php admin/tool/turbo/cli/exam_shield.php --enable --courseid=123,124 --duration=180 --name=\"Statistik Prüfung\"
";
    exit(0);
}

if ($options['status']) {
    foreach (exam_shield::listing(20) as $w) {
        mtrace(sprintf(
            '#%-4d %-10s %s - %s  %s  courses: %s',
            $w->id,
            $w->status,
            userdate($w->timestart, '%Y-%m-%d %H:%M'),
            userdate($w->timeend, '%H:%M'),
            $w->name,
            $w->courseids ?: '-'
        ));
    }
    exit(0);
}
if ($options['disable']) {
    $conditions = $options['id'] ? ['id' => (int)$options['id']] : ['status' => 'active'];
    $windows = $DB->get_records('tool_turbo_exam_windows', $conditions);
    if ($options['id'] && !$windows) {
        cli_error('There is no window #' . (int)$options['id']);
    }
    foreach ($windows as $w) {
        if (!exam_shield::disarm((int)$w->id, true)) {
            cli_error("Window #{$w->id} {$w->name} is over already");
        }
        mtrace("Disarmed #{$w->id} {$w->name}");
    }
    exit(0);
}

$start = $options['start'] !== '' ? strtotime((string)$options['start']) : time();
if ($start === false) {
    cli_error('Invalid --start');
}
$end = $start + max(5, (int)$options['duration']) * MINSECS;
$courseids = array_filter(array_map('intval', explode(',', (string)$options['courseid'])));
foreach ($courseids as $courseid) {
    if (!$DB->record_exists('course', ['id' => $courseid])) {
        cli_error("Course {$courseid} does not exist");
    }
}
$id = exam_shield::schedule((string)$options['name'], $courseids, $start, $end);
mtrace("Scheduled window #{$id} until " . userdate($end, '%Y-%m-%d %H:%M'));
if ($start <= time()) {
    $headroom = exam_shield::arm($id);
    foreach ($headroom['checks'] as $check) {
        mtrace(sprintf(
            '  %-4s %-28s %s',
            $check['ok'] ? 'ok' : 'WARN',
            get_string($check['name'], 'tool_turbo'),
            $check['value']
        ));
    }
    mtrace($headroom['ok'] ? 'Armed. Capacity looks fine.' : 'Armed, but check the warnings above before the exam starts.');
}
