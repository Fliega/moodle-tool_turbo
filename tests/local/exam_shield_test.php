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

        $this->assertSame(['armed' => 1, 'disarmed' => 0], exam_shield::tick());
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
        $this->assertDebuggingCalled();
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
}
