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

/**
 * Turbo Command Center.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$view = optional_param('view', 'dashboard', PARAM_ALPHA);

admin_externalpage_setup('tool_turbo_dashboard');
$context = context_system::instance();
require_capability('tool/turbo:view', $context);

$PAGE->requires->js_call_amd('tool_turbo/dashboard', 'init', ['[data-region="tturbo-root"]']);

\tool_turbo\local\profiler\system_info::remember_runtime();
\tool_turbo\event\dashboard_viewed::fire(null, ['view' => $view === 'topology' ? 'topology' : 'commandcenter']);
echo $OUTPUT->header();
if ($view === 'topology') {
    $PAGE->navbar->add(get_string('topologyselector', 'tool_turbo'));
    echo $OUTPUT->heading(get_string('topologyselector', 'tool_turbo'));
    echo $OUTPUT->render_from_template(
        'tool_turbo/topology_selector',
        (new \tool_turbo\output\topology_selector())->export_for_template($OUTPUT)
    );
} else {
    echo $OUTPUT->render_from_template(
        'tool_turbo/dashboard',
        (new \tool_turbo\output\dashboard())->export_for_template($OUTPUT)
    );
}
echo $OUTPUT->footer();
