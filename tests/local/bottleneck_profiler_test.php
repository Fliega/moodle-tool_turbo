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
}
