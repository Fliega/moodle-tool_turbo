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
 * Scheduled tasks. Every task checks the load circuit breaker before each batch.
 *
 * @package    tool_turbo
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    // Notices purged caches (theme or JS revision changed) and queues a warm-up.
    ['classname' => '\tool_turbo\task\cold_cache_watch', 'blocking' => 0, 'minute' => '*/2', 'hour' => '*', 'day' => '*',
        'month' => '*', 'dayofweek' => '*'],
    // Arms and disarms Exam Shield windows on time.
    ['classname' => '\tool_turbo\task\exam_shield_watch', 'blocking' => 0, 'minute' => '*', 'hour' => '*', 'day' => '*',
        'month' => '*', 'dayofweek' => '*'],
    ['classname' => '\tool_turbo\task\redis_health_guard', 'blocking' => 0, 'minute' => '*/5', 'hour' => '*', 'day' => '*',
        'month' => '*', 'dayofweek' => '*'],
    ['classname' => '\tool_turbo\task\media_optimization', 'blocking' => 0, 'minute' => '*/15', 'hour' => '*', 'day' => '*',
        'month' => '*', 'dayofweek' => '*'],
    // Runs every hour but only does work inside a quiet window.
    ['classname' => '\tool_turbo\task\adaptive_maintenance', 'blocking' => 0, 'minute' => 'R', 'hour' => '*', 'day' => '*',
        'month' => '*', 'dayofweek' => '*'],
    ['classname' => '\tool_turbo\task\traffic_learner', 'blocking' => 0, 'minute' => 'R', 'hour' => '1', 'day' => '*',
        'month' => '*', 'dayofweek' => '*'],
];
