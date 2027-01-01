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
 * Command Center actions. POST only, sesskey and capability checked per action.
 *
 * Heavy work (benchmarks, audits, warm-ups) is queued as ad hoc tasks and never runs in
 * the web request. Light configuration changes (cache mappings, rollbacks) run directly,
 * each through the snapshot manager.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../../config.php');

use core\output\notification;
use tool_turbo\local\remediation\snapshot_manager;

require_login(null, false);
if (optional_param('action', '', PARAM_ALPHA) === '') {
    // Somebody whose login had ended comes back here without the button that was pressed.
    redirect(new moodle_url('/admin/tool/turbo/index.php'));
}
require_sesskey();
$context = context_system::instance();
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/admin/tool/turbo/action.php'));

$action = required_param('action', PARAM_ALPHA);
$returnto = optional_param('returnto', '', PARAM_ALPHA);
$return = match ($returnto) {
    'muc', 'redis', 'media', 'database' => new moodle_url('/admin/tool/turbo/report.php', ['tab' => $returnto]),
    'topology' => new moodle_url('/admin/tool/turbo/index.php', ['view' => 'topology']),
    default => new moodle_url('/admin/tool/turbo/index.php'),
};

$message = '';
$type = notification::NOTIFY_SUCCESS;
try {
    switch ($action) {
        case 'benchmark':
        case 'audit':
            require_capability('tool/turbo:benchmark', $context);
            \tool_turbo\local\profiler\system_info::remember_runtime(0);
            $task = new \tool_turbo\task\run_benchmark();
            $task->set_custom_data(['engines' => $action === 'benchmark'
                ? ['benchmark'] : ['benchmark', 'sessions', 'database', 'bloat', 'redis']]);
            \core\task\manager::queue_adhoc_task($task, true);
            $message = get_string('queued', 'tool_turbo');
            $type = notification::NOTIFY_INFO;
            break;

        case 'warm':
            require_capability('tool/turbo:optimize', $context);
            \tool_turbo\task\warm_caches::queue(\tool_turbo\local\engine\cache_warmer::STAGES);
            $message = get_string('queued', 'tool_turbo');
            $type = notification::NOTIFY_INFO;
            break;

        case 'mucapply':
            require_capability('tool/turbo:optimize', $context);
            $result = \tool_turbo\local\engine\muc_optimizer::apply();
            $message = get_string('mucapplied', 'tool_turbo', (object)['applied' => $result['applied'],
                'failed' => count($result['failed'])]);
            $type = $result['failed'] ? notification::NOTIFY_WARNING : notification::NOTIFY_SUCCESS;
            break;

        case 'rollback':
            require_capability('tool/turbo:optimize', $context);
            $id = required_param('id', PARAM_INT);
            $missing = snapshot_manager::missing_stores([$id]);
            snapshot_manager::revert($id);
            $message = get_string('rolledback', 'tool_turbo');
            if ($missing) {
                $message .= ' ' . get_string('rolledbackmissing', 'tool_turbo', s(implode(', ', $missing)));
            }
            break;

        case 'rollbackbatch':
            require_capability('tool/turbo:optimize', $context);
            $batchid = required_param('batchid', PARAM_ALPHANUMEXT);
            $missing = snapshot_manager::missing_stores(
                $DB->get_fieldset_select('tool_turbo_snapshots', 'id', 'batchid = ?', [$batchid])
            );
            $count = snapshot_manager::revert_batch($batchid);
            $message = get_string('rolledbackbatch', 'tool_turbo', $count);
            if ($missing) {
                $message .= ' ' . get_string('rolledbackmissing', 'tool_turbo', s(implode(', ', $missing)));
            }
            $left = $DB->count_records('tool_turbo_snapshots', ['batchid' => $batchid, 'reverted' => 0]);
            if ($left) {
                $message .= ' ' . get_string('rolledbackbatchleft', 'tool_turbo', $left);
                $type = notification::NOTIFY_WARNING;
            }
            break;

        case 'mediarevert':
            require_capability('tool/turbo:optimize', $context);
            \tool_turbo\local\engine\media_optimizer::revert(required_param('id', PARAM_INT));
            $message = get_string('mediareverted', 'tool_turbo');
            break;

        case 'serializer':
            require_capability('tool/turbo:optimize', $context);
            \tool_turbo\local\engine\redis_guardian::optimise_serializer(required_param('store', PARAM_TEXT));
            $message = get_string('serializerapplied', 'tool_turbo');
            break;

        case 'redisrestore':
            require_capability('tool/turbo:optimize', $context);
            $restored = \tool_turbo\local\engine\redis_guardian::restore();
            $message = get_string('redisrestored', 'tool_turbo', count($restored));
            break;

        case 'settopology':
            require_capability('tool/turbo:optimize', $context);
            $profile = required_param('profile', PARAM_ALPHANUMEXT);
            if ($profile !== 'auto' && !in_array($profile, \tool_turbo\local\profiler\topology_detector::PROFILES, true)) {
                throw new moodle_exception('invalidparameter', 'debug');
            }
            $previous = (string)get_config('tool_turbo', 'topology');
            set_config('topology', $profile === 'auto' ? '' : $profile, 'tool_turbo');
            \tool_turbo\event\topology_changed::fire(null, ['from' => $previous ?: 'auto', 'to' => $profile]);
            cache::make('tool_turbo', 'status')->purge();
            $message = get_string('topologysaved', 'tool_turbo');
            break;

        case 'profileme':
            require_capability('tool/turbo:benchmark', $context);
            $on = !get_user_preferences('tool_turbo_profileme', 0);
            set_user_preference('tool_turbo_profileme', $on ? 1 : 0);
            \tool_turbo\event\profiling_toggled::fire(null, ['enabled' => $on]);
            $message = get_string($on ? 'profileme_on' : 'profileme_off', 'tool_turbo');
            break;

        default:
            throw new moodle_exception('invalidparameter', 'debug');
    }
} catch (moodle_exception $e) {
    $message = $e->getMessage();
    $type = notification::NOTIFY_ERROR;
}
redirect($return, $message, null, $type);
