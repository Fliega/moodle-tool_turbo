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
 * Runs the engines in a safe order for one optimisation pass.
 *
 * Used by cli/optimize.php and the maintenance task. Read-only audits run first, then
 * changes, each only when its engine is enabled and the governor allows it. Every engine
 * reports separately, so a failing engine never stops the others.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class orchestrator {
    /** @var string[] Engines in execution order. */
    public const ENGINES = ['benchmark', 'sessions', 'database', 'bloat', 'redis', 'muc', 'warm', 'media', 'dbmaintain', 'prune'];

    /**
     * Runs a pass.
     *
     * @param string[] $engines Subset of self::ENGINES.
     * @param bool $dryrun Audits only, no changes.
     * @param callable|null $progress Receives (engine, result).
     * @return array<string, mixed>
     */
    public static function run(array $engines = self::ENGINES, bool $dryrun = false, ?callable $progress = null): array {
        $results = [];
        foreach (array_intersect(self::ENGINES, $engines) as $engine) {
            if (
                !$dryrun && in_array($engine, ['muc', 'warm', 'media', 'dbmaintain', 'prune'], true)
                    && task_governor::should_pause()
            ) {
                $results[$engine] = ['status' => 'paused'];
                continue;
            }
            try {
                $results[$engine] = match ($engine) {
                    'benchmark' => (array)\tool_turbo\local\profiler\hardware_benchmarker::run_and_store(),
                    'sessions' => session_lock_advisor::audit(),
                    'database' => db_tuner::audit(),
                    'bloat' => bloat_cleaner::audit(),
                    'redis' => $dryrun ? ['status' => redis_guardian::status()] : redis_guardian::guard(),
                    'muc' => $dryrun ? muc_optimizer::plan() : (get_config('tool_turbo', 'mucauto')
                        ? muc_optimizer::apply() : ['status' => 'disabled']),
                    'warm' => $dryrun ? ['ready' => cache_warmer::is_ready()] : cache_warmer::warm(),
                    'media' => $dryrun || !get_config('tool_turbo', 'media')
                        ? ['pending' => media_optimizer::count_candidates()] : media_optimizer::run(),
                    'dbmaintain' => $dryrun || !get_config('tool_turbo', 'dbanalyze')
                        ? ['status' => 'skipped'] : db_tuner::maintain(),
                    'prune' => $dryrun ? ['status' => 'skipped'] : bloat_cleaner::prune(),
                };
            } catch (\Throwable $e) {
                $results[$engine] = ['status' => 'error', 'message' => $e->getMessage()];
            }
            if ($progress) {
                $progress($engine, $results[$engine]);
            }
        }
        return $results;
    }
}
