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
use tool_turbo\local\profiler\bottleneck_profiler;

#[CoversClass(bottleneck_profiler::class)]
/**
 * Tests for the page profiler.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\profiler\bottleneck_profiler
 */
final class bottleneck_profiler_test extends \advanced_testcase {
    /**
     * A sample holds the milliseconds since the start of the request.
     */
    public function test_record_duration(): void {
        global $DB;
        $this->resetAfterTest();
        $before = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 0.25;
        try {
            $page = new \moodle_page();
            $page->set_url('/course/view.php', ['id' => 5]);
            $page->set_pagetype('course-view-topics');
            bottleneck_profiler::record($page);
        } finally {
            $_SERVER['REQUEST_TIME_FLOAT'] = $before;
        }
        $sample = $DB->get_record('tool_turbo_telemetry', [], '*', MUST_EXIST);
        $this->assertSame('/course/view.php', $sample->urlpath);
        $this->assertSame('core_course', $sample->component);
        $this->assertGreaterThanOrEqual(250, (int)$sample->ttfbms);
        $this->assertLessThan(60000, (int)$sample->ttfbms);
    }

    /**
     * The 95th percentile of a few samples is never below their average.
     */
    public function test_percentile(): void {
        global $DB;
        $this->resetAfterTest();
        $add = static fn(string $page, int $ms) => $DB->insert_record('tool_turbo_telemetry', (object)[
            'pagetype' => $page, 'component' => 'core', 'urlpath' => '/x.php', 'ttfbms' => $ms, 'hostname' => 'web1',
            'timecreated' => time(),
        ]);
        $add('few', 100);
        $add('few', 900);
        foreach (range(1, 100) as $ms) {
            $add('many', $ms);
        }
        $pages = array_column(bottleneck_profiler::slow_pages(time() - HOURSECS), 'p95ms', 'pagetype');
        $this->assertSame(900, $pages['few']);
        $this->assertSame(95, $pages['many']);
    }

    /**
     * Addresses with a number in the path do not tell who was there.
     */
    public function test_address_names_nobody(): void {
        global $DB;
        $this->resetAfterTest();
        foreach (['/user/4711/profile', '/course/12', '/mod/page/view2.php'] as $address) {
            $page = new \moodle_page();
            $page->set_url($address, ['id' => 4711]);
            bottleneck_profiler::record($page);
        }
        bottleneck_profiler::record(new \moodle_page());
        $this->assertDebuggingNotCalled();
        $this->assertEqualsCanonicalizing(
            ['/user/0/profile', '/course/0', '/mod/page/view2.php', ''],
            $DB->get_fieldset('tool_turbo_telemetry', 'urlpath', [])
        );
        $types = $DB->get_fieldset('tool_turbo_telemetry', 'pagetype', []);
        $this->assertSame([], array_diff(['user-0-profile', 'course-0', 'mod-page-view2'], $types));
    }

    /**
     * The update cleans what earlier versions have stored, and leaves the other addresses alone.
     */
    public function test_stored_addresses_are_cleaned(): void {
        global $DB;
        $this->resetAfterTest();
        $row = ['component' => 'core_user', 'ttfbms' => 20, 'hostname' => 'web1', 'timecreated' => time()];
        $rows = [
            ['/user/4711/profile', 'user-4711-profile'],
            ['/user/4711/profile', 'user-4711-profile'],
            ['/user/12', 'user-12'],
            ['/mod/page/view2.php', 'mod-page-view2'],
        ];
        foreach ($rows as [$path, $type]) {
            $DB->insert_record('tool_turbo_telemetry', (object)($row + ['urlpath' => $path, 'pagetype' => $type]));
        }
        bottleneck_profiler::clean_stored_numbers();
        $this->assertEqualsCanonicalizing(
            ['/user/0/profile', '/user/0/profile', '/user/0', '/mod/page/view2.php'],
            $DB->get_fieldset('tool_turbo_telemetry', 'urlpath', [])
        );
        $this->assertEqualsCanonicalizing(
            ['user-0-profile', 'user-0-profile', 'user-0', 'mod-page-view2'],
            $DB->get_fieldset('tool_turbo_telemetry', 'pagetype', [])
        );
    }

    /**
     * "Profile my requests" ends with the right to use it.
     */
    public function test_profile_my_requests_needs_the_right(): void {
        $this->resetAfterTest();
        set_config('samplerate', 0, 'tool_turbo');
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/turbo:benchmark', CAP_ALLOW, $roleid, SYSCONTEXTID);
        role_assign($roleid, $user->id, SYSCONTEXTID);
        $this->setUser($user);
        $this->assertFalse(bottleneck_profiler::should_sample());
        set_user_preference('tool_turbo_profileme', 1);
        $this->assertTrue(bottleneck_profiler::should_sample());
        role_unassign($roleid, $user->id, SYSCONTEXTID);
        $this->assertFalse(bottleneck_profiler::should_sample());
    }
}
