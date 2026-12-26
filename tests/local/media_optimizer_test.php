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
use tool_turbo\local\engine\media_optimizer;

#[CoversClass(media_optimizer::class)]
/**
 * Tests for image optimisation.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\engine\media_optimizer
 */
final class media_optimizer_test extends \advanced_testcase {
    /**
     * Builds a noisy JPEG that compresses badly at high quality.
     *
     * @param int $width
     * @param int $height
     * @return string
     */
    private function photo(int $width, int $height): string {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(42);
        for ($i = 0; $i < 3000; $i++) {
            $colour = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagefilledellipse($image, mt_rand(0, $width), mt_rand(0, $height), mt_rand(5, 80), mt_rand(5, 80), $colour);
        }
        ob_start();
        imagejpeg($image, null, 100);
        return (string)ob_get_clean();
    }

    /**
     * Skips when GD is not available.
     */
    protected function setUp(): void {
        parent::setUp();
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available.');
        }
    }

    /**
     * Wide images are scaled to the maximum width in their own format.
     */
    public function test_reencode_scales_down(): void {
        $this->resetAfterTest();
        $result = media_optimizer::reencode($this->photo(3000, 1500), 'image/jpeg');
        $this->assertNotNull($result['data']);
        $this->assertSame(3000, $result['widthold']);
        $this->assertSame(1920, $result['widthnew']);
        $size = getimagesizefromstring($result['data']);
        $this->assertSame([1920, 960], [$size[0], $size[1]]);
        $this->assertSame('image/jpeg', $size['mime']);
        $this->assertNull(media_optimizer::reencode('not an image', 'image/jpeg')['data']);
    }

    /**
     * Protected areas are refused, even when an admin lists them.
     */
    public function test_protected_areas(): void {
        $this->resetAfterTest();
        $this->assertTrue(media_optimizer::is_forbidden('assignsubmission_file', 'submission_files'));
        $this->assertTrue(media_optimizer::is_forbidden('question', 'questiontext'));
        $this->assertTrue(media_optimizer::is_forbidden('user', 'draft'));
        $this->assertFalse(media_optimizer::is_forbidden('mod_page', 'content'));
        set_config('mediaareas', "mod_page/content\nassignsubmission_file/submission_files\nbroken", 'tool_turbo');
        $this->assertSame([['mod_page', 'content']], media_optimizer::areas());
    }

    /**
     * A course image is optimised in place and its original restored from the vault.
     */
    public function test_optimise_and_revert(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Grundlagen der Statistik']);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $context = \context_module::instance($page->cmid);
        $original = $this->photo(2600, 1300);
        $file = get_file_storage()->create_file_from_string(['contextid' => $context->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'Hoersaal.jpg',
            'userid' => get_admin()->id], $original);

        $result = media_optimizer::optimise_file($file);
        $this->assertSame('optimised', $result['status']);
        $this->assertGreaterThan(0, $result['saved']);

        $same = get_file_storage()->get_file_by_id($file->get_id());
        $this->assertSame('Hoersaal.jpg', $same->get_filename());
        $this->assertSame('image/jpeg', $same->get_mimetype());
        $this->assertEquals(get_admin()->id, $same->get_userid());
        $this->assertLessThan(strlen($original), $same->get_filesize());

        $log = $DB->get_record('tool_turbo_media_log', ['fileid' => $file->get_id()], '*', MUST_EXIST);
        media_optimizer::revert((int)$log->id);
        $this->assertSame(sha1($original), get_file_storage()->get_file_by_id($file->get_id())->get_contenthash());
        $this->assertSame('reverted', $DB->get_field('tool_turbo_media_log', 'status', ['id' => $log->id]));
    }

    /**
     * An image that was replaced by a new one after the optimisation is not overwritten with the old original.
     */
    public function test_revert_keeps_newer_image(): void {
        $this->resetAfterTest();
        $fs = get_file_storage();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $record = ['contextid' => \context_module::instance($page->cmid)->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'Hoersaal.jpg'];
        $file = $fs->create_file_from_string($record, $this->photo(2600, 1300));
        $this->assertSame('optimised', media_optimizer::optimise_file($file)['status']);

        $new = $this->photo(800, 400);
        $file->replace_file_with($fs->create_file_from_string(['filename' => 'Neu.jpg'] + $record, $new));
        $this->assertSame(0, media_optimizer::revert_all());
        $this->assertDebuggingCalled();
        $this->assertSame(sha1($new), $fs->get_file_by_id($file->get_id())->get_contenthash());
    }

    /**
     * The original leaves the vault after the course was deleted, also when the optimiser is switched off.
     */
    public function test_vault_after_course_deletion(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('media', 0, 'tool_turbo');
        $files = [];
        $courses = [];
        foreach (['Grundlagen der Statistik', 'Advanced Networking'] as $name) {
            $course = $this->getDataGenerator()->create_course(['fullname' => $name]);
            $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
            $file = get_file_storage()->create_file_from_string(['contextid' => \context_module::instance($page->cmid)->id,
                'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0, 'filepath' => '/',
                'filename' => 'Hoersaal.jpg'], $this->photo(2600, 1300));
            $this->assertSame('optimised', media_optimizer::optimise_file($file)['status']);
            $files[] = $file->get_id();
            $courses[] = $course;
        }
        delete_course($courses[0], false);

        $this->expectOutputRegex('/removed 1 records of deleted images/');
        (new \tool_turbo\task\media_optimization())->execute();

        // Only the image of the remaining course is left.
        $log = $DB->get_records('tool_turbo_media_log');
        $this->assertCount(1, $log);
        $log = reset($log);
        $this->assertEquals($files[1], $log->fileid);
        $vault = get_file_storage()->get_area_files(\context_system::instance()->id, 'tool_turbo', 'vault', false, 'id', false);
        $this->assertCount(1, $vault);
        $this->assertEquals($log->id, reset($vault)->get_itemid());
    }

    /**
     * Every reason for leaving an image alone has a text, and other messages stay as they are.
     */
    public function test_note_text(): void {
        $source = file_get_contents((new \ReflectionClass(media_optimizer::class))->getFileName());
        preg_match_all("/(?:none\\(|note = )'([^']+)'(?! \\.)/", $source, $matches);
        $this->assertGreaterThan(5, count($matches[1]));
        foreach ($matches[1] as $note) {
            $this->assertNotSame($note, media_optimizer::note_text($note));
        }
        $this->assertSame('Saves less than 10%', media_optimizer::note_text('saving below 10%'));
        $this->assertSame('Disk full', media_optimizer::note_text('Disk full'));
    }
}
