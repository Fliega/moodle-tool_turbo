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

namespace tool_turbo;

use core\hook\output\before_footer_html_generation;
use core\hook\output\before_http_headers;
use core\hook\output\before_standard_head_html_generation;
use tool_turbo\local\engine\frontend_accelerator;
use tool_turbo\local\profiler\bottleneck_profiler;

/**
 * Output hooks. Each one is a few config reads on the hot path and never throws.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {

    /**
     * Adds preconnect and dns-prefetch hints.
     *
     * @param before_standard_head_html_generation $hook
     */
    public static function before_standard_head_html_generation(before_standard_head_html_generation $hook): void {
        try {
            if (during_initial_install() || !get_config('tool_turbo', 'enabled')) {
                return;
            }
            $html = frontend_accelerator::resource_hints();
            if ($html !== '') {
                $hook->add_html($html);
            }
        } catch (\Throwable $e) {
            debugging('tool_turbo: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Starts the lazy loading output buffer on eligible pages.
     *
     * @param before_http_headers $hook
     */
    public static function before_http_headers(before_http_headers $hook): void {
        global $PAGE;
        try {
            if (during_initial_install() || !get_config('tool_turbo', 'enabled')) {
                return;
            }
            if (frontend_accelerator::applies_to($PAGE)) {
                frontend_accelerator::start();
            }
        } catch (\Throwable $e) {
            debugging('tool_turbo: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Samples the request for the bottleneck profiler.
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer_html_generation(before_footer_html_generation $hook): void {
        global $PAGE;
        try {
            if (during_initial_install() || !get_config('tool_turbo', 'enabled')) {
                return;
            }
            if (bottleneck_profiler::should_sample()) {
                bottleneck_profiler::record($PAGE);
            }
        } catch (\Throwable $e) {
            debugging('tool_turbo: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
