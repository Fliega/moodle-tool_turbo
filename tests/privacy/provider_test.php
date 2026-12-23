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

namespace tool_turbo\privacy;

use PHPUnit\Framework\Attributes\CoversClass;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

#[CoversClass(provider::class)]
/**
 * Tests for the privacy provider.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\privacy\provider
 */
final class provider_test extends provider_testcase {
    /**
     * Admin records are found, exported and anonymised.
     */
    public function test_export_and_delete(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['firstname' => 'James', 'lastname' => 'Carter']);
        $this->setUser($user);
        \tool_turbo\local\remediation\snapshot_manager::apply('config', 'tool_turbo/lazyload', '1', 'test', 'b1');
        \tool_turbo\local\engine\exam_shield::schedule('Abschlussprüfung', [], time() + 3600, time() + 7200);
        set_user_preference('tool_turbo_profileme', 1);
        $this->setUser(null);

        $contextlist = provider::get_contexts_for_userid($user->id);
        $this->assertSame([\context_system::instance()->id], array_map('intval', $contextlist->get_contextids()));

        $approved = new approved_contextlist($user, 'tool_turbo', $contextlist->get_contextids());
        provider::export_user_data($approved);
        $this->assertTrue(writer::with_context(\context_system::instance())->has_any_data());

        provider::delete_data_for_user($approved);
        $this->assertSame(0, $DB->count_records('tool_turbo_snapshots', ['userid' => $user->id]));
        $this->assertSame(0, $DB->count_records('tool_turbo_exam_windows', ['userid' => $user->id]));
        $this->assertSame(1, $DB->count_records('tool_turbo_snapshots'));
    }

    /**
     * The files in the vault are declared.
     */
    public function test_metadata_names_files(): void {
        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('tool_turbo'));
        $names = array_map(static fn($item) => $item->get_name(), $collection->get_collection());
        $this->assertContains('core_files', $names);
        $this->assertTrue(get_string_manager()->string_exists('privacy:metadata:core_files', 'tool_turbo'));
    }
}
