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
 * Runs an optimisation pass from the command line.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_turbo\local\engine\orchestrator;
use tool_turbo\local\profiler\topology_detector;

[$options, $unrecognised] = cli_get_params(
    ['engines' => implode(',', orchestrator::ENGINES), 'profile' => '', 'dry-run' => false, 'apply-muc' => false,
        'json' => false, 'help' => false],
    ['e' => 'engines', 'p' => 'profile', 'n' => 'dry-run', 'h' => 'help']
);
if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognised)));
}
if ($options['help']) {
    echo "Runs Turbo engines on this node.

Options:
  -e, --engines=LIST   Comma separated subset of: " . implode(',', orchestrator::ENGINES) . "
  -p, --profile=ID     Save a topology profile first: auto, " . implode(', ', topology_detector::PROFILES) . "
  -n, --dry-run        Audits and plans only, nothing is changed
      --apply-muc      Apply the cache store plan even when automatic MUC routing is off
      --json           JSON output
  -h, --help           Print this help

Every change is recorded and can be undone in the Command Center.

Example:
  php admin/tool/turbo/cli/optimize.php --profile=cluster_lb --engines=muc,warm --apply-muc
";
    exit(0);
}

$engines = array_filter(array_map('trim', explode(',', (string)$options['engines'])));
if (!$engines || array_diff($engines, orchestrator::ENGINES)) {
    cli_error('Unknown engine in --engines. Known: ' . implode(',', orchestrator::ENGINES));
}
$dryrun = (bool)$options['dry-run'];
if ($options['profile'] !== '') {
    $profile = (string)$options['profile'];
    if ($profile !== 'auto' && !in_array($profile, topology_detector::PROFILES, true)) {
        cli_error('Unknown profile ' . $profile);
    }
    if ($dryrun) {
        // The plan is made for this profile, the setting stays as it is.
        $topology = (string)get_config('tool_turbo', 'topology');
        core_shutdown_manager::register_function(static function () use ($topology) {
            set_config('topology', $topology, 'tool_turbo');
            \cache::make('tool_turbo', 'status')->purge();
        });
    }
    set_config('topology', $profile === 'auto' ? '' : $profile, 'tool_turbo');
    \cache::make('tool_turbo', 'status')->purge();
}
$results = [];
if (in_array('muc', $engines, true) && !$options['json'] && \tool_turbo\local\engine\muc_optimizer::plan()['oneserver']) {
    mtrace(get_string('muconeserver', 'tool_turbo') . ' --profile=cluster_lb');
}
if ($options['apply-muc'] && !$dryrun && in_array('muc', $engines, true)) {
    $results['muc'] = \tool_turbo\local\engine\muc_optimizer::apply();
    $engines = array_diff($engines, ['muc']);
}
$results += orchestrator::run($engines, $dryrun, static function (string $engine, $result) use ($options) {
    if (!$options['json']) {
        $status = is_array($result) && isset($result['status']) && is_string($result['status']) ? $result['status'] : 'done';
        mtrace(sprintf('%-11s %s', $engine, $status));
    }
});
if ($options['json']) {
    echo json_encode($results, JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
}
