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

/**
 * Tests for image optimisation.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(media_optimizer::class)]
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
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'Hoersaal.jpg'], $original);

        $result = media_optimizer::optimise_file($file);
        $this->assertSame('optimised', $result['status']);
        $this->assertGreaterThan(0, $result['saved']);

        $same = get_file_storage()->get_file_by_id($file->get_id());
        $this->assertSame('Hoersaal.jpg', $same->get_filename());
        $this->assertSame('image/jpeg', $same->get_mimetype());
        $this->assertLessThan(strlen($original), $same->get_filesize());

        $log = $DB->get_record('tool_turbo_media_log', ['fileid' => $file->get_id()], '*', MUST_EXIST);
        media_optimizer::revert((int)$log->id);
        $this->assertSame(sha1($original), get_file_storage()->get_file_by_id($file->get_id())->get_contenthash());
        $this->assertSame('reverted', $DB->get_field('tool_turbo_media_log', 'status', ['id' => $log->id]));
    }
}
