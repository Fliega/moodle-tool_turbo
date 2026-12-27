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

namespace tool_turbo\local;

use PHPUnit\Framework\Attributes\CoversClass;
use tool_turbo\local\profiler\system_info;
use tool_turbo\local\profiler\topology_detector;
use tool_turbo\local\score\speed_score;

#[CoversClass(speed_score::class)]
/**
 * Tests for the speed score.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\score\speed_score
 * @covers     \tool_turbo\local\profiler\system_info
 * @covers     \tool_turbo\output\dashboard
 */
final class speed_score_test extends \advanced_testcase {
    /**
     * Facts of a well-tuned site.
     *
     * @return array
     */
    private function good_facts(): array {
        return [
            'opcache' => ['enabled' => true, 'hitrate' => 99.2, 'maxfiles' => 32531, 'memorymb' => 256, 'validate' => false],
            'apcu' => true, 'redis' => true, 'profile' => topology_detector::STANDALONE_AIO, 'mucpending' => 0,
            'missingindexes' => 0, 'cachejs' => true, 'themedesigner' => false, 'lazy' => true,
            'mediacandidates' => 0, 'mediadone' => 0,
            'ini' => ['realpath' => 4194304, 'maxinputvars' => 5000],
        ];
    }

    /**
     * A well-tuned site scores 100 with no advice.
     */
    public function test_perfect_site(): void {
        $this->resetAfterTest();
        $score = speed_score::calculate(['dblatencyus' => 180], $this->good_facts());
        $this->assertSame(100, $score['total']);
        $this->assertSame([], $score['advice']);
        $this->assertSame(array_sum(speed_score::WEIGHTS), 100);
    }

    /**
     * Problems lower the score and produce advice, most severe first, with existing strings.
     */
    public function test_problems_produce_sorted_advice(): void {
        $this->resetAfterTest();
        $facts = $this->good_facts();
        $facts['opcache']['enabled'] = false;
        $facts['lazy'] = false;
        $facts['mediacandidates'] = 30;
        $facts['mediadone'] = 10;
        $facts['missingindexes'] = null;
        $score = speed_score::calculate(['dblatencyus' => 2500], $facts);

        $this->assertLessThan(70, $score['total']);
        $this->assertSame('error', $score['advice'][0]['severity']);
        $order = ['error' => 0, 'warning' => 1, 'info' => 2];
        $previous = 0;
        foreach ($score['advice'] as $item) {
            $this->assertGreaterThanOrEqual($previous, $order[$item['severity']]);
            $previous = $order[$item['severity']];
        }
        $this->assertSame(4, $score['categories']['media']);
        foreach ($score['categories'] as $category => $points) {
            $this->assertLessThanOrEqual(speed_score::WEIGHTS[$category], $points);
        }
    }

    /**
     * Shared hosting is not penalised for lacking APCu or Redis it cannot have.
     */
    public function test_shared_low_without_memcache(): void {
        $this->resetAfterTest();
        $facts = array_merge($this->good_facts(), ['apcu' => false, 'redis' => false]);
        $facts['profile'] = topology_detector::SHARED_LOW;
        $this->assertSame(100, speed_score::calculate(['dblatencyus' => 180], $facts)['total']);
        $facts['profile'] = topology_detector::CLUSTER_LB;
        $this->assertSame(93, speed_score::calculate(['dblatencyus' => 180], $facts)['total']);
    }

    /**
     * Cron judges the PHP settings of the web server, not its own, and says so when it does not know them.
     */
    public function test_settings_of_the_web_server(): void {
        $this->resetAfterTest();
        $this->assertNull(system_info::web_runtime(true));
        $score = speed_score::calculate(['dblatencyus' => 180], ['opcache' => null, 'apcu' => false, 'redis' => false,
            'ini' => ['realpath' => 0, 'maxinputvars' => 0]] + $this->good_facts());
        $this->assertSame(['advice_webunknown'], array_column($score['advice'], 'string'));
        $this->assertTrue(get_string_manager()->string_exists('advice_webunknown', 'tool_turbo'));

        findings::store('runtime', ['opcache' => ['enabled' => true, 'hitrate' => 99.2, 'maxfiles' => 32531, 'memorymb' => 256,
            'freemb' => 200, 'validate' => false], 'apcu' => true, 'realpath' => 4194304, 'maxinputvars' => 5000]);
        $facts = speed_score::facts();
        $this->assertSame([true, true, 5000], [$facts['opcache']['enabled'], $facts['apcu'], $facts['ini']['maxinputvars']]);
        system_info::remember_runtime();
        $this->assertTrue(system_info::web_runtime(true)['opcache']['enabled']);
        $checks = array_column(\tool_turbo\local\engine\exam_shield::headroom()['checks'], null, 'name');
        $this->assertSame([true, '200 MB'], [$checks['headroom_opcache']['ok'], $checks['headroom_opcache']['value']]);
    }

    /**
     * A Redis server that does not answer is shown as lost, not as 0 % used.
     */
    public function test_lost_redis_on_the_command_center(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/admin/tool/turbo/index.php');
        findings::store('redis', ['status' => [['label' => 'exams', 'reachable' => false, 'usedpercent' => 0]]]);
        $data = (new \tool_turbo\output\dashboard())->export_for_template($PAGE->get_renderer('core'));
        $engine = array_column($data['engines'], null, 'key')['redis'];
        $this->assertTrue($engine['isbad']);
        $this->assertSame('exams: unreachable', $engine['statetext']);
    }
}
