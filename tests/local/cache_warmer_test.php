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
use tool_turbo\local\engine\cache_warmer;

#[CoversClass(cache_warmer::class)]
/**
 * Tests for the cache warmer.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\engine\cache_warmer
 * @covers     \tool_turbo\task\cold_cache_watch
 */
final class cache_warmer_test extends \advanced_testcase {
    /**
     * The list of blocked hosts and ports does not keep a node from fetching its own bundles.
     */
    public function test_own_address_is_not_blocked(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->jsrev = 1;
        set_config('curlsecurityblockedhosts', '127.0.0.1');
        set_config('curlsecurityallowedport', '443');
        try {
            // Nothing listens on this port, so the request fails after it was allowed.
            cache_warmer::warm_js('http://127.0.0.1:1');
            $this->fail('Expected warmjsfailed');
        } catch (\moodle_exception $e) {
            $this->assertSame('warmjsfailed', $e->errorcode);
        }
        // Moodle reports each blocked address as a debugging message.
        $this->assertDebuggingNotCalled();
    }

    /**
     * A second warm-up keeps the stylesheet and its address, so browsers do not load it again.
     */
    public function test_stylesheet_is_built_once(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->themedesignermode = false;
        cache_warmer::warm_themes();
        $revision = theme_get_sub_revision_for_theme('boost');
        cache_warmer::warm_themes();
        $this->assertSame($revision, theme_get_sub_revision_for_theme('boost'));
        // After a purge it is missing, and is built.
        remove_dir($CFG->localcachedir . '/theme', true);
        cache_warmer::warm_themes();
        $this->assertNotSame($revision, theme_get_sub_revision_for_theme('boost'));
    }

    /**
     * A warm-up that failed is not repeated every two minutes, but after an hour or for a new revision.
     */
    public function test_failed_warm_up_waits(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->themerev = 5;
        $CFG->jsrev = 5;
        $queued = function (): int {
            global $DB;
            $DB->delete_records('task_adhoc');
            (new \tool_turbo\task\cold_cache_watch())->execute();
            return $DB->count_records('task_adhoc');
        };
        $this->expectOutputRegex('/an hour later/');
        $this->assertSame(1, $queued());
        $this->assertFalse(cache_warmer::warm(['js'], 'http://127.0.0.1:1')['ready']);
        $this->assertSame(0, $queued());
        $DB->set_field('tool_turbo_findings', 'timecreated', time() - 2 * HOURSECS, []);
        $this->assertSame(1, $queued());
        cache_warmer::warm(['js'], 'http://127.0.0.1:1');
        $CFG->themerev = 6;
        $this->assertSame(1, $queued());
    }
}
