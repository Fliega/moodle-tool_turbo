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
use PHPUnit\Framework\Attributes\DataProvider;
use tool_turbo\local\profiler\topology_detector;

#[CoversClass(topology_detector::class)]
/**
 * Tests for the topology classification.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\profiler\topology_detector
 */
final class topology_detector_test extends \advanced_testcase {
    /**
     * Signals of a typical deployment of each profile.
     *
     * @return array
     */
    public static function deployments(): array {
        $base = ['container' => false, 'cpucores' => 4, 'rammb' => 8192, 'apcu' => true, 'redis' => true,
            'redislocal' => false, 'redissessions' => false, 'dblocal' => true, 'datarootfs' => 'ext4',
            'datarootnetwork' => false, 'localcacheseparate' => false, 'memorylimitmb' => 512];
        return [
            'shared hosting' => [array_merge($base, ['cpucores' => 1, 'rammb' => 1024, 'apcu' => false, 'redis' => false]),
                topology_detector::SHARED_LOW],
            'all in one' => [array_merge($base, ['redislocal' => true]), topology_detector::STANDALONE_AIO],
            'external database' => [array_merge($base, ['dblocal' => false, 'redis' => false]),
                topology_detector::STANDALONE_EXTDB],
            'cluster' => [array_merge($base, ['dblocal' => false, 'datarootfs' => 'nfs4', 'datarootnetwork' => true,
                'redissessions' => true, 'localcacheseparate' => true]), topology_detector::CLUSTER_LB],
            'cluster without Redis sessions' => [array_merge($base, ['dblocal' => false, 'datarootfs' => 'nfs4',
                'datarootnetwork' => true]), topology_detector::CLUSTER_LB],
            'kubernetes' => [array_merge($base, ['container' => true, 'dblocal' => false, 'datarootnetwork' => true,
                'redissessions' => true]), topology_detector::CLOUD_AUTOSCALE],
        ];
    }

    /**
     * Each typical deployment is classified as its profile, with evidence and sane confidence.
     *
     * @param array $signals
     * @param string $expected
     */
    #[DataProvider('deployments')]
    public function test_classify(array $signals, string $expected): void {
        $result = topology_detector::classify($signals);
        $this->assertSame($expected, $result['profile']);
        $this->assertGreaterThanOrEqual(50, $result['confidence']);
        $this->assertLessThanOrEqual(95, $result['confidence']);
        $this->assertNotEmpty($result['evidence']);
        $this->assertCount(5, $result['scores']);
        foreach ($result['evidence'] as $key) {
            $this->assertTrue(get_string_manager()->string_exists($key, 'tool_turbo'), $key);
        }
    }

    /**
     * An admin override wins over detection; detection on this node returns a known profile.
     */
    public function test_active_profile(): void {
        $this->resetAfterTest();
        $this->assertContains(topology_detector::active_profile(), topology_detector::PROFILES);
        set_config('topology', topology_detector::CLUSTER_LB, 'tool_turbo');
        $this->assertSame(topology_detector::CLUSTER_LB, topology_detector::active_profile());
        set_config('topology', 'nonsense', 'tool_turbo');
        $this->assertContains(topology_detector::active_profile(), topology_detector::PROFILES);
    }
}
