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
 * Front-end delivery: resource hints in the page head and native lazy loading.
 *
 * Resource hints: preconnect and dns-prefetch links for the origins an admin lists (video
 * hosts, font or CDN origins). Each origin is validated as an https URL and reduced to
 * scheme, host and port.
 *
 * Lazy loading: Moodle has no hook on the final HTML, so the accelerator buffers the page
 * output (started from the before_http_headers hook) and adds loading="lazy" and
 * decoding="async" to images and iframes that do not set loading themselves. The first
 * images of the page stay eager, because the logo and hero image decide the Largest
 * Contentful Paint. Only whole pages with standard layouts are touched; quiz attempt pages,
 * secure layouts, AJAX, CLI and file downloads are never buffered.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class frontend_accelerator {
    /** @var string[] Layouts that get lazy loading. */
    public const LAYOUTS = ['standard', 'course', 'incourse', 'frontpage', 'mydashboard', 'mycourses', 'coursecategory', 'report'];

    /** @var string[] Page type prefixes that are never rewritten. */
    public const EXCLUDED_PAGETYPES = ['mod-quiz-attempt', 'mod-quiz-review', 'mod-quiz-summary', 'admin-', 'login-'];

    /** @var int Number of eager images processed so far in this response. */
    private static int $seen = 0;

    /**
     * Link tags for the configured origins.
     *
     * @return string
     */
    public static function resource_hints(): string {
        $html = '';
        foreach (self::origins() as $origin) {
            $html .= '<link rel="preconnect" href="' . s($origin) . '" crossorigin>' . "\n";
            $html .= '<link rel="dns-prefetch" href="' . s($origin) . '">' . "\n";
        }
        return $html;
    }

    /**
     * Validated origins from the admin setting.
     *
     * @return string[]
     */
    public static function origins(): array {
        $out = [];
        foreach (preg_split('/\R/', (string)get_config('tool_turbo', 'preconnect')) as $line) {
            $line = trim($line);
            if ($line === '' || !preg_match('#^https://#i', $line)) {
                continue;
            }
            $parts = parse_url($line);
            if (empty($parts['host']) || !preg_match('/^[a-z0-9.-]+$/i', $parts['host'])) {
                continue;
            }
            $out[] = 'https://' . strtolower($parts['host']) . (!empty($parts['port']) ? ':' . (int)$parts['port'] : '');
        }
        return array_slice(array_values(array_unique($out)), 0, 10);
    }

    /**
     * Whether lazy loading applies to a page.
     *
     * @param \moodle_page $page
     * @return bool
     */
    public static function applies_to(\moodle_page $page): bool {
        if (!get_config('tool_turbo', 'lazyload') || CLI_SCRIPT || (defined('AJAX_SCRIPT') && AJAX_SCRIPT)) {
            return false;
        }
        return self::page_allowed((string)$page->pagelayout, (string)$page->pagetype);
    }

    /**
     * Whether a layout and page type may be rewritten: content layouts only, never exams, admin or login.
     *
     * @param string $layout
     * @param string $pagetype
     * @return bool
     */
    public static function page_allowed(string $layout, string $pagetype): bool {
        if (!in_array($layout, self::LAYOUTS, true)) {
            return false;
        }
        foreach (self::EXCLUDED_PAGETYPES as $prefix) {
            if (str_starts_with($pagetype, $prefix)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Starts output buffering for the current page.
     */
    public static function start(): void {
        self::$seen = 0;
        ob_start([self::class, 'rewrite']);
    }

    /**
     * Output buffer callback: adds lazy loading attributes.
     *
     * Matches opening img and iframe tags including quoted attribute values, and only appends
     * attributes. Comments and the content of script, style, textarea and template elements are
     * skipped. Tags that already define loading (eager or lazy) are left alone. When the regular
     * expression engine gives up, the page is returned unchanged.
     *
     * @param string $html
     * @return string
     */
    public static function rewrite(string $html): string {
        $setting = get_config('tool_turbo', 'eagerimages');
        $eager = $setting === false ? 2 : max(0, (int)$setting);
        // Possessive quantifiers keep the work linear: a long attribute is read once and never tried again.
        $pattern = '~<!--(?:[^-]++|-(?!->))*+-->(*SKIP)(*FAIL)'
            . '|<(script|style|textarea|template)\b[^>]*+>(?:[^<]++|<(?!/\1\b))*+</\1\b(*SKIP)(*FAIL)'
            . '|<(img|iframe)(?=[\s/>])((?:[^>=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'>][^\s>]*+|(?=>)))*+)>~i';
        $result = preg_replace_callback(
            $pattern,
            static function (array $m) use ($eager): string {
                [$all, , $name, $attrs] = $m;
                if (preg_match('/\bloading\s*=/i', $attrs)) {
                    return $all;
                }
                $tag = strtolower($name);
                if ($tag === 'img' && self::$seen++ < $eager) {
                    return $all;
                }
                $attrs = rtrim($attrs);
                // A slash directly after an unquoted value belongs to that value.
                $selfclosing = (bool)preg_match('~(?:^|[\s"\'])/$~', $attrs);
                $attrs = $selfclosing ? rtrim(substr($attrs, 0, -1)) : $attrs;
                $async = $tag === 'img' && !preg_match('/\bdecoding\s*=/i', $attrs);
                $extra = ' loading="lazy"' . ($async ? ' decoding="async"' : '');
                return '<' . $name . $attrs . $extra . ($selfclosing ? ' /' : '') . '>';
            },
            $html
        );
        return $result ?? $html;
    }
}
