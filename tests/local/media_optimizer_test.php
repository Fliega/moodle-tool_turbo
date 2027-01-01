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
 * @copyright  2026 Fliega {@link http://fliega.com}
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
        // The load of the test machine must not stop the work.
        $this->resetAfterTest();
        set_config('maxloadpercore', 1000, 'tool_turbo');
    }

    /**
     * Wide images are scaled to the maximum width in their own format.
     */
    public function test_reencode_scales_down(): void {
        $this->resetAfterTest();
        $result = media_optimizer::reencode($this->photo(3000, 1500));
        $this->assertNotNull($result['data']);
        $this->assertSame(3000, $result['widthold']);
        $this->assertSame(1920, $result['widthnew']);
        $size = getimagesizefromstring($result['data']);
        $this->assertSame([1920, 960], [$size[0], $size[1]]);
        $this->assertSame('image/jpeg', $size['mime']);
        $this->assertNull(media_optimizer::reencode('not an image')['data']);
    }

    /**
     * Puts EXIF data with only the orientation into a JPEG image.
     *
     * @param string $jpeg
     * @param int $orientation
     * @return string
     */
    private function turned(string $jpeg, int $orientation): string {
        $exif = "Exif\0\0II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x112, 3, 1, $orientation, 0) . pack('V', 0);
        return substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }

    /**
     * A PNG image with one more chunk after its header.
     *
     * @param string $type
     * @param string $data
     * @return string
     */
    private function png_with_chunk(string $type, string $data): string {
        ob_start();
        imagepng(imagecreatefromstring($this->photo(2400, 1200)), null, 1);
        $png = (string)ob_get_clean();
        $chunk = pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return substr($png, 0, 33) . $chunk . substr($png, 33);
    }

    /**
     * The red corner of the picture must appear where a browser shows it for each orientation.
     *
     * @return array[]
     */
    public static function orientation_provider(): array {
        return [[1, 0, 0], [2, 1, 0], [3, 1, 1], [4, 0, 1], [5, 0, 0], [6, 1, 0], [7, 1, 1], [8, 0, 1]];
    }

    /**
     * Photos keep the direction in which they were shown, also mirrored ones.
     *
     * @dataProvider orientation_provider
     * @param int $orientation
     * @param int $right
     * @param int $bottom
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orientation_provider')]
    public function test_orientation(int $orientation, int $right, int $bottom): void {
        $this->resetAfterTest();
        $image = imagecreatefromstring($this->photo(2400, 1200));
        imagefilledrectangle($image, 0, 0, 2400, 1200, 0xffffff);
        imagefilledrectangle($image, 0, 0, 400, 300, 0xff0000);
        ob_start();
        imagejpeg($image, null, 100);
        $data = media_optimizer::reencode($this->turned((string)ob_get_clean(), $orientation))['data'];
        $result = imagecreatefromstring($data);
        [$width, $height] = [imagesx($result), imagesy($result)];
        $this->assertSame($orientation > 4, $height > $width);
        $colour = imagecolorsforindex($result, imagecolorat($result, $right ? $width - 20 : 20, $bottom ? $height - 20 : 20));
        $this->assertLessThan(60, $colour['green']);
    }

    /**
     * Animated images and images for printing are left alone, and the colour profile survives.
     */
    public function test_special_images(): void {
        $this->resetAfterTest();
        $animated = $this->png_with_chunk('acTL', pack('NN', 2, 0));
        $this->assertSame('animated', media_optimizer::reencode($animated)['note']);

        $profile = str_pad(str_repeat("\0", 16) . 'RGB ', 200, 'Display P3');
        $png = $this->png_with_chunk('iCCP', "Display P3\0\0" . gzcompress($profile));
        $result = media_optimizer::reencode($png)['data'];
        $this->assertStringContainsString("iCCPDisplay P3\0", $result);
        $this->assertSame(1920, getimagesizefromstring($result)[0]);

        $segment = static fn(string $icc) => "\xff\xe2" . pack('n', strlen($icc) + 16) . "ICC_PROFILE\0\1\1" . $icc;
        $photo = $this->photo(2400, 1200);
        $result = media_optimizer::reencode(substr($photo, 0, 2) . $segment($profile) . substr($photo, 2))['data'];
        $this->assertStringContainsString($segment($profile), $result);
        $this->assertSame(1920, imagesx(imagecreatefromstring($result)));
        // The result is always RGB, so a profile for grey does not fit.
        $grey = str_replace('RGB ', 'GRAY', $profile);
        $result = media_optimizer::reencode(substr($photo, 0, 2) . $segment($grey) . substr($photo, 2))['data'];
        $this->assertStringNotContainsString('ICC_PROFILE', $result);
    }

    /**
     * The repair gives images back that earlier versions changed wrongly, and leaves the others.
     */
    public function test_repair(): void {
        global $DB;
        $this->resetAfterTest();
        $fs = get_file_storage();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $originals = ['normal' => $this->photo(2600, 1300), 'mirrored' => $this->turned($this->photo(2500, 1300), 2),
            'replaced' => $this->turned($this->photo(2400, 1300), 4)];
        $files = [];
        foreach ($originals as $name => $content) {
            $files[$name] = $fs->create_file_from_string(['contextid' => \context_module::instance($page->cmid)->id,
                'component' => 'mod_page', 'filearea' => 'content', 'itemid' => 0, 'filepath' => '/',
                'filename' => $name . '.jpg'], $content);
            $this->assertSame('optimised', media_optimizer::optimise_file($files[$name])['status']);
        }
        $new = $fs->create_file_from_string(['contextid' => \context_module::instance($page->cmid)->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'new.jpg'], $this->photo(300, 200));
        $files['replaced']->replace_file_with($new);

        $this->expectOutputRegex('/left as it is/');
        $first = media_optimizer::repair(0, PHP_INT_MAX, 1);
        $this->assertNotNull($first);
        $this->assertNull(media_optimizer::repair($first));
        $hash = static fn($name) => $fs->get_file_by_id($files[$name]->get_id())->get_contenthash();
        $this->assertSame(sha1($originals['mirrored']), $hash('mirrored'));
        $this->assertNotSame(sha1($originals['normal']), $hash('normal'));
        $this->assertSame($new->get_contenthash(), $hash('replaced'));
        $this->assertFalse($DB->record_exists('tool_turbo_media_log', ['fileid' => $files['mirrored']->get_id()]));
        $this->assertSame(2, $DB->count_records('tool_turbo_media_log', ['status' => 'optimised']));
    }

    /**
     * A PNG image with a colour profile and a transparent corner.
     *
     * @return string
     */
    private function transparent_png(): string {
        $image = imagecreatefromstring($this->photo(2400, 1200));
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 400, 300, 0x7fffffff);
        ob_start();
        imagepng($image, null, 1);
        $png = (string)ob_get_clean();
        $data = "Display P3\0\0" . gzcompress(str_pad(str_repeat("\0", 16) . 'RGB ', 200, 'Display P3'));
        $chunk = pack('N', strlen($data)) . 'iCCP' . $data . pack('N', crc32('iCCP' . $data));
        return substr($png, 0, 33) . $chunk . substr($png, 33);
    }

    /**
     * A JPEG image with a colour profile, held by the camera as given.
     *
     * @param int $orientation
     * @return string
     */
    private function photo_with_profile(int $orientation): string {
        $photo = $this->photo(2400, 1200);
        $icc = "ICC_PROFILE\0\1\1" . str_pad(str_repeat("\0", 16) . 'RGB ', 200, 'Display P3');
        $segment = "\xff\xe2" . pack('n', strlen($icc) + 2) . $icc;
        return $this->turned(substr($photo, 0, 2) . $segment . substr($photo, 2), $orientation);
    }

    /**
     * Images whose name does not match their content stay readable and keep the format of the content.
     */
    public function test_wrong_name(): void {
        $png = media_optimizer::reencode($this->transparent_png())['data'];
        $this->assertSame([1920, 960, IMAGETYPE_PNG], array_slice(getimagesizefromstring($png) ?: [], 0, 3));
        $image = @imagecreatefromstring($png);
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 20, 20))['alpha']);
        $this->assertStringContainsString("iCCPDisplay P3\0", $png);

        $jpeg = media_optimizer::reencode($this->photo_with_profile(6))['data'];
        $this->assertSame([1200, 2400, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($jpeg) ?: [], 0, 3));
        $this->assertSame(1200, imagesx(imagecreatefromstring($jpeg)));
        $this->assertStringContainsString('ICC_PROFILE', $jpeg);

        ob_start();
        imagegif(imagecreatefromstring($this->photo(2400, 1200)));
        $gif = media_optimizer::reencode((string)ob_get_clean());
        $this->assertSame([null, 'other format'], [$gif['data'], $gif['note']]);
    }

    /**
     * Version 1.0.5 stored such images in the format of their name. They get their original back, and the next run keeps it.
     */
    public function test_repair_wrong_name(): void {
        global $DB;
        $fs = get_file_storage();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $record = ['contextid' => \context_module::instance($page->cmid)->id, 'component' => 'mod_page', 'filearea' => 'content',
            'itemid' => 0, 'filepath' => '/'];
        foreach (['png.jpg' => $this->transparent_png(), 'photo.png' => $this->photo_with_profile(1)] as $name => $original) {
            $file = $fs->create_file_from_string(['filename' => $name] + $record, $original);
            $this->assertSame('optimised', media_optimizer::optimise_file($file)['status']);
            // What 1.0.5 left behind.
            ob_start();
            $name === 'png.jpg' ? imagejpeg(@imagecreatefromstring($original)) : imagepng(imagecreatefromstring($original));
            $other = $fs->create_file_from_string(['filename' => 'old' . $name] + $record, (string)ob_get_clean());
            $file->replace_file_with($other);
            $other->delete();
            $old = (int)$DB->get_field('tool_turbo_media_log', 'id', ['fileid' => $file->get_id()], MUST_EXIST);
            $DB->set_field('tool_turbo_media_log', 'contenthashnew', $file->get_contenthash(), ['fileid' => $file->get_id()]);

            $this->assertNull(media_optimizer::repair(0, $old));
            $file = $fs->get_file_by_id($file->get_id());
            $this->assertSame(sha1($original), $file->get_contenthash());
            $this->assertSame('optimised', media_optimizer::optimise_file($file)['status']);
            $result = $fs->get_file_by_id($file->get_id())->get_content();
            $this->assertSame(getimagesizefromstring($original)[2], getimagesizefromstring($result)[2] ?? null);
            // The new result is not touched again.
            $this->assertNull(media_optimizer::repair(0, $old));
            $this->assertSame(sha1($result), $fs->get_file_by_id($file->get_id())->get_contenthash());
        }
    }

    /**
     * The repair waits while the server is busy and goes on where it stopped.
     */
    public function test_repair_waits(): void {
        $this->resetAfterTest();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $record = ['contextid' => \context_module::instance($page->cmid)->id, 'component' => 'mod_page', 'filearea' => 'content',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'Hoersaal.jpg'];
        $file = get_file_storage()->create_file_from_string($record, $this->turned($this->photo(2500, 1300), 2));
        media_optimizer::optimise_file($file);
        $hash = $file->get_contenthash();

        $exam = \tool_turbo\local\engine\exam_shield::schedule('Exam', [], time() - 1, time() + HOURSECS);
        \tool_turbo\local\engine\exam_shield::arm($exam);
        $this->expectOutputRegex('/the server is busy/');
        $task = new \tool_turbo\task\repair_images();
        $task->execute();
        $this->assertSame($hash, get_file_storage()->get_file_by_id($file->get_id())->get_contenthash());
        $waiting = \core\task\manager::get_adhoc_tasks('\\tool_turbo\\task\\repair_images');
        $this->assertCount(1, $waiting);
        $this->assertGreaterThan(time() + MINSECS, reset($waiting)->get_next_run_time());
    }

    /**
     * Protected areas are refused, even when an admin lists them.
     */
    public function test_protected_areas(): void {
        $this->resetAfterTest();
        $this->assertTrue(media_optimizer::is_forbidden('assignsubmission_file', 'submission_files'));
        // Pictures that learners put into their texts, and pictures in the feedback to them.
        $this->assertTrue(media_optimizer::is_forbidden('assignsubmission_onlinetext', 'submissions_onlinetext'));
        $this->assertTrue(media_optimizer::is_forbidden('assignfeedback_comments', 'feedback'));
        $this->assertTrue(media_optimizer::is_forbidden('grade', 'feedback'));
        $this->assertTrue(media_optimizer::is_forbidden('mod_lesson', 'essay_answers'));
        $this->assertTrue(media_optimizer::is_forbidden('mod_lesson', 'essay_responses'));
        $this->assertFalse(media_optimizer::is_forbidden('mod_lesson', 'page_contents'));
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
