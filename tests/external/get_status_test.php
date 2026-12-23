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

namespace tool_turbo\external;

use PHPUnit\Framework\Attributes\CoversClass;
use core_external\external_api;

#[CoversClass(get_status::class)]
/**
 * Tests for the status web service.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\external\get_status
 */
final class get_status_test extends \advanced_testcase {
    /**
     * The service returns the latest score and queued jobs, through the same path as AJAX.
     */
    public function test_get_status(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $DB->insert_record('tool_turbo_benchmarks', (object)['score' => 73, 'topology' => 'standalone_aio',
            'hostname' => 'web01', 'details' => '{}', 'timecreated' => time()]);
        \tool_turbo\task\warm_caches::queue(['strings']);
        $_POST['sesskey'] = sesskey();

        $response = external_api::call_external_function('tool_turbo_get_status', []);
        $this->assertFalse($response['error'], json_encode($response));
        $this->assertSame(73, $response['data']['score']);
        $this->assertSame(1, $response['data']['queued']);
        $this->assertFalse($response['data']['shieldactive']);
    }

    /**
     * Users without the capability are refused.
     */
    public function test_requires_capability(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user(['firstname' => 'Lena', 'lastname' => 'Müller']));
        $_POST['sesskey'] = sesskey();
        $response = external_api::call_external_function('tool_turbo_get_status', []);
        $this->assertTrue($response['error']);
        $this->assertSame('nopermissions', $response['exception']->errorcode);
    }
}
