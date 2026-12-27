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
 * Warms this node's caches. Use at boot, after deployments, or as a container readiness probe.
 *
 * With --readiness the script warms the node when needed and exits 0 once it is warm for
 * the current theme and JavaScript revisions, 1 otherwise. A readiness probe that runs it
 * keeps a new container out of the load balancer until the first users would hit warm
 * caches instead of compiling SCSS themselves.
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
    ['readiness' => false, 'check' => false, 'stages' => implode(',', \tool_turbo\local\engine\cache_warmer::STAGES),
        'baseurl' => '', 'quiet' => false, 'help' => false],
    ['r' => 'readiness', 'c' => 'check', 'q' => 'quiet', 'h' => 'help']
);
if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognised)));
}
if ($options['help']) {
    echo "Warms Moodle caches on this node before it takes traffic.

Options:
  -r, --readiness        Warm when needed, then exit 0 if the node is warm, 1 if not
  -c, --check            Only report readiness, do not warm (exit 0 warm, 1 cold)
      --stages=LIST      Comma separated: theme,js,strings,modinfo (default all)
      --baseurl=URL      Address of this node's own web server for the JS stage,
                         e.g. http://127.0.0.1 behind a load balancer (default wwwroot)
  -q, --quiet            No output
  -h, --help             Print this help

Examples:
  # systemd ExecStartPost or Docker entrypoint
  php admin/tool/turbo/cli/warm_node.php --readiness --baseurl=http://127.0.0.1
  # Kubernetes readinessProbe (exec)
  php admin/tool/turbo/cli/warm_node.php --check
";
    exit(0);
}

$warmer = \tool_turbo\local\engine\cache_warmer::class;
if ($options['check']) {
    $ready = $warmer::is_ready();
    if (!$options['quiet']) {
        mtrace($ready ? 'ready' : 'cold (' . $warmer::revision_key() . ')');
    }
    exit($ready ? 0 : 1);
}
if ($options['readiness'] && $warmer::is_ready()) {
    if (!$options['quiet']) {
        mtrace('ready');
    }
    exit(0);
}

$baseurl = trim((string)$options['baseurl']);
if ($baseurl !== '' && !preg_match('#^https?://[a-z0-9.\-\[\]:]+(/.*)?$#i', $baseurl)) {
    cli_error('Invalid --baseurl');
}
$stages = array_filter(array_map('trim', explode(',', (string)$options['stages'])));
if (!$stages || array_diff($stages, $warmer::STAGES)) {
    cli_error('Unknown stage in --stages. Known: ' . implode(',', $warmer::STAGES));
}
$result = $warmer::warm($stages, $baseurl ?: null, static function (string $stage, array $r) use ($options) {
    if (!$options['quiet']) {
        mtrace(sprintf('%-8s %-6s %6.2fs  %s', $stage, $r['ok'] ? 'ok' : 'FAILED', $r['seconds'], (string)$r['detail']));
    }
});
if (!$options['quiet']) {
    mtrace(($result['ready'] ? 'ready' : 'not ready') . ' after ' . $result['seconds'] . ' s');
}
exit($result['ready'] ? 0 : 1);
