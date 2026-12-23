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

namespace tool_turbo\event;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use tool_turbo\local\engine\exam_shield;
use tool_turbo\local\engine\media_optimizer;
use tool_turbo\local\remediation\snapshot_manager;

#[CoversClass(turbo_event_base::class)]
#[CoversClass(change_applied::class)]
#[CoversClass(change_reverted::class)]
#[CoversClass(exam_window_scheduled::class)]
#[CoversClass(exam_shield_armed::class)]
#[CoversClass(exam_shield_disarmed::class)]
#[CoversClass(exam_window_deleted::class)]
#[CoversClass(media_optimised::class)]
#[CoversClass(media_restored::class)]
#[CoversClass(caches_warmed::class)]
/**
 * Tests for Turbo events: every action is logged, in the right context, with the right actor.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\event\turbo_event_base
 * @covers     \tool_turbo\event\change_applied
 * @covers     \tool_turbo\event\change_reverted
 * @covers     \tool_turbo\event\exam_window_scheduled
 * @covers     \tool_turbo\event\exam_shield_armed
 * @covers     \tool_turbo\event\exam_shield_disarmed
 * @covers     \tool_turbo\event\exam_window_deleted
 * @covers     \tool_turbo\event\media_optimised
 * @covers     \tool_turbo\event\media_restored
 * @covers     \tool_turbo\event\caches_warmed
 */
final class events_test extends \advanced_testcase {
    /**
     * Valid other data for every event class.
     *
     * @return array
     */
    public static function event_fixtures(): array {
        return [
            'benchmark_completed' => [benchmark_completed::class, 5, ['score' => 78, 'topology' => 'cluster_lb']],
            'change_applied' => [change_applied::class, 3, ['actiontype' => 'config', 'target' => 'tool_turbo/lazyload',
                'source' => 'test']],
            'change_reverted' => [change_reverted::class, 3, ['actiontype' => 'config', 'target' => 'tool_turbo/lazyload']],
            'caches_warmed' => [caches_warmed::class, null, ['stages' => 'theme,js', 'ready' => true, 'seconds' => 4.2]],
            'exam_window_scheduled' => [exam_window_scheduled::class, 2, ['timestart' => 1765699200, 'timeend' => 1765710000,
                'courses' => 1]],
            'exam_window_deleted' => [exam_window_deleted::class, 2, []],
            'exam_shield_armed' => [exam_shield_armed::class, 2, ['pausedtasks' => 4, 'headroomok' => true]],
            'exam_shield_disarmed' => [exam_shield_disarmed::class, 2, ['reason' => 'ended']],
            'media_optimised' => [media_optimised::class, 9, ['fileid' => 120, 'bytessaved' => 3500000]],
            'media_restored' => [media_restored::class, 9, ['fileid' => 120]],
            'topology_changed' => [topology_changed::class, null, ['from' => 'auto', 'to' => 'cluster_lb']],
            'profiling_toggled' => [profiling_toggled::class, null, ['enabled' => true]],
            'database_maintained' => [database_maintained::class, null, ['analysed' => 40, 'optimised' => 1, 'skipped' => 2]],
            'data_pruned' => [data_pruned::class, null, ['logrows' => 20000, 'tempfiles' => 12]],
            'dashboard_viewed' => [dashboard_viewed::class, null, ['view' => 'topology']],
            'report_viewed' => [report_viewed::class, null, ['tab' => 'examshield']],
        ];
    }

    /**
     * Every event builds, has a name, a description and a link, and refuses missing data.
     *
     * @param string $class
     * @param int|null $objectid
     * @param array $other
     */
    #[DataProvider('event_fixtures')]
    public function test_event_contract(string $class, ?int $objectid, array $other): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $sink = $this->redirectEvents();
        $event = $class::fire($objectid, $other);
        $this->assertCount(1, $sink->get_events());
        $this->assertInstanceOf($class, $event);
        $this->assertSame(\context_system::instance()->id, (int)$event->contextid);
        $this->assertNotEmpty($class::get_name());
        $this->assertStringNotContainsString('[[', $class::get_name());
        $this->assertNotEmpty($event->get_description());
        $this->assertInstanceOf(\moodle_url::class, $event->get_url());
        $this->assertFalse($event->other['automatic']);
        $this->assertEquals(get_admin()->id, $event->userid);
        $this->assertEventContextNotUsed($event);

        if ($other) {
            $this->expectException(\coding_exception::class);
            $class::fire($objectid, []);
        }
    }

    /**
     * Changes and undo are logged; cron and CLI changes are logged as automatic with user 0.
     */
    public function test_snapshot_events_and_actor(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $sink = $this->redirectEvents();
        $id = snapshot_manager::apply('config', 'tool_turbo/lazyload', '1', 'test', 'b1');
        snapshot_manager::revert($id);
        $events = $sink->get_events();
        $this->assertCount(2, $events);
        $this->assertInstanceOf(change_applied::class, $events[0]);
        $this->assertSame($id, (int)$events[0]->objectid);
        $this->assertSame('tool_turbo/lazyload', $events[0]->other['target']);
        $this->assertInstanceOf(change_reverted::class, $events[1]);
        $sink->clear();

        $this->setUser(null);
        snapshot_manager::apply('config', 'tool_turbo/lazyload', '1', 'redis_guardian', 'b2');
        $event = $sink->get_events()[0];
        $this->assertEquals(0, $event->userid);
        $this->assertTrue($event->other['automatic']);
        $this->assertStringContainsString('Turbo (automatic)', $event->get_description());
    }

    /**
     * A failed change logs nothing.
     */
    public function test_failed_change_logs_nothing(): void {
        $this->resetAfterTest();
        $sink = $this->redirectEvents();
        try {
            snapshot_manager::apply('task_state', '\tool_turbo\task\does_not_exist', ['disabled' => true], 'test', 'b');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorapply', $e->errorcode);
        }
        $this->assertCount(0, $sink->get_events());
    }

    /**
     * The whole Exam Shield lifecycle is logged.
     */
    public function test_exam_shield_events(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Grundlagen der Statistik']);
        $sink = $this->redirectEvents();

        $id = exam_shield::schedule('Klausur Statistik', [$course->id], time() - 60, time() + 3600);
        exam_shield::arm($id);
        exam_shield::disarm($id, true);
        $spare = exam_shield::schedule('Nachklausur', [], time() + 86400, time() + 90000);
        $this->assertTrue(exam_shield::delete($spare));
        $this->assertFalse(exam_shield::delete($id));

        $classes = array_map(static fn($e) => get_class($e), $sink->get_events());
        $this->assertContains(exam_window_scheduled::class, $classes);
        $this->assertContains(exam_shield_armed::class, $classes);
        $this->assertContains(exam_shield_disarmed::class, $classes);
        $this->assertContains(exam_window_deleted::class, $classes);
        $this->assertContains(change_applied::class, $classes);
        $this->assertContains(change_reverted::class, $classes);

        $armed = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof exam_shield_armed))[0];
        $this->assertSame($id, (int)$armed->objectid);
        $this->assertGreaterThan(0, $armed->other['pausedtasks']);
        $disarmed = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof exam_shield_disarmed))[0];
        $this->assertSame('cancelled', $disarmed->other['reason']);
        $this->assertSame(1, count(array_filter($sink->get_events(), static fn($e) => $e instanceof exam_window_deleted)));
    }

    /**
     * Image changes are logged in the module context, so teachers see them in their course log.
     */
    public function test_media_events_in_course_context(): void {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available.');
        }
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Advanced Networking']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance($page->cmid);
        $image = imagecreatetruecolor(2600, 1300);
        mt_srand(3);
        for ($i = 0; $i < 2000; $i++) {
            imagefilledellipse(
                $image,
                mt_rand(0, 2600),
                mt_rand(0, 1300),
                40,
                40,
                imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255))
            );
        }
        ob_start();
        imagejpeg($image, null, 100);
        $file = get_file_storage()->create_file_from_string(['contextid' => $context->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'Netzwerkplan.jpg'], ob_get_clean());

        $sink = $this->redirectEvents();
        $this->assertSame('optimised', media_optimizer::optimise_file($file)['status']);
        $event = $sink->get_events()[0];
        $this->assertInstanceOf(media_optimised::class, $event);
        $this->assertSame($context->id, (int)$event->contextid);
        $this->assertEquals($course->id, $event->courseid);
        $this->assertSame((int)$file->get_id(), $event->other['fileid']);
        $this->assertGreaterThan(0, $event->other['bytessaved']);

        media_optimizer::revert((int)$event->objectid);
        $this->assertInstanceOf(media_restored::class, $sink->get_events()[1]);
    }

    /**
     * A warm-up is logged with its stages.
     */
    public function test_warm_event(): void {
        $this->resetAfterTest();
        $sink = $this->redirectEvents();
        \tool_turbo\local\engine\cache_warmer::warm(['strings']);
        $events = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof caches_warmed));
        $this->assertCount(1, $events);
        $this->assertSame('strings', $events[0]->other['stages']);
    }
}
