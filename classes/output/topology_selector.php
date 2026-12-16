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

namespace tool_turbo\output;

use renderer_base;
use tool_turbo\local\profiler\system_info;
use tool_turbo\local\profiler\topology_detector;

/**
 * The five topology profiles with the detected evidence.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class topology_selector implements \renderable, \templatable {

    /**
     * Template data.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $detected = topology_detector::detect();
        $override = (string)get_config('tool_turbo', 'topology');
        $active = topology_detector::active_profile();
        $s = $detected['signals'];
        $max = max(1, max($detected['scores']));
        $profiles = [];
        foreach (topology_detector::PROFILES as $profile) {
            $profiles[] = [
                'id' => $profile,
                'name' => get_string('topology_' . $profile, 'tool_turbo'),
                'description' => get_string('topology_' . $profile . '_desc', 'tool_turbo'),
                'strategy' => get_string('topology_' . $profile . '_strategy', 'tool_turbo'),
                'detected' => $profile === $detected['profile'],
                'active' => $profile === $active,
                'match' => (int)round(100 * $detected['scores'][$profile] / $max),
            ];
        }
        $badges = [
            ['label' => get_string('hw_cores', 'tool_turbo'), 'value' => $s['cpucores'] ?? '?'],
            ['label' => get_string('hw_ram', 'tool_turbo'), 'value' => $s['rammb'] ? display_size($s['rammb'] * 1048576) : '?'],
            ['label' => 'APCu', 'value' => get_string($s['apcu'] ? 'yes' : 'no')],
            ['label' => 'Redis', 'value' => $s['redis'] ? get_string($s['redislocal'] ? 'local' : 'remote', 'tool_turbo')
                : get_string('no')],
            ['label' => get_string('hw_db', 'tool_turbo'), 'value' => get_string($s['dblocal'] ? 'local' : 'remote', 'tool_turbo')],
            ['label' => get_string('hw_sessions', 'tool_turbo'),
                'value' => \tool_turbo\local\profiler\cache_inventory::session_handler()],
            ['label' => 'dataroot', 'value' => (string)($s['datarootfs'] ?? '?')],
            ['label' => get_string('hw_container', 'tool_turbo'), 'value' => get_string($s['container'] ? 'yes' : 'no')],
        ];
        return [
            'profiles' => $profiles,
            'badges' => $badges,
            'evidence' => array_map(static fn($e) => ['text' => get_string($e, 'tool_turbo')], $detected['evidence']),
            'confidence' => $detected['confidence'],
            'auto' => $override === '',
            'detectedname' => get_string('topology_' . $detected['profile'], 'tool_turbo'),
            'actionurl' => (new \moodle_url('/admin/tool/turbo/action.php'))->out(false),
            'sesskey' => sesskey(),
            'canchange' => has_capability('tool/turbo:optimize', \context_system::instance()),
            'hostname' => system_info::hostname(),
        ];
    }
}
