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

declare(strict_types=1);

namespace tool_turbo\local;

use PHPUnit\Framework\Attributes\CoversClass;
use tool_turbo\local\engine\bloat_cleaner;
use tool_turbo\local\engine\db_tuner;

/**
 * Row numbers of large tables.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(db_tuner::class)]
#[CoversClass(bloat_cleaner::class)]
final class db_tuner_test extends \advanced_testcase {
    /**
     * Writes rows into the task log.
     *
     * @param int $number
     * @return int[] Ids.
     */
    private function add_rows(int $number): array {
        global $DB;
        $ids = [];
        for ($i = 0; $i < $number; $i++) {
            $ids[] = $DB->insert_record('task_log', (object)['type' => 0, 'component' => 'core', 'classname' => 'x',
                'userid' => 0, 'timestart' => $i, 'timeend' => $i, 'dbreads' => 0, 'dbwrites' => 0, 'result' => 0,
                'output' => '']);
        }
        return $ids;
    }

    /**
     * Small tables are counted, larger ones are estimated from their ids.
     */
    public function test_approximate_rows(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->delete_records('task_log');
        $this->assertSame(0, db_tuner::approximate_rows('task_log'));
        $ids = $this->add_rows(6);
        $DB->delete_records('task_log', ['id' => $ids[2]]);
        $this->assertSame(5, db_tuner::approximate_rows('task_log'));
        $this->assertSame(5, db_tuner::approximate_rows('task_log', 5));
        $this->assertSame($ids[5] - $ids[0] + 1, db_tuner::approximate_rows('task_log', 4));
    }

    /**
     * The storage audit uses these numbers.
     */
    public function test_audit(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->delete_records('task_log');
        $this->add_rows(3);
        $result = bloat_cleaner::audit();
        $this->assertSame(3, $result['tasklogrows']);
        $this->assertSame($DB->count_records('logstore_standard_log'), $result['logrows']);
    }

    /**
     * Files in the temporary folder are not deleted earlier than the site itself does it, and old rows of the log only on request.
     */
    public function test_prune(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        set_config('maxloadpercore', 1000, 'tool_turbo');
        $dir = make_temp_directory('turboprune');
        $create = function (int $days) use ($dir): string {
            $path = $dir . '/' . $days . 'days';
            file_put_contents($path, 'x');
            touch($path, time() - $days * DAYSECS);
            return $path;
        };
        $files = array_map($create, [6, 9, 21]);
        $DB->insert_record('logstore_standard_log', (object)['eventname' => 'x', 'component' => 'core', 'action' => 'x',
            'target' => 'x', 'crud' => 'r', 'edulevel' => 0, 'contextid' => 1, 'contextlevel' => CONTEXT_SYSTEM,
            'contextinstanceid' => 0, 'userid' => 0, 'timecreated' => time() - 100 * DAYSECS]);

        $CFG->tempdatafoldercleanup = 14 * 24;
        $result = bloat_cleaner::prune();
        $this->assertSame([true, true, false], array_map('file_exists', $files));
        $this->assertSame(0, $result['logrows']);

        $CFG->tempdatafoldercleanup = 1;
        set_config('loglifetime', 0, 'logstore_standard');
        set_config('logretention', 90, 'tool_turbo');
        $result = bloat_cleaner::prune();
        $this->assertSame([true, false, false], array_map('file_exists', $files));
        $this->assertSame(1, $result['logrows']);
        $this->assertSame(0, $DB->count_records('logstore_standard_log', ['eventname' => 'x']));
    }
}
