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

use tool_turbo\local\engine\frontend_accelerator;
use tool_turbo\local\engine\media_optimizer;
use tool_turbo\local\engine\redis_guardian;
use tool_turbo\local\engine\task_governor;
use tool_turbo\local\profiler\bottleneck_profiler;
use tool_turbo\local\profiler\topology_detector;

#[\PHPUnit\Framework\Attributes\CoversClass(task_governor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\tool_turbo\output\dashboard::class)]
/**
 * Settings that make no sense, for example from config.php, the command line or a copy of another site.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\engine\task_governor
 * @covers     \tool_turbo\local\engine\media_optimizer
 * @covers     \tool_turbo\local\engine\redis_guardian
 * @covers     \tool_turbo\local\engine\frontend_accelerator
 * @covers     \tool_turbo\output\dashboard
 */
final class wrong_settings_test extends \advanced_testcase {
    /**
     * Every setting holds nonsense: nothing stops with an error, and nothing dangerous is switched on.
     */
    public function test_nonsense_in_every_setting(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $names = ['topology', 'maxloadpercore', 'windowmode', 'windowstart', 'windowend', 'eagerimages', 'preconnect', 'samplerate',
            'telemetrydays', 'mediamaxwidth', 'mediaquality', 'mediaminkb', 'mediaminsaving', 'mediaareas', 'redisthreshold',
            'redisdemotable', 'dbmaxtablemb', 'examtasks'];
        foreach ($names as $name) {
            set_config($name, '"><b>p<0.05/../', 'tool_turbo');
        }
        \cache::make('tool_turbo', 'status')->purge();
        $this->assertContains(topology_detector::active_profile(), topology_detector::PROFILES);
        $this->assertSame([], frontend_accelerator::origins());
        $this->assertSame('', frontend_accelerator::resource_hints());
        $this->assertSame([], redis_guardian::demotable());
        $this->assertSame([], engine\exam_shield::tasks_to_pause());
        $this->assertSame(0, media_optimizer::count_candidates());
        $this->assertFalse(bottleneck_profiler::should_sample());
        $this->assertStringStartsWith('<p><img src="a.png"', frontend_accelerator::rewrite('<p><img src="a.png"></p>'));

        $PAGE->set_url('/admin/tool/turbo/index.php');
        $output = $PAGE->get_renderer('core');
        $data = (new \tool_turbo\output\dashboard())->export_for_template($output);
        $page = $output->render_from_template('tool_turbo/dashboard', $data);
        $page .= $output->render_from_template(
            'tool_turbo/topology_selector',
            (new \tool_turbo\output\topology_selector())->export_for_template($output)
        );
        $this->assertStringNotContainsString('<b>p<0.05', $page);
    }

    /**
     * A load limit that is no number counts as not set. Background work would wait for ever with a limit of 0.
     */
    public function test_load_limit_that_is_no_number(): void {
        $this->resetAfterTest();
        foreach (['high' => 0.8, '' => 0.8, '0' => 0.8, '1.5' => 1.5] as $typed => $limit) {
            set_config('maxloadpercore', $typed, 'tool_turbo');
            $this->assertSame($limit, task_governor::load_limit());
        }
    }

    /**
     * The state of Redis in the Command Center follows the limit of the setting, like the report.
     */
    public function test_redis_limit_on_the_command_center(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/admin/tool/turbo/index.php');
        findings::store('redis', ['status' => [['label' => 'exams', 'reachable' => true, 'usedpercent' => 87]]]);
        foreach ([85 => 'bad', 90 => 'warn'] as $limit => $state) {
            set_config('redisthreshold', $limit, 'tool_turbo');
            $data = (new \tool_turbo\output\dashboard())->export_for_template($PAGE->get_renderer('core'));
            $this->assertSame($state, array_column($data['engines'], null, 'key')['redis']['state']);
        }
    }

    /**
     * What one person may do or has switched on is not stored for the next one.
     */
    public function test_command_center_of_two_people(): void {
        global $PAGE;
        $this->resetAfterTest();
        $PAGE->set_url('/admin/tool/turbo/index.php');
        $output = $PAGE->get_renderer('core');
        $this->setAdminUser();
        set_user_preference('tool_turbo_profileme', 1);
        $admin = (new \tool_turbo\output\dashboard())->export_for_template($output);

        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/turbo:view', CAP_ALLOW, $roleid, SYSCONTEXTID);
        $user = $this->getDataGenerator()->create_user();
        role_assign($roleid, $user->id, SYSCONTEXTID);
        $this->setUser($user);
        $viewer = (new \tool_turbo\output\dashboard())->export_for_template($output);
        $this->assertSame([true, true, true], [$admin['canoptimize'], $admin['canbenchmark'], $admin['profileme']]);
        $this->assertSame([false, false, false], [$viewer['canoptimize'], $viewer['canbenchmark'], $viewer['profileme']]);
        $this->assertSame([''], array_values(array_unique(array_column($viewer['engines'], 'action'))));
    }
}
