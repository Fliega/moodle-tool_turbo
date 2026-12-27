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

namespace tool_turbo\local;

use PHPUnit\Framework\Attributes\CoversClass;
use tool_turbo\local\engine\exam_shield;

#[CoversClass(exam_shield::class)]
/**
 * Tests for Exam Shield.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\engine\exam_shield
 */
final class exam_shield_test extends \advanced_testcase {
    /**
     * A due window arms on tick, pauses heavy tasks, queues the pre-warm, and restores everything at the end.
     */
    public function test_window_lifecycle(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Advanced Networking']);
        $backup = '\core\task\automated_backup_task';
        $this->assertContains($backup, exam_shield::tasks_to_pause());

        $id = exam_shield::schedule('Klausur Netzwerke', [$course->id, 999999], time() - 60, time() + 3600);
        $this->assertSame((string)$course->id, $DB->get_field('tool_turbo_exam_windows', 'courseids', ['id' => $id]));
        $this->assertFalse(exam_shield::is_active());

        // With Turbo switched off no window starts, but an active one ends.
        set_config('enabled', 0, 'tool_turbo');
        $this->assertSame(['armed' => 0, 'disarmed' => 0], exam_shield::tick());
        set_config('enabled', 1, 'tool_turbo');

        $this->assertSame(['armed' => 1, 'disarmed' => 0], exam_shield::tick());
        set_config('enabled', 0, 'tool_turbo');
        $this->assertTrue(exam_shield::is_active());
        $this->assertTrue(\core\task\manager::get_scheduled_task($backup)->get_disabled());
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks('\tool_turbo\task\exam_prewarm'));
        $this->assertTrue(\tool_turbo\local\engine\task_governor::should_pause());
        $this->assertSame(['armed' => 0, 'disarmed' => 0], exam_shield::tick());

        $DB->set_field('tool_turbo_exam_windows', 'timeend', time() - 1, ['id' => $id]);
        $this->assertSame(['armed' => 0, 'disarmed' => 1], exam_shield::tick());
        $this->assertFalse(exam_shield::is_active());
        $this->assertFalse(\core\task\manager::get_scheduled_task($backup)->get_disabled());
        $this->assertSame('finished', $DB->get_field('tool_turbo_exam_windows', 'status', ['id' => $id]));
    }

    /**
     * Whether the backup task is paused.
     *
     * @return bool
     */
    private function backup_paused(): bool {
        return \core\task\manager::get_scheduled_task('\core\task\automated_backup_task')->get_disabled();
    }

    /**
     * Lets a window end and runs the clock.
     *
     * @param int $id
     */
    private function end_window(int $id): void {
        global $DB;
        $DB->set_field('tool_turbo_exam_windows', 'timeend', time() - 1, ['id' => $id]);
        $this->assertSame(['armed' => 0, 'disarmed' => 1], exam_shield::tick());
    }

    /**
     * Tasks stay paused until the last of two overlapping windows ends.
     */
    public function test_overlapping_windows(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $first = exam_shield::schedule('Klausur A', [], time() - 60, time() + 3600);
        exam_shield::arm($first);
        $second = exam_shield::schedule('Klausur B', [], time() - 60, time() + 7200);
        exam_shield::arm($second);

        $this->end_window($first);
        $this->assertTrue(exam_shield::is_active());
        $this->assertTrue($this->backup_paused());

        $this->end_window($second);
        $this->assertFalse($this->backup_paused());
    }

    /**
     * A task that was enabled by hand and paused again by a second window comes back at the end.
     */
    public function test_overlapping_windows_with_manual_change(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $first = exam_shield::schedule('Klausur A', [], time() - 60, time() + 3600);
        exam_shield::arm($first);
        $task = \core\task\manager::get_scheduled_task('\core\task\automated_backup_task');
        $task->set_disabled(false);
        \core\task\manager::configure_scheduled_task($task);
        $second = exam_shield::schedule('Klausur B', [], time() - 60, time() + 7200);
        exam_shield::arm($second);
        $this->assertTrue($this->backup_paused());

        $this->end_window($first);
        $this->assertTrue($this->backup_paused());

        $this->end_window($second);
        $this->assertFalse($this->backup_paused());
        $this->assertSame(0, $DB->count_records('tool_turbo_snapshots', ['reverted' => 0]));
    }

    /**
     * A paused task that no longer exists does not keep the others paused.
     */
    public function test_missing_task_does_not_block(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $id = exam_shield::schedule('Klausur A', [], time() - 60, time() + 3600);
        exam_shield::arm($id);
        $snapshot = $DB->get_record('tool_turbo_snapshots', ['target' => '\core\task\automated_backup_task'], '*', MUST_EXIST);
        unset($snapshot->id);
        $snapshot->target = '\tool_turbo\task\does_not_exist';
        $DB->insert_record('tool_turbo_snapshots', $snapshot);

        $this->end_window($id);
        $this->assertFalse($this->backup_paused());
        $this->assertSame('finished', $DB->get_field('tool_turbo_exam_windows', 'status', ['id' => $id]));
    }

    /**
     * Invalid windows are refused and missed windows never arm late.
     */
    public function test_invalid_and_missed(): void {
        global $DB;
        $this->resetAfterTest();
        try {
            exam_shield::schedule('Falsch', [], time() + 100, time() + 50);
            $this->fail('Expected errorwindow');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorwindow', $e->errorcode);
        }
        $id = exam_shield::schedule('Verpasst', [], time() - 7200, time() - 3600);
        exam_shield::tick();
        $this->assertSame('finished', $DB->get_field('tool_turbo_exam_windows', 'status', ['id' => $id]));
        $this->assertFalse(exam_shield::is_active());
    }

    /**
     * The overview starts with the active window, even with a whole exam session scheduled after it.
     */
    public function test_listing(): void {
        $this->resetAfterTest();
        $active = exam_shield::schedule('Klausur 0', [], time() - 60, time() + 3600);
        exam_shield::arm($active);
        for ($i = 1; $i <= 40; $i++) {
            exam_shield::schedule('Klausur ' . $i, [], time() + $i * DAYSECS, time() + $i * DAYSECS + HOURSECS);
            exam_shield::schedule('Vorbei ' . $i, [], time() - $i * DAYSECS, time() - $i * DAYSECS + HOURSECS);
        }
        exam_shield::tick();

        $names = array_column(exam_shield::listing(5), 'name');
        $this->assertCount(46, $names);
        $this->assertSame(['Klausur 0', 'Klausur 1', 'Klausur 2'], array_slice($names, 0, 3));
        $this->assertSame(['Vorbei 1', 'Vorbei 2'], array_slice($names, 41, 2));
    }

    /**
     * A selection of courses that does not fit into the record is refused with a clear message.
     */
    public function test_too_many_courses(): void {
        global $DB;
        $this->resetAfterTest();
        $template = $DB->get_record('course', ['id' => SITEID], 'fullname, summary', MUST_EXIST);
        $DB->insert_records('course', array_map(static fn($i) => (object)((array)$template
            + ['category' => 1, 'shortname' => 'NET' . $i]), range(1, 700)));
        $ids = array_keys($DB->get_records_select('course', 'id <> ?', [SITEID], '', 'id'));

        $id = exam_shield::schedule('Klausur', array_slice($ids, 0, 50), time() + 60, time() + 3600);
        $this->assertCount(50, explode(',', $DB->get_field('tool_turbo_exam_windows', 'courseids', ['id' => $id])));
        $this->expectExceptionMessage(get_string('errorwindowcourses', 'tool_turbo'));
        exam_shield::schedule('Klausur', $ids, time() + 60, time() + 3600);
    }

    /**
     * A role that may only plan exams finds the page, although it has no access to the Command Center.
     */
    public function test_page_with_the_exam_capability_alone(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/turbo:examshield', CAP_ALLOW, $roleid, SYSCONTEXTID);
        role_assign($roleid, $user->id, SYSCONTEXTID);
        $this->setUser($user);
        $this->assertTrue(admin_get_root(true, false)->locate('tool_turbo_examshield')->check_access());
        $this->assertFalse(admin_get_root()->locate('tool_turbo_dashboard')->check_access());

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertNull(admin_get_root(true, false)->locate('tool_turbo_examshield'));
    }

    /**
     * Names keep signs that look like HTML.
     */
    public function test_name_is_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $id = exam_shield::schedule(' Maths & "Stats": p<0.05 ', [], time() + HOURSECS, time() + 2 * HOURSECS);
        $this->assertSame('Maths & "Stats": p<0.05', $DB->get_field('tool_turbo_exam_windows', 'name', ['id' => $id]));
    }
}
