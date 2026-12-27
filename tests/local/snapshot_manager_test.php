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
use tool_turbo\local\remediation\snapshot_manager;

#[CoversClass(snapshot_manager::class)]
/**
 * Tests for recorded, reversible changes.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\remediation\snapshot_manager
 */
final class snapshot_manager_test extends \advanced_testcase {
    /**
     * A config change is recorded and undone, including a setting that did not exist before.
     */
    public function test_config_apply_and_revert(): void {
        $this->resetAfterTest();
        set_config('lazyload', '0', 'tool_turbo');
        $batch = snapshot_manager::new_batch();
        $id = snapshot_manager::apply('config', 'tool_turbo/lazyload', '1', 'test', $batch);
        $this->assertSame('1', get_config('tool_turbo', 'lazyload'));

        $newid = snapshot_manager::apply('config', 'tool_turbo/neverset', 'x', 'test', $batch);
        $this->assertSame('x', get_config('tool_turbo', 'neverset'));

        $this->assertSame(2, snapshot_manager::revert_batch($batch));
        $this->assertSame('0', get_config('tool_turbo', 'lazyload'));
        $this->assertFalse(get_config('tool_turbo', 'neverset'));
        global $DB;
        $this->assertEquals(1, $DB->get_field('tool_turbo_snapshots', 'reverted', ['id' => $id]));
        $this->assertEquals(1, $DB->get_field('tool_turbo_snapshots', 'reverted', ['id' => $newid]));
    }

    /**
     * Undoing an older change while a newer change of the same target is active is refused.
     */
    public function test_revert_order(): void {
        $this->resetAfterTest();
        set_config('samplerate', '1', 'tool_turbo');
        $first = snapshot_manager::apply('config', 'tool_turbo/samplerate', '5', 'test', snapshot_manager::new_batch());
        $second = snapshot_manager::apply('config', 'tool_turbo/samplerate', '10', 'test', snapshot_manager::new_batch());
        try {
            snapshot_manager::revert($first);
            $this->fail('Expected errorrevertorder');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorrevertorder', $e->errorcode);
        }
        snapshot_manager::revert($second);
        snapshot_manager::revert($first);
        $this->assertSame('1', get_config('tool_turbo', 'samplerate'));
    }

    /**
     * One change that cannot be undone, or whose target has gone, does not keep the others of the batch.
     */
    public function test_batch_goes_on(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('lazyload', '0', 'tool_turbo');
        set_config('samplerate', '1', 'tool_turbo');
        $batch = snapshot_manager::new_batch();
        $first = snapshot_manager::apply('config', 'tool_turbo/lazyload', '1', 'test', $batch);
        $gone = snapshot_manager::apply('config', 'tool_turbo/neverset', 'x', 'test', $batch);
        $DB->update_record('tool_turbo_snapshots', (object)['id' => $gone, 'actiontype' => 'muc_mapping',
            'target' => 'local_removedplugin/data', 'previousstate' => '[]']);
        $blocked = snapshot_manager::apply('config', 'tool_turbo/samplerate', '5', 'test', $batch);
        snapshot_manager::apply('config', 'tool_turbo/samplerate', '10', 'test', snapshot_manager::new_batch());

        $this->assertSame(2, snapshot_manager::revert_batch($batch));
        $this->assertDebuggingCalled();
        $this->assertSame('0', get_config('tool_turbo', 'lazyload'));
        $this->assertSame('10', get_config('tool_turbo', 'samplerate'));
        $this->assertEquals(1, $DB->get_field('tool_turbo_snapshots', 'reverted', ['id' => $first]));
        $this->assertEquals(1, $DB->get_field('tool_turbo_snapshots', 'reverted', ['id' => $gone]));
        $this->assertEquals(0, $DB->get_field('tool_turbo_snapshots', 'reverted', ['id' => $blocked]));
    }

    /**
     * Pausing a scheduled task is recorded and undone.
     */
    public function test_task_state(): void {
        $this->resetAfterTest();
        $class = '\core\task\automated_backup_task';
        $id = snapshot_manager::apply('task_state', $class, ['disabled' => true], 'test', snapshot_manager::new_batch());
        $this->assertTrue(\core\task\manager::get_scheduled_task($class)->get_disabled());
        snapshot_manager::revert($id);
        $this->assertFalse(\core\task\manager::get_scheduled_task($class)->get_disabled());
    }

    /**
     * A failing write records nothing.
     */
    public function test_failed_apply_leaves_no_snapshot(): void {
        global $DB;
        $this->resetAfterTest();
        try {
            snapshot_manager::apply('task_state', '\tool_turbo\task\does_not_exist', ['disabled' => true], 'test', 'b');
            $this->fail('Expected errorapply');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorapply', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('tool_turbo_snapshots'));
    }
}
