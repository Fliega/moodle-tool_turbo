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

use tool_turbo\local\profiler\system_info;

/**
 * Warms caches after a purge, a reboot or a new container, before users arrive.
 *
 * Stages, each timed and reported:
 *  1. theme   Compiles the CSS of every theme in use with Moodle's own builder.
 *  2. js      Requests the combined RequireJS and YUI bundles once, through this node's own
 *             web server, so the first student does not pay for the build.
 *  3. strings Loads the language strings of every installed component for the site
 *             language and the most used user languages.
 *  4. modinfo Rebuilds the course module cache of courses used in the last 14 days or
 *             starting within 48 hours, in batches with the load circuit breaker.
 *
 * Readiness is tracked per node with a marker file in localcachedir that names the theme
 * and JS revisions it was warmed for. A purge bumps the revisions, so the marker no longer
 * matches and the node reports "not ready" until it was warmed again. This is what
 * cli/warm_node.php --readiness checks.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cache_warmer {
    /** @var string[] All stages in order. */
    public const STAGES = ['theme', 'js', 'strings', 'modinfo'];

    /** @var int Courses per modinfo batch. */
    private const BATCH = 25;

    /**
     * Runs the selected stages.
     *
     * @param string[] $stages
     * @param string|null $baseurl Web address of this node for the JS stage; defaults to wwwroot.
     * @param callable|null $progress Receives (stage, message) for CLI output.
     * @param string $requestedby Server that asked for the warm-up; another one may run it.
     * @return array{stages: array, ready: bool, seconds: float}
     */
    public static function warm(
        array $stages = self::STAGES,
        ?string $baseurl = null,
        ?callable $progress = null,
        string $requestedby = ''
    ): array {
        $start = microtime(true);
        $report = [];
        foreach (array_intersect(self::STAGES, $stages) as $stage) {
            $t = microtime(true);
            try {
                $detail = match ($stage) {
                    'theme' => self::warm_themes(),
                    'js' => self::warm_js($baseurl),
                    'strings' => self::warm_strings(),
                    'modinfo' => self::warm_modinfo($progress),
                };
                $report[$stage] = ['ok' => true, 'detail' => $detail, 'seconds' => round(microtime(true) - $t, 2)];
            } catch (\Throwable $e) {
                $report[$stage] = ['ok' => false, 'detail' => $e->getMessage(), 'seconds' => round(microtime(true) - $t, 2)];
            }
            if ($progress) {
                $progress($stage, $report[$stage]);
            }
        }
        $ready = !array_filter($report, static fn($r) => !$r['ok']);
        if ($ready && array_intersect(['theme', 'js'], $stages)) {
            self::write_marker();
        }
        $result = ['key' => self::revision_key(), 'stages' => $report, 'ready' => $ready,
            'seconds' => round(microtime(true) - $start, 2), 'requestedby' => $requestedby];
        \tool_turbo\local\findings::store('warm', $result);
        \tool_turbo\event\caches_warmed::fire(null, ['stages' => implode(',', array_keys($report)), 'ready' => $ready,
            'seconds' => $result['seconds']]);
        return $result;
    }

    /**
     * Compiles the CSS of all themes in use.
     *
     * @return string
     */
    public static function warm_themes(): string {
        global $CFG;
        require_once($CFG->libdir . '/outputlib.php');
        $names = array_unique(array_filter(array_merge(
            [\theme_config::DEFAULT_THEME, $CFG->theme ?? ''],
            self::themes_in_use()
        )));
        $configs = [];
        foreach ($names as $name) {
            if (!\core_component::get_component_directory('theme_' . $name)) {
                continue;
            }
            // Every build changes the address of the stylesheet, and all browsers load it again. So only what is missing.
            $sub = theme_get_sub_revision_for_theme($name);
            $missing = array_filter(['ltr', 'rtl'], static fn($direction) => !is_readable(
                theme_get_css_filename($name, theme_get_revision(), $sub, $direction)
            ));
            if ($missing) {
                $configs[] = \theme_config::load($name);
            }
        }
        if ($configs) {
            theme_build_css_for_themes($configs, ['ltr', 'rtl'], true);
        }
        return implode(', ', $names);
    }

    /**
     * Themes set on categories, courses or users that are allowed by the site.
     *
     * @return string[]
     */
    public static function themes_in_use(): array {
        global $DB, $CFG;
        $themes = [];
        if (!empty($CFG->allowcategorythemes)) {
            $themes = array_merge($themes, $DB->get_fieldset_select('course_categories', 'DISTINCT theme', "theme <> ''"));
        }
        if (!empty($CFG->allowcoursethemes)) {
            $themes = array_merge($themes, $DB->get_fieldset_select('course', 'DISTINCT theme', "theme <> ''"));
        }
        return array_slice(array_unique($themes), 0, 10);
    }

    /**
     * Fetches the combined JavaScript bundles through this node's web server.
     *
     * The address is wwwroot or a CLI supplied URL pointing at this node; it is never taken
     * from a web form, which rules out using this as a request forgery vector.
     *
     * @param string|null $baseurl
     * @return string
     */
    public static function warm_js(?string $baseurl = null): string {
        global $CFG;
        $base = rtrim($baseurl ?: $CFG->wwwroot, '/');
        $rev = (int)($CFG->jsrev ?? -1);
        if ($rev <= 0) {
            return get_string('warmjsdisabled', 'tool_turbo');
        }
        $urls = [
            $base . '/lib/requirejs.php/' . $rev . '/core/first.js',
            $base . '/lib/requirejs.php/' . $rev . '/core/first.js?rtl',
            $base . '/lib/javascript.php/' . $rev . '/lib/polyfills/polyfill.js',
        ];
        // Moodle blocks requests to private addresses and unusual ports by default, but a node usually reaches itself there.
        $client = new \core\http_client([
            'timeout' => 30,
            'verify' => empty($CFG->tool_turbo_insecurewarm),
            'ignoresecurity' => true,
        ]);
        $done = 0;
        foreach ($urls as $url) {
            try {
                $response = $client->get($url, ['http_errors' => false]);
                $done += $response->getStatusCode() < 400 ? 1 : 0;
            } catch (\Throwable $e) {
                continue;
            }
        }
        if ($done === 0) {
            throw new \moodle_exception('warmjsfailed', 'tool_turbo', '', $base);
        }
        return $done . '/' . count($urls);
    }

    /**
     * Loads language strings of all components for the languages that matter.
     *
     * @return string
     */
    public static function warm_strings(): string {
        global $CFG, $DB;
        $manager = get_string_manager();
        $langs = [$CFG->lang];
        $top = $DB->get_records_sql("SELECT lang, COUNT(1) AS c FROM {user} WHERE deleted = 0 AND suspended = 0
                                     GROUP BY lang ORDER BY COUNT(1) DESC", [], 0, 3);
        foreach ($top as $row) {
            $langs[] = $row->lang;
        }
        $langs = array_unique(array_filter($langs, static fn($l) => get_string_manager()->translation_exists($l, false)));
        $components = ['core'];
        foreach (\core_component::get_plugin_types() as $type => $unused) {
            foreach (\core_component::get_plugin_list($type) as $name => $unuseddir) {
                $components[] = $type . '_' . $name;
            }
        }
        $count = 0;
        foreach ($langs as $lang) {
            foreach ($components as $component) {
                $manager->load_component_strings($component, $lang);
                $count++;
            }
        }
        return $count . ' / ' . implode(',', $langs);
    }

    /**
     * Rebuilds the course cache of recently used and soon starting courses.
     *
     * @param callable|null $progress
     * @param int[]|null $courseids Explicit list (Exam Shield); default is the activity based selection.
     *     An explicit list also runs while Exam Shield is active, because it is the shield's own pre-warm.
     * @return string
     */
    public static function warm_modinfo(?callable $progress = null, ?array $courseids = null): string {
        $forshield = $courseids !== null;
        global $DB;
        if ($courseids === null) {
            $since = time() - 14 * DAYSECS;
            $soon = time() + 2 * DAYSECS;
            $courseids = $DB->get_fieldset_sql(
                "SELECT DISTINCT c.id
                                                  FROM {course} c
                                             LEFT JOIN {user_lastaccess} ul ON ul.courseid = c.id AND ul.timeaccess > :since
                                                 WHERE c.id <> :site
                                                   AND (ul.id IS NOT NULL OR (c.startdate > :now AND c.startdate < :soon))",
                ['since' => $since, 'site' => SITEID, 'now' => time(), 'soon' => $soon]
            );
        }
        $done = 0;
        foreach (array_chunk(array_map('intval', $courseids), self::BATCH) as $chunk) {
            if (task_governor::should_pause($forshield)) {
                return get_string('warmpaused', 'tool_turbo', (object)['done' => $done, 'total' => count($courseids)]);
            }
            foreach ($chunk as $courseid) {
                try {
                    get_fast_modinfo($courseid);
                    $done++;
                } catch (\Throwable $e) {
                    continue;
                }
            }
            if ($progress) {
                $progress('modinfo', ['ok' => true, 'detail' => $done . '/' . count($courseids), 'seconds' => 0]);
            }
        }
        return $done . '/' . count($courseids);
    }

    /**
     * Whether this node was warmed for the current theme and JS revisions.
     *
     * @return bool
     */
    public static function is_ready(): bool {
        $file = self::marker_file();
        if (!is_readable($file)) {
            return false;
        }
        $marker = json_decode((string)file_get_contents($file), true);
        return is_array($marker) && ($marker['key'] ?? '') === self::revision_key();
    }

    /**
     * Revision key a warm run belongs to.
     *
     * @return string
     */
    public static function revision_key(): string {
        global $CFG;
        return (int)($CFG->themerev ?? 0) . '-' . (int)($CFG->jsrev ?? 0);
    }

    /**
     * Writes the node-local readiness marker.
     */
    private static function write_marker(): void {
        $file = self::marker_file();
        check_dir_exists(dirname($file), true, true);
        file_put_contents($file, json_encode(['key' => self::revision_key(), 'host' => system_info::hostname(),
            'time' => time()]));
    }

    /**
     * Path of the readiness marker.
     *
     * @return string
     */
    private static function marker_file(): string {
        global $CFG;
        $dir = $CFG->localcachedir ?? ($CFG->dataroot . '/localcache');
        return $dir . '/tool_turbo/warm.json';
    }
}
