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
use tool_turbo\local\engine\frontend_accelerator;
use tool_turbo\local\profiler\runtime_advisor;

#[CoversClass(frontend_accelerator::class)]
#[CoversClass(runtime_advisor::class)]
/**
 * Tests for the front-end rewrite and the runtime blueprint.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\engine\frontend_accelerator
 * @covers     \tool_turbo\local\profiler\runtime_advisor
 */
final class frontend_runtime_test extends \advanced_testcase {
    /**
     * The first images stay eager, later ones get lazy loading; existing attributes are respected.
     */
    public function test_rewrite(): void {
        $this->resetAfterTest();
        set_config('eagerimages', 1, 'tool_turbo');
        (new \ReflectionProperty(frontend_accelerator::class, 'seen'))->setValue(null, 0);
        $html = '<img src="logo.png"><img src="a.png" alt="A"><img src="b.png" loading="eager">'
            . '<IMG src="c.png" /><iframe src="https://player.example.org/1"></iframe>';
        $out = frontend_accelerator::rewrite($html);
        $this->assertStringContainsString('<img src="logo.png">', $out);
        $this->assertStringContainsString('<img src="a.png" alt="A" loading="lazy" decoding="async">', $out);
        $this->assertStringContainsString('<img src="b.png" loading="eager">', $out);
        $this->assertStringContainsString('<IMG src="c.png" loading="lazy" decoding="async" />', $out);
        $this->assertStringContainsString('<iframe src="https://player.example.org/1" loading="lazy">', $out);
    }

    /**
     * A very long attribute never empties the page.
     */
    public function test_rewrite_long_attribute(): void {
        $this->resetAfterTest();
        set_config('eagerimages', 0, 'tool_turbo');
        $alt = str_repeat('a', 1500000);
        $out = frontend_accelerator::rewrite('<p>Forum</p><img src="x.png" alt="' . $alt . '"><p>Ende</p>');
        // Compared as booleans, so a failure does not print the whole page.
        $this->assertTrue(str_starts_with($out, '<p>Forum</p><img src="x.png" alt="' . $alt . '"'));
        $this->assertTrue(str_ends_with($out, '><p>Ende</p>'));
    }

    /**
     * Quoted values may contain any character, and text that only looks like an image stays as it is.
     */
    public function test_rewrite_keeps_markup(): void {
        $this->resetAfterTest();
        set_config('eagerimages', 0, 'tool_turbo');
        $this->assertSame(
            '<img alt="a > b" src="x" loading="lazy" decoding="async">',
            frontend_accelerator::rewrite('<img alt="a > b" src="x">')
        );
        $this->assertSame('<img src=/a/ loading="lazy" decoding="async">', frontend_accelerator::rewrite('<img src=/a/>'));
        $blocks = [
            '<script>if (a < b) { c = "<img src=y>"; }</script>',
            '<style>/* <img src=y> */</style>',
            '<textarea><img src="y"></textarea>',
            '<template><iframe src="y"></iframe></template>',
            '<!-- <img src="y"> -->',
        ];
        foreach ($blocks as $block) {
            $this->assertSame(
                $block . '<img src="z" loading="lazy" decoding="async">',
                frontend_accelerator::rewrite($block . '<img src="z">')
            );
        }
    }

    /**
     * Quiz attempts, admin and login pages are never rewritten; only https origins become hints.
     */
    public function test_scope_and_origins(): void {
        $this->resetAfterTest();
        $this->assertFalse(frontend_accelerator::page_allowed('incourse', 'mod-quiz-attempt'));
        $this->assertFalse(frontend_accelerator::page_allowed('admin', 'admin-setting-tool_turbo'));
        $this->assertFalse(frontend_accelerator::page_allowed('login', 'login-index'));
        $this->assertFalse(frontend_accelerator::page_allowed('embedded', 'mod-page-view'));
        $this->assertTrue(frontend_accelerator::page_allowed('incourse', 'mod-page-view'));
        $this->assertTrue(frontend_accelerator::page_allowed('course', 'course-view-topics'));

        // Never under CLI, whatever the page.
        set_config('lazyload', 1, 'tool_turbo');
        $page = new \moodle_page();
        $page->set_pagelayout('incourse');
        $page->set_pagetype('mod-page-view');
        $this->assertFalse(frontend_accelerator::applies_to($page));

        set_config(
            'preconnect',
            "https://player.vimeo.com/video\nhttp://insecure.example.org\njavascript:alert(1)",
            'tool_turbo'
        );
        $this->assertSame(['https://player.vimeo.com'], frontend_accelerator::origins());
    }

    /**
     * The blueprint covers the key PHP settings and comparisons work on sizes.
     */
    public function test_blueprint(): void {
        $this->resetAfterTest();
        $facts = ['rammb' => 8192, 'cores' => 4, 'profile' => 'standalone_aio', 'dbfamily' => 'postgres',
            'ini' => runtime_advisor::current_ini()];
        $blueprint = runtime_advisor::blueprint($facts);
        $names = array_column($blueprint['rows'], 'name');
        $this->assertContains('opcache.memory_consumption', $names);
        $this->assertContains('max_input_vars', $names);
        $this->assertStringContainsString('opcache.', $blueprint['php']);
        $this->assertTrue(runtime_advisor::satisfies('memory_limit', '512M', '256M'));
        $this->assertFalse(runtime_advisor::satisfies('memory_limit', '128M', '256M'));
        $this->assertFalse(runtime_advisor::satisfies('max_input_vars', '1000', '5000'));
    }
}
