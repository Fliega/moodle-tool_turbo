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
 * Hardware, cache, database and Redis micro benchmark.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params(
    ['format' => 'table', 'store' => false, 'help' => false],
    ['f' => 'format', 's' => 'store', 'h' => 'help']
);
if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognised)));
}
if ($options['help']) {
    echo "Runs the Turbo micro benchmarks on this node.

Options:
  -f, --format=table|json  Output format (default table)
  -s, --store              Save the result to the benchmark history and update the speed score
  -h, --help               Print this help

Example:
  sudo -u www-data php admin/tool/turbo/cli/benchmark.php --format=json --store
";
    exit(0);
}

$detected = \tool_turbo\local\profiler\topology_detector::detect();
if ($options['store']) {
    $row = \tool_turbo\local\profiler\hardware_benchmarker::run_and_store();
    $raw = json_decode($row->details, true)['raw'];
    $score = (int)$row->score;
} else {
    $raw = \tool_turbo\local\profiler\hardware_benchmarker::run();
    $score = \tool_turbo\local\score\speed_score::calculate($raw)['total'];
}
$result = $raw + ['detectedprofile' => $detected['profile'], 'confidence' => $detected['confidence'],
    'activeprofile' => \tool_turbo\local\profiler\topology_detector::active_profile(), 'score' => $score];

if ($options['format'] === 'json') {
    echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
    exit(0);
}
foreach ($result as $key => $value) {
    printf("%-18s %s\n", $key, is_scalar($value) ? (string)$value : json_encode($value));
}
