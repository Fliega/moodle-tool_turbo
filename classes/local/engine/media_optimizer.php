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

namespace tool_turbo\local\engine;

/**
 * Shrinks oversized course images in place, with a vault copy of every original.
 *
 * Scope is limited on purpose. Only images embedded in course content are touched
 * (activity descriptions, page and book content, course and section summaries, labels).
 * Never touched: student submissions and feedback, quiz and question files, backups,
 * user files, drafts, and anything outside the admin's component and file area list.
 *
 * The file keeps its name, format and path. Changing the name or format (for example to
 * WebP) would break every link in the HTML that embeds the image, so the optimizer
 * downsizes and re-encodes in the same format instead. stored_file::replace_file_with()
 * swaps the content, which keeps the file record, its URL and Moodle's content hash
 * integrity. The original goes to the vault file area of tool_turbo in the system
 * context and can be restored with one click. It is deleted once the image itself is gone.
 *
 * JPEG orientation from EXIF is applied before stripping metadata, otherwise portrait
 * photos would turn sideways. When the exif extension is missing, JPEGs that carry EXIF
 * data are skipped instead of risking that.
 *
 * Only GD is used, which Moodle already requires, so there is no extra dependency.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class media_optimizer {
    /** @var string Default allow list: component/filearea, one per line. */
    public const DEFAULT_AREAS = "course/summary\ncourse/section\nmod_page/content\nmod_page/intro\nmod_book/chapter\n"
        . "mod_book/intro\nmod_label/intro\nmod_lesson/page_contents\nmod_forum/intro\nmod_glossary/intro\nmod_wiki/intro\n"
        . "mod_resource/intro\nmod_url/intro\nmod_folder/intro\nmod_assign/intro\nmod_lti/intro\nmod_h5pactivity/intro";

    /** @var string[] Never touched, whatever the admin configures. */
    public const FORBIDDEN_COMPONENTS = ['assignsubmission_', 'assignfeedback_', 'grade', 'mod_quiz', 'question',
        'qtype_', 'user', 'backup', 'mod_workshop', 'tool_turbo', 'mod_data', 'mod_forum/attachment',
        'mod_lesson/essay_responses', 'mod_lesson/essay_answers'];

    /** @var int Files handled per run. */
    private const BATCH = 40;

    /**
     * Allowed component/filearea pairs.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public static function areas(): array {
        $raw = get_config('tool_turbo', 'mediaareas');
        $lines = preg_split('/\R/', $raw === false ? self::DEFAULT_AREAS : (string)$raw);
        $out = [];
        foreach ($lines as $line) {
            $parts = explode('/', trim($line), 2);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || self::is_forbidden($parts[0], $parts[1])) {
                continue;
            }
            $out[] = [clean_param($parts[0], PARAM_COMPONENT), clean_param($parts[1], PARAM_AREA)];
        }
        return $out;
    }

    /**
     * Whether a component and area are protected.
     *
     * @param string $component
     * @param string $filearea
     * @return bool
     */
    public static function is_forbidden(string $component, string $filearea): bool {
        foreach (self::FORBIDDEN_COMPONENTS as $blocked) {
            if (str_contains($blocked, '/')) {
                if ($blocked === $component . '/' . $filearea) {
                    return true;
                }
            } else if ($component === $blocked || (str_ends_with($blocked, '_') && str_starts_with($component, $blocked))) {
                return true;
            }
        }
        return $filearea === 'draft';
    }

    /**
     * SQL selecting candidate files.
     *
     * @return array{0: string, 1: array}
     */
    private static function candidate_sql(): array {
        $min = max(50, (int)(get_config('tool_turbo', 'mediaminkb') ?: 200)) * 1024;
        $areas = self::areas();
        if (!$areas) {
            return ['1 = 0', []];
        }
        $or = [];
        $params = ['minsize' => $min, 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
        foreach ($areas as $i => [$component, $filearea]) {
            $or[] = "(f.component = :c{$i} AND f.filearea = :a{$i})";
            $params["c{$i}"] = $component;
            $params["a{$i}"] = $filearea;
        }
        $where = "f.filename <> '.' AND f.filesize >= :minsize AND f.mimetype IN (:jpeg, :png)
                  AND (" . implode(' OR ', $or) . ")
                  AND NOT EXISTS (SELECT 1 FROM {tool_turbo_media_log} m WHERE m.fileid = f.id)";
        return [$where, $params];
    }

    /**
     * Number of images still waiting.
     *
     * @return int
     */
    public static function count_candidates(): int {
        global $DB;
        // The files table is the biggest table on most sites: cache the count for five minutes.
        $cache = \cache::make('tool_turbo', 'status');
        $count = $cache->get('mediapending');
        if ($count === false) {
            [$where, $params] = self::candidate_sql();
            $count = (int)$DB->count_records_sql("SELECT COUNT(1) FROM {files} f WHERE $where", $params);
            $cache->set('mediapending', $count);
        }
        return (int)$count;
    }

    /**
     * Processes one batch.
     *
     * @param int $limit
     * @return array{optimised: int, skipped: int, failed: int, saved: int, paused: bool}
     */
    public static function run(int $limit = self::BATCH): array {
        global $DB;
        $result = ['optimised' => 0, 'skipped' => 0, 'failed' => 0, 'saved' => 0, 'paused' => false];
        // Decoding a 20 megapixel photo needs about 100 MB, more than a default web request allows.
        \core_php_time_limit::raise(300);
        raise_memory_limit(MEMORY_HUGE);
        [$where, $params] = self::candidate_sql();
        $ids = $DB->get_fieldset_sql("SELECT f.id FROM {files} f WHERE $where ORDER BY f.filesize DESC", $params, 0, $limit);
        $fs = get_file_storage();
        foreach ($ids as $id) {
            if (task_governor::should_pause()) {
                $result['paused'] = true;
                break;
            }
            $file = $fs->get_file_by_id((int)$id);
            if (!$file) {
                continue;
            }
            $outcome = self::optimise_file($file);
            $result[$outcome['status'] === 'optimised' ? 'optimised' : ($outcome['status'] === 'failed' ? 'failed' : 'skipped')]++;
            $result['saved'] += $outcome['saved'];
        }
        return $result;
    }

    /**
     * Optimises one file and logs the outcome.
     *
     * @param \stored_file $file
     * @return array{status: string, saved: int}
     */
    public static function optimise_file(\stored_file $file): array {
        global $DB;
        $now = time();
        $log = (object)[
            'fileid' => $file->get_id(), 'vaultfileid' => 0, 'contenthashold' => $file->get_contenthash(),
            'contenthashnew' => $file->get_contenthash(), 'filesizeold' => $file->get_filesize(),
            'filesizenew' => $file->get_filesize(), 'widthold' => 0, 'widthnew' => 0, 'status' => 'skipped',
            'note' => '', 'timecreated' => $now, 'timemodified' => $now,
        ];
        if (self::is_forbidden($file->get_component(), $file->get_filearea())) {
            $log->note = 'protected area';
            $DB->insert_record('tool_turbo_media_log', $log);
            return ['status' => 'skipped', 'saved' => 0];
        }
        try {
            $content = $file->get_content();
            $encoded = self::reencode($content);
            $log->widthold = $encoded['widthold'];
            if ($encoded['data'] === null) {
                $log->note = $encoded['note'];
                $DB->insert_record('tool_turbo_media_log', $log);
                return ['status' => 'skipped', 'saved' => 0];
            }
            $minsaving = max(1, (int)(get_config('tool_turbo', 'mediaminsaving') ?: 10));
            $newsize = strlen($encoded['data']);
            if ($newsize > $file->get_filesize() * (1 - $minsaving / 100)) {
                $log->note = 'saving below ' . $minsaving . '%';
                $DB->insert_record('tool_turbo_media_log', $log);
                return ['status' => 'skipped', 'saved' => 0];
            }

            $fs = get_file_storage();
            $syscontext = \context_system::instance();
            $transaction = $DB->start_delegated_transaction();
            $log->id = $DB->insert_record('tool_turbo_media_log', $log);
            $vault = $fs->create_file_from_storedfile([
                'contextid' => $syscontext->id, 'component' => 'tool_turbo', 'filearea' => 'vault',
                'itemid' => $log->id, 'filepath' => '/', 'filename' => $file->get_filename(),
            ], $file);
            $temp = $fs->create_file_from_string([
                'contextid' => $syscontext->id, 'component' => 'tool_turbo', 'filearea' => 'temp',
                'itemid' => $log->id, 'filepath' => '/', 'filename' => $file->get_filename(),
                // The image takes over the owner of the file that replaces it.
                'userid' => $file->get_userid(),
            ], $encoded['data']);
            $file->replace_file_with($temp);
            $temp->delete();
            $log->vaultfileid = $vault->get_id();
            $log->contenthashnew = $file->get_contenthash();
            $log->filesizenew = $file->get_filesize();
            $log->widthnew = $encoded['widthnew'];
            $log->status = 'optimised';
            $log->note = '';
            $DB->update_record('tool_turbo_media_log', $log);
            $transaction->allow_commit();
            self::log_event(\tool_turbo\event\media_optimised::class, $log, $file);
            return ['status' => 'optimised', 'saved' => $log->filesizeold - $log->filesizenew];
        } catch (\Throwable $e) {
            // Undo the half-written log row, vault copy and file swap; rollback() rethrows, which we expect here.
            if (isset($transaction) && !$transaction->is_disposed()) {
                try {
                    $transaction->rollback($e);
                } catch (\Throwable $rolledback) {
                    unset($rolledback);
                }
            }
            unset($log->id);
            $log->status = 'failed';
            $log->vaultfileid = 0;
            $log->contenthashnew = $log->contenthashold;
            $log->filesizenew = $log->filesizeold;
            $log->note = \core_text::substr($e->getMessage(), 0, 255);
            try {
                $DB->insert_record('tool_turbo_media_log', $log);
            } catch (\Throwable $ignored) {
                debugging('tool_turbo: could not log media failure for file ' . $file->get_id(), DEBUG_DEVELOPER);
            }
            return ['status' => 'failed', 'saved' => 0];
        }
    }

    /**
     * Why an image was left as it is, in the language of the reader.
     *
     * The log keeps the reasons in English, because it is written by cron. Messages of the system are shown as they are.
     *
     * @param string $note Text from the log.
     * @return string
     */
    public static function note_text(string $note): string {
        $reasons = [
            'protected area' => 'medianote_protected',
            'gd missing' => 'medianote_nogd',
            'not an image' => 'medianote_noimage',
            'too large to process safely' => 'medianote_toolarge',
            'exif extension missing' => 'medianote_noexif',
            'decode failed' => 'medianote_unreadable',
            'animated' => 'medianote_animated',
            'print colours' => 'medianote_cmyk',
            'other format' => 'medianote_format',
            'result unreadable' => 'medianote_result',
        ];
        if (isset($reasons[$note])) {
            return get_string($reasons[$note], 'tool_turbo');
        }
        if (preg_match('/^saving below (\d+)%$/', $note, $match)) {
            return get_string('medianote_saving', 'tool_turbo', $match[1]);
        }
        return $note;
    }

    /**
     * Resizes and re-encodes an image in its own format. That is the format of its content: a PNG image can be named .jpg.
     *
     * @param string $content
     * @return array{data: string|null, note: string, widthold: int, widthnew: int}
     */
    public static function reencode(string $content): array {
        $none = static fn(string $note, int $w = 0) => ['data' => null, 'note' => $note, 'widthold' => $w, 'widthnew' => $w];
        if (!function_exists('imagecreatefromstring')) {
            return $none('gd missing');
        }
        $size = @getimagesizefromstring($content);
        if (!$size) {
            return $none('not an image');
        }
        [$width, $height, $type] = $size;
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return $none('other format', $width);
        }
        if ($width * $height > 40000000) {
            return $none('too large to process safely', $width);
        }
        if (($size['channels'] ?? 3) === 4) {
            return $none('print colours', $width);
        }
        if (self::is_animated($content)) {
            return $none('animated', $width);
        }
        $orientation = self::orientation($content);
        if ($orientation === null) {
            return $none('exif extension missing', $width);
        }
        $image = @imagecreatefromstring($content);
        if (!$image) {
            return $none('decode failed', $width);
        }
        $image = match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $maxwidth = max(640, (int)(get_config('tool_turbo', 'mediamaxwidth') ?: 1920));
        $newwidth = $width;
        $newheight = $height;
        if ($width > $maxwidth) {
            $newwidth = $maxwidth;
            $newheight = max(1, (int)round($height * $maxwidth / $width));
            $resized = imagecreatetruecolor($newwidth, $newheight);
            if ($type === IMAGETYPE_PNG) {
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
            }
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newwidth, $newheight, $width, $height);
            $image = $resized;
        } else if ($type === IMAGETYPE_PNG) {
            imagesavealpha($image, true);
        }
        ob_start();
        if ($type === IMAGETYPE_PNG) {
            imagepng($image, null, 9);
        } else {
            imageinterlace($image, true);
            imagejpeg($image, null, max(50, min(95, (int)(get_config('tool_turbo', 'mediaquality') ?: 82))));
        }
        $data = (string)ob_get_clean();
        if ($data !== '') {
            // GD drops the colour profile. Without it, photos of current phones look dull. Both formats allow it at the start.
            $start = $type === IMAGETYPE_PNG ? 33 : 2;
            $data = substr($data, 0, $start) . self::colour_profile($content) . substr($data, $start);
        }
        // GD images are objects since PHP 8.0 and are freed with the variable; imagedestroy() is deprecated in 8.5.
        unset($image);
        if (array_slice(@getimagesizefromstring($data) ?: [], 0, 3) !== [$newwidth, $newheight, $type]) {
            return $none('result unreadable', $size[0]);
        }
        return ['data' => $data, 'note' => '', 'widthold' => $size[0], 'widthnew' => $newwidth];
    }

    /**
     * Whether a PNG image has more than one frame. GD keeps only the first.
     *
     * @param string $content
     * @return bool
     */
    private static function is_animated(string $content): bool {
        $data = strpos($content, 'IDAT');
        return $data !== false && str_starts_with($content, "\x89PNG") && str_contains(substr($content, 0, $data), 'acTL');
    }

    /**
     * How a camera held the image, 1 to 8 as defined by EXIF.
     *
     * @param string $content
     * @return int|null Null when the image has such data and it cannot be read.
     */
    private static function orientation(string $content): ?int {
        if (!str_starts_with($content, "\xff\xd8") || !str_contains(substr($content, 0, 65536), 'Exif')) {
            return 1;
        }
        if (!function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($content));
        return (int)($exif['Orientation'] ?? 1);
    }

    /**
     * The RGB colour profile of an image as it is stored in the file. Profiles for grey or print colours do not fit the result.
     *
     * @param string $content
     * @return string Empty without a profile.
     */
    private static function colour_profile(string $content): string {
        $found = '';
        if (str_starts_with($content, "\x89PNG")) {
            for ($pos = 8; $pos + 12 <= strlen($content); $pos += 12 + $length) {
                $length = unpack('N', $content, $pos)[1];
                $type = substr($content, $pos + 4, 4);
                if ($type === 'iCCP') {
                    $chunk = substr($content, $pos + 8, $length);
                    $icc = @gzuncompress(substr($chunk, (int)strpos($chunk, "\0") + 2));
                    return $icc !== false && substr($icc, 16, 4) === 'RGB ' ? substr($content, $pos, 12 + $length) : '';
                }
                if ($type === 'IDAT') {
                    break;
                }
            }
            return $found;
        }
        // A long profile is spread over several segments. The first one has the header with the kind of colours.
        $length = 0;
        for ($pos = 2; $pos + 4 <= strlen($content); $pos += $length) {
            if ($content[$pos] !== "\xff" || $content[$pos + 1] === "\xda") {
                break;
            }
            $length = 2 + unpack('n', $content, $pos + 2)[1];
            if ($content[$pos + 1] === "\xe2" && substr($content, $pos + 4, 12) === "ICC_PROFILE\0") {
                if ($found === '' && substr($content, $pos + 34, 4) !== 'RGB ') {
                    return '';
                }
                $found .= substr($content, $pos, $length);
            }
        }
        return $found;
    }

    /**
     * Versions up to 1.0.5 mirrored some photos, kept one frame of animated images, lost colour profiles and changed the format of
     * images with a wrong name. This gives such images their original back and forgets them, so that the optimiser may handle
     * them again. Stops while the server is busy.
     *
     * @param int $afterid Continues after this record.
     * @param int $untilid The last record of an earlier version.
     * @param int $limit
     * @return int|null The last record looked at, null at the end.
     */
    public static function repair(int $afterid = 0, int $untilid = PHP_INT_MAX, int $limit = 200): ?int {
        global $DB;
        $rows = $DB->get_records_select(
            'tool_turbo_media_log',
            "status = 'optimised' AND id > ? AND id <= ?",
            [$afterid, $untilid],
            'id',
            'id, fileid, vaultfileid',
            0,
            $limit
        );
        $fs = get_file_storage();
        foreach ($rows as $row) {
            if (task_governor::should_pause()) {
                return $afterid;
            }
            $afterid = (int)$row->id;
            try {
                $vault = $fs->get_file_by_id((int)$row->vaultfileid);
                $content = $vault ? $vault->get_content() : '';
                $size = @getimagesizefromstring($content);
                $mirrored = in_array(self::orientation($content), [2, 4, 5, 7], true);
                // The usual profile sRGB is also what browsers assume without one.
                $colours = ($size['channels'] ?? 3) === 4 || !preg_match('/^$|sRGB/', self::colour_profile($content));
                $renamed = $size && $size['mime'] !== $vault->get_mimetype();
                if ($mirrored || $colours || $renamed || self::is_animated($content)) {
                    self::revert((int)$row->id);
                    $DB->delete_records('tool_turbo_media_log', ['id' => $row->id]);
                }
            } catch (\Throwable $e) {
                // For example an image that a teacher has replaced since then: it stays as it is.
                mtrace('tool_turbo: image ' . $row->fileid . ' left as it is: ' . $e->getMessage());
            }
        }
        return count($rows) < $limit ? null : $afterid;
    }

    /**
     * Restores the original of an optimised file from the vault.
     *
     * @param int $logid
     */
    public static function revert(int $logid): void {
        global $DB;
        $log = $DB->get_record('tool_turbo_media_log', ['id' => $logid], '*', MUST_EXIST);
        if ($log->status !== 'optimised') {
            return;
        }
        $fs = get_file_storage();
        $file = $fs->get_file_by_id((int)$log->fileid);
        $vault = $fs->get_file_by_id((int)$log->vaultfileid);
        if (!$file || !$vault) {
            throw new \moodle_exception('errormediarevert', 'tool_turbo');
        }
        if ($file->get_contenthash() !== $log->contenthashnew) {
            // Somebody uploaded a new image in its place; Moodle keeps the file id in this case.
            throw new \moodle_exception('errormediachanged', 'tool_turbo');
        }
        $file->replace_file_with($vault);
        $vault->delete();
        $log->status = 'reverted';
        $log->timemodified = time();
        $DB->update_record('tool_turbo_media_log', $log);
        self::log_event(\tool_turbo\event\media_restored::class, $log, $file);
    }

    /**
     * Logs a media change in the context the image belongs to, so it shows up in that course's logs.
     *
     * Called after the change is committed. A logging failure must not turn a finished change into a reported
     * failure, so it is only reported to developers.
     *
     * @param string $eventclass media_optimised or media_restored.
     * @param \stdClass $log Media log row.
     * @param \stored_file $file The image.
     */
    private static function log_event(string $eventclass, \stdClass $log, \stored_file $file): void {
        try {
            $context = \context::instance_by_id($file->get_contextid(), IGNORE_MISSING) ?: \context_system::instance();
            $eventclass::fire((int)$log->id, ['fileid' => (int)$file->get_id(),
                'bytessaved' => max(0, (int)$log->filesizeold - (int)$log->filesizenew)], $context);
        } catch (\Throwable $e) {
            debugging('tool_turbo: could not log media change ' . $log->id . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Restores every optimised original. Used on uninstall, before the vault is deleted.
     *
     * @return int Restored files.
     */
    public static function revert_all(): int {
        global $DB;
        $count = 0;
        foreach ($DB->get_fieldset_select('tool_turbo_media_log', 'id', "status = 'optimised'") as $id) {
            try {
                self::revert((int)$id);
                $count++;
            } catch (\Throwable $e) {
                debugging('tool_turbo: could not restore media log ' . $id, DEBUG_DEVELOPER);
            }
        }
        return $count;
    }

    /**
     * Deletes the vault copy and the log row of images that no longer exist.
     *
     * @param int $limit Images handled per run.
     * @return int Number of deleted log rows.
     */
    public static function delete_orphans(int $limit = 1000): int {
        global $DB;
        $ids = $DB->get_records_sql("SELECT m.id
                                        FROM {tool_turbo_media_log} m
                                   LEFT JOIN {files} f ON f.id = m.fileid
                                       WHERE f.id IS NULL
                                    ORDER BY m.id", [], 0, $limit);
        $fs = get_file_storage();
        $contextid = \context_system::instance()->id;
        foreach (array_keys($ids) as $id) {
            $fs->delete_area_files($contextid, 'tool_turbo', 'vault', (int)$id);
            $DB->delete_records('tool_turbo_media_log', ['id' => $id]);
        }
        return count($ids);
    }

    /**
     * Totals for the dashboard.
     *
     * @return array{optimised: int, saved: int, pending: int, skipped: int}
     */
    public static function totals(): array {
        global $DB;
        $row = $DB->get_record_sql("SELECT COUNT(1) AS n, COALESCE(SUM(filesizeold - filesizenew), 0) AS saved
                                      FROM {tool_turbo_media_log} WHERE status = 'optimised'");
        return [
            'optimised' => (int)$row->n,
            'saved' => (int)$row->saved,
            'pending' => self::count_candidates(),
            'skipped' => $DB->count_records('tool_turbo_media_log', ['status' => 'skipped']),
        ];
    }
}
