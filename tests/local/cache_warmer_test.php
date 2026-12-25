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
}
