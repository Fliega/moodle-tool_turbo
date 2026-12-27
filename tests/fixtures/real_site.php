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
 * Fills a test site with an exam course, photos and activity in the log, for the real test in docs/TEST_PLAN.md.
 *
 * Only for test sites: it runs with developer debugging alone. Example:
 * php admin/tool/turbo/tests/fixtures/real_site.php --learners=300 --photos=60 --logs=100000 --password=...
 * The same script with --remove takes everything away again.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/course/lib.php');

[$options, $unknown] = cli_get_params(
    ['learners' => 300, 'photos' => 60, 'logs' => 100000, 'password' => '', 'remove' => false, 'help' => false],
    ['h' => 'help']
);
if ($unknown || $options['help'] || !$options['remove'] && $options['password'] === '') {
    cli_writeln('Options: --password=TEXT [--learners=300] [--photos=60] [--logs=100000], or --remove');
    exit($options['help'] ? 0 : 1);
}
if (empty($CFG->debugdeveloper)) {
    cli_error('This script is only for test sites with developer debugging.');
}
\core\session\manager::set_user(get_admin());

if ($options['remove']) {
    foreach ($DB->get_records('course', ['shortname' => 'turboexam']) as $course) {
        delete_course($course, false);
    }
    foreach ($DB->get_records_select('user', $DB->sql_like('username', '?'), ['turboreal%']) as $user) {
        delete_user($user);
    }
    $DB->delete_records('logstore_standard_log', ['component' => 'tool_turbo', 'target' => 'turboreal']);
    cli_writeln('Removed.');
    exit(0);
}

$generator = new testing_data_generator();
$course = $generator->create_course(['shortname' => 'turboexam', 'fullname' => 'Maths & Physics: p<0.05', 'numsections' => 3]);
$password = hash_internal_user_password($options['password']);
$userids = [];
for ($i = 1; $i <= $options['learners']; $i++) {
    $user = $generator->create_user(['username' => "turboreal$i", 'firstname' => "Learner $i",
        'email' => "turboreal$i@example.com"]);
    $DB->set_field('user', 'password', $password, ['id' => $user->id]);
    $generator->enrol_user($user->id, $course->id, 'student');
    $userids[] = $user->id;
}
// The generator would clean this name.
$DB->set_field('user', 'firstname', '<b>Ann</b>', ['username' => 'turboreal1']);
$teacher = $generator->create_user(['username' => 'turborealteacher', 'password' => $options['password'],
    'email' => 'turborealteacher@example.com']);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');

$quiz = $generator->create_module('quiz', ['course' => $course->id, 'name' => 'Final exam', 'timeopen' => time() + HOURSECS,
    'timeclose' => time() + 3 * HOURSECS]);
$hidden = $generator->create_module('page', ['course' => $course->id, 'name' => 'Hidden solution', 'visible' => 0]);

/**
 * A photo with a red corner at the top left, as large as those of a phone.
 *
 * @param int $number
 * @return string
 */
function tool_turbo_real_photo(int $number): string {
    mt_srand($number);
    $image = imagecreatetruecolor(3000, 2000);
    for ($i = 0; $i < 3000; $i++) {
        $x = mt_rand(0, 2900);
        $y = mt_rand(0, 1900);
        imagefilledrectangle($image, $x, $y, $x + mt_rand(5, 90), $y + mt_rand(5, 90), mt_rand(0, 0xffffff));
    }
    imagefilledrectangle($image, 0, 0, 600, 400, 0xff0000);
    ob_start();
    imagejpeg($image, null, 95);
    return (string)ob_get_clean();
}

// The first eight photos were taken with the camera held in each possible direction, also mirrored.
$names = [];
$contents = [];
for ($i = 1; $i <= $options['photos']; $i++) {
    $photo = tool_turbo_real_photo($i);
    if ($i <= 8) {
        $exif = "Exif\0\0II*\0\x08\0\0\0\1\0\x12\1\3\0\1\0\0\0" . chr($i) . "\0\0\0\0\0\0\0";
        $photo = substr($photo, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($photo, 2);
    }
    $names[] = "photo$i.jpg";
    $contents[] = $photo;
}
// A picture that moves: two frames of the same size.
ob_start();
$frame = imagecreatetruecolor(2400, 800);
imagefilledrectangle($frame, 0, 0, 1200, 800, 0x0000ff);
imagepng($frame, null, 0);
$png = (string)ob_get_clean();
$control = pack('NN', 2, 0);
$names[] = 'moving.png';
$contents[] = substr($png, 0, 33) . pack('N', 8) . 'acTL' . $control . pack('N', crc32('acTL' . $control)) . substr($png, 33);

$html = '';
foreach ($names as $name) {
    $html .= '<p><img src="@@PLUGINFILE@@/' . $name . '" alt="' . $name . '" width="300"></p>';
}
$page = $generator->create_module('page', ['course' => $course->id, 'name' => 'Laboratory photos', 'content' => $html]);
foreach ($names as $i => $name) {
    get_file_storage()->create_file_from_string(['contextid' => \core\context\module::instance($page->cmid)->id,
        'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => $name,
        'userid' => $teacher->id], $contents[$i]);
}

// Activity of the last 28 days: many people from 8 to 18 o'clock, few at night.
$rows = [];
$midnight = usergetmidnight(time()) - 28 * DAYSECS;
for ($i = 0; $i < $options['logs']; $i++) {
    $hour = $i % 20 ? mt_rand(8, 17) : mt_rand(0, 23);
    $rows[] = ['eventname' => '\core\event\course_viewed', 'component' => 'tool_turbo', 'action' => 'viewed',
        'target' => 'turboreal', 'crud' => 'r', 'edulevel' => 2, 'contextid' => 1, 'contextlevel' => CONTEXT_SYSTEM,
        'contextinstanceid' => 0, 'userid' => $userids ? $userids[$i % count($userids)] : $teacher->id,
        'courseid' => $course->id, 'anonymous' => 0, 'other' => 'N', 'origin' => 'web',
        'timecreated' => $midnight + mt_rand(0, 27) * DAYSECS + $hour * HOURSECS + mt_rand(0, 3599)];
    if (count($rows) === 5000) {
        $DB->insert_records('logstore_standard_log', $rows);
        $rows = [];
    }
}
$DB->insert_records('logstore_standard_log', $rows);
cli_writeln("Course {$course->id} with {$options['learners']} learners, page {$page->cmid} with " . count($names)
    . " pictures, hidden page {$hidden->cmid}, quiz {$quiz->cmid}, {$options['logs']} log entries.");
