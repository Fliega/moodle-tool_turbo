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
use tool_turbo\local\engine\muc_optimizer;
use tool_turbo\local\engine\redis_guardian;
use tool_turbo\local\profiler\cache_inventory;
use tool_turbo\local\profiler\topology_detector;
use tool_turbo\local\remediation\snapshot_manager;

#[CoversClass(redis_client::class)]
#[CoversClass(muc_optimizer::class)]
#[CoversClass(redis_guardian::class)]
#[CoversClass(cache_inventory::class)]
#[CoversClass(snapshot_manager::class)]
/**
 * Tests for everything that reads or changes the configured cache stores.
 *
 * @package    tool_turbo
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_turbo\local\redis_client
 * @covers     \tool_turbo\local\engine\muc_optimizer
 * @covers     \tool_turbo\local\engine\redis_guardian
 * @covers     \tool_turbo\local\profiler\cache_inventory
 * @covers     \tool_turbo\local\remediation\snapshot_manager
 */
final class cache_stores_test extends \advanced_testcase {
    /**
     * Starts with the default cache configuration. The reset after each test removes the stores again.
     */
    protected function setUp(): void {
        global $CFG;
        require_once($CFG->dirroot . '/cache/tests/fixtures/lib.php');
        parent::setUp();
        $this->resetAfterTest();
        \core_cache\factory::reset();
        \cache_config_testing::create_default_configuration();
    }

    /**
     * Adds a store, or skips the test when its PHP extension is missing.
     *
     * @param string $name
     * @param string $plugin
     * @param array $configuration
     */
    private function add_store(string $name, string $plugin, array $configuration = []): void {
        global $CFG;
        require_once($CFG->dirroot . '/cache/stores/' . $plugin . '/lib.php');
        if (!('cachestore_' . $plugin)::are_requirements_met()) {
            $this->markTestSkipped('The PHP extension for ' . $plugin . ' is not available.');
        }
        $writer = \core_cache\config_writer::instance();
        // Adding a store connects to its server, changing it does not.
        $writer->add_store_instance($name, $plugin);
        $writer->edit_store_instance($name, $plugin, $configuration);
    }

    /**
     * Endpoints and the address used for the connection.
     *
     * @return array[]
     */
    public static function address_provider(): array {
        return [
            'plain' => [['server' => 'redis.example.org:6380', 'tls' => false], ['redis.example.org', 6380]],
            'plain, default port' => [['server' => 'redis.example.org'], ['redis.example.org', 6379]],
            'socket' => [['server' => 'unix:///run/redis.sock', 'tls' => false], ['/run/redis.sock', 0]],
            'encrypted' => [['server' => 'redis.example.org:6380', 'tls' => true], ['tls://redis.example.org', 6380]],
            'encrypted, default port' => [['server' => 'redis.example.org', 'tls' => true], ['tls://redis.example.org', 6379]],
            'encrypted, scheme given' => [['server' => 'tls://redis.example.org:6380', 'tls' => true],
                ['tls://redis.example.org', 6380]],
        ];
    }

    /**
     * Encrypted endpoints are only contacted over TLS.
     *
     * @dataProvider address_provider
     * @param array $endpoint
     * @param array $expected Host and port.
     */
    #[DataProvider('address_provider')]
    public function test_address(array $endpoint, array $expected): void {
        $this->assertSame($expected, redis_client::address($endpoint));
    }

    /**
     * The encryption settings of the session handler are part of its endpoint.
     */
    public function test_session_endpoint(): void {
        global $CFG;
        $CFG->session_handler_class = '\core\session\redis';
        $CFG->session_redis_host = 'sessions.example.org';
        $CFG->session_redis_port = 6380;
        $sessions = static fn() => array_column(cache_inventory::redis_endpoints(), null, 'label')['sessions'];
        $this->assertFalse($sessions()['tls']);

        $CFG->session_redis_encrypt = ['cafile' => '/etc/ssl/redis.crt'];
        $this->assertTrue($sessions()['tls']);
        $this->assertSame(['cafile' => '/etc/ssl/redis.crt'], $sessions()['context']);
        $this->assertSame(['tls://sessions.example.org', 6380], redis_client::address($sessions()));
    }

    /**
     * The encryption settings of a cache store are part of its endpoint.
     */
    public function test_store_endpoints(): void {
        $this->add_store('plain', 'redis', ['server' => 'one.example.org']);
        $this->add_store('encrypted', 'redis', ['server' => 'two.example.org', 'encryption' => 1]);
        $this->add_store('verified', 'redis', ['server' => 'three.example.org', 'encryption' => 1,
            'cafile' => '/etc/ssl/redis.crt']);
        $endpoints = array_column(cache_inventory::redis_endpoints(), null, 'label');
        // The reset after a test empties every store, and these servers do not exist.
        foreach (['plain', 'encrypted', 'verified'] as $name) {
            \core_cache\config_writer::instance()->edit_store_instance($name, 'redis', []);
        }
        $this->assertFalse($endpoints['plain']['tls']);
        $this->assertTrue($endpoints['encrypted']['tls']);
        $this->assertSame(['verify_peer' => false, 'verify_peer_name' => false], $endpoints['encrypted']['context']);
        $this->assertSame(['tls://two.example.org', 6379], redis_client::address($endpoints['encrypted']));
        $this->assertSame(['cafile' => '/etc/ssl/redis.crt'], $endpoints['verified']['context']);
    }

    /**
     * Definitions, topology and the store they belong to when both kinds of store exist.
     *
     * @return array[]
     */
    public static function target_store_provider(): array {
        $local = ['canuselocalstore' => true];
        return [
            'local copy allowed, cluster' => ['local', $local, topology_detector::CLUSTER_LB, ['a'], ['r'], 'a'],
            'local copy allowed, one node' => ['local', $local, topology_detector::STANDALONE_AIO, ['a'], ['r'], 'a'],
            'no local copy, cluster' => ['local', [], topology_detector::CLUSTER_LB, ['a'], ['r'], null],
            'no local copy, one node' => ['local', [], topology_detector::STANDALONE_AIO, ['a'], ['r'], 'r'],
            'no local copy, only APCu' => ['local', [], topology_detector::STANDALONE_AIO, ['a'], [], null],
            'shared' => ['shared', [], topology_detector::CLUSTER_LB, ['a'], ['r'], 'r'],
            'shared, only APCu' => ['shared', [], topology_detector::STANDALONE_AIO, ['a'], [], null],
        ];
    }

    /**
     * APCu is only used where core allows a separate copy per node.
     *
     * @dataProvider target_store_provider
     * @param string $tier
     * @param array $definition
     * @param string $profile
     * @param string[] $apcu
     * @param string[] $redis
     * @param string|null $expected
     */
    #[DataProvider('target_store_provider')]
    public function test_target_store(
        string $tier,
        array $definition,
        string $profile,
        array $apcu,
        array $redis,
        ?string $expected
    ): void {
        $this->assertSame($expected, muc_optimizer::target_store($tier, $definition, $profile, $apcu, $redis));
    }

    /**
     * A second store that could hold a cache is offered for it. A server that does not answer is not.
     */
    public function test_store_suitable(): void {
        $this->add_store('second', 'file');
        $this->add_store('silent', 'redis', ['server' => '127.0.0.1:1']);
        \core_cache\factory::reset();
        $definition = \core_cache\config::instance()->get_definitions()['core/coursemodinfo'];
        $this->assertTrue(muc_optimizer::store_suitable('core/coursemodinfo', $definition, 'second'));
        $this->assertFalse(muc_optimizer::store_suitable('core/coursemodinfo', $definition, 'silent'));
        $this->assertFalse(muc_optimizer::store_suitable('core/coursemodinfo', $definition, 'unknown'));
        $this->resetDebugging();
        \core_cache\config_writer::instance()->edit_store_instance('silent', 'redis', []);
    }

    /**
     * Applying the plan moves the caches, and undoing it moves them back.
     */
    public function test_apply_and_undo(): void {
        $this->add_store('testapcu', 'apcu');
        \core_cache\factory::reset();
        $before = cache_inventory::definition_mappings();
        $plan = muc_optimizer::plan(topology_detector::STANDALONE_AIO);
        $this->assertContains('core/string', array_column($plan['changes'], 'definition'));
        // This cache can only be opened with the kind of database.
        $plan['changes'][] = ['definition' => 'core/databasemeta', 'to' => ['testapcu']];
        $result = muc_optimizer::apply($plan);
        $this->assertSame([count($plan['changes']), []], [$result['applied'], $result['failed']]);
        $this->assertSame(['testapcu'], cache_inventory::definition_mappings()['core/string']);
        $this->assertSame([], muc_optimizer::plan(topology_detector::STANDALONE_AIO)['changes']);
        $this->assertSame($result['applied'], snapshot_manager::revert_batch($result['batchid']));
        $this->assertSame($before, cache_inventory::definition_mappings());
    }

    /**
     * The plan keeps settings and capabilities out of APCu.
     */
    public function test_plan_with_apcu(): void {
        $this->add_store('testapcu', 'apcu');
        $definitions = \core_cache\config::instance()->get_definitions();
        foreach ([topology_detector::CLUSTER_LB, topology_detector::STANDALONE_AIO] as $profile) {
            $changes = array_column(muc_optimizer::plan($profile)['changes'], 'to', 'definition');
            $this->assertArrayNotHasKey('core/config', $changes);
            $this->assertArrayNotHasKey('core/capabilities', $changes);
            $this->assertArrayNotHasKey('core/roledefs', $changes);
            foreach ($changes as $id => $stores) {
                if (in_array('testapcu', $stores, true)) {
                    $this->assertNotEmpty($definitions[$id]['canuselocalstore'], $id);
                }
            }
        }
    }

    /**
     * Addresses that mean another server on each web node, or one server for all.
     *
     * @return array[]
     */
    public static function own_server_provider(): array {
        return [['127.0.0.1', true], ['127.0.0.1:6379', true], ['127.0.1.1:6379', true], ['localhost:6379', true],
            ['LOCALHOST', true], ['tls://localhost:6379', true], ['/run/redis.sock', true], ['unix:///run/redis.sock', true],
            ['[::1]:6379', true], ['::1', true], ["10.0.0.5:7000\nlocalhost:7001", true], ['', true],
            ['10.0.0.5:6379', false], ['redis.example.org', false], ['localhost.example.org:6379', false],
            ["10.0.0.5:7000\n10.0.0.6:7000", false], [strtolower((string)gethostname()) . ':6379', false]];
    }

    /**
     * Each web server has its own localhost. The name of a server means the same one everywhere.
     *
     * @dataProvider own_server_provider
     * @param string $address
     * @param bool $expected
     */
    #[DataProvider('own_server_provider')]
    public function test_own_server(string $address, bool $expected): void {
        $this->assertSame($expected, \tool_turbo\local\profiler\system_info::is_loopback($address));
    }

    /**
     * On several web servers, a Redis on localhost would hold other roles and settings on each of them.
     */
    public function test_no_local_redis_on_a_cluster(): void {
        $this->add_store('near', 'redis', ['server' => '127.0.0.1:1']);
        \core_cache\factory::reset();
        $plans = array_map(muc_optimizer::plan(...), [topology_detector::CLUSTER_LB, topology_detector::CLOUD_AUTOSCALE]);
        $this->resetDebugging();
        \core_cache\config_writer::instance()->edit_store_instance('near', 'redis', []);
        foreach ($plans as $plan) {
            $reasons = array_column($plan['skipped'], 'reason', 'definition');
            $this->assertSame('skip_localredis', $reasons['core/roledefs'] ?? null);
            $this->assertSame('skip_localredis', $reasons['core/coursemodinfo'] ?? null);
            $this->assertSame([], $plan['changes']);
            $this->assertFalse($plan['oneserver']);
        }
    }

    /**
     * A cache that somebody has already put into a store of the right kind stays there.
     */
    public function test_plan_keeps_chosen_stores(): void {
        $this->add_store('first', 'apcu');
        $this->add_store('second', 'apcu', ['prefix' => 'b']);
        $this->add_store('files', 'file');
        $writer = \core_cache\config_writer::instance();
        $writer->set_definition_mappings('core/string', ['files', 'second']);
        $writer->set_definition_mappings('core/langmenu', ['files']);
        \core_cache\factory::reset();
        $plan = muc_optimizer::plan(topology_detector::STANDALONE_AIO);
        $changes = array_column($plan['changes'], 'to', 'definition');
        $this->assertArrayNotHasKey('core/string', $changes);
        $this->assertSame('files, second', array_column($plan['unchanged'], 'store', 'definition')['core/string']);
        $this->assertSame(['first'], $changes['core/langmenu'] ?? null);
    }

    /**
     * An undo works without a store that was deleted meanwhile, and says which one it was.
     */
    public function test_undo_without_old_store(): void {
        $this->add_store('old', 'file');
        $this->add_store('kept', 'file');
        $this->add_store('new', 'file');
        $writer = \core_cache\config_writer::instance();
        $writer->set_definition_mappings('core/string', ['old', 'kept']);
        $writer->set_definition_mappings('core/langmenu', ['old']);
        $batch = snapshot_manager::new_batch();
        $string = snapshot_manager::apply('muc_mapping', 'core/string', ['new'], 'muc_optimizer', $batch);
        $menu = snapshot_manager::apply('muc_mapping', 'core/langmenu', ['new'], 'muc_optimizer', $batch);
        \core_cache\config_writer::instance()->delete_store_instance('old');
        $this->assertSame(['old'], snapshot_manager::missing_stores([$string, $menu]));
        $this->assertSame(2, snapshot_manager::revert_batch($batch));
        $this->assertDebuggingNotCalled();
        $mappings = cache_inventory::definition_mappings();
        $this->assertSame(['kept'], $mappings['core/string']);
        $this->assertArrayNotHasKey('core/langmenu', $mappings);
        $this->assertSame([], snapshot_manager::missing_stores([$string, $menu]));
    }

    /**
     * A change that was made stays on record when emptying the cache fails afterwards.
     */
    public function test_failed_purge_keeps_record(): void {
        global $DB;
        $this->add_store('new', 'file');
        // A cache that asks for an identifier which Turbo does not know cannot be opened.
        $config = \cache_config_testing::instance();
        $config->phpunit_add_definition('phpunit/turbo', ['mode' => \cache_store::MODE_APPLICATION, 'component' => 'phpunit',
            'area' => 'turbo', 'requireidentifiers' => ['unknown']]);
        $result = muc_optimizer::apply(['changes' => [['definition' => 'phpunit/turbo', 'to' => ['new']]]]);
        $this->assertCount(1, $result['failed']);
        $this->assertSame(['new'], cache_inventory::definition_mappings()['phpunit/turbo']);
        $change = $DB->get_record('tool_turbo_snapshots', ['target' => 'phpunit/turbo', 'reverted' => 0], '*', MUST_EXIST);
        // The same when it is undone: the old store is back, so the change does not stay in the list.
        snapshot_manager::revert((int)$change->id);
        $this->assertNotSame(['new'], cache_inventory::definition_mappings()['phpunit/turbo'] ?? []);
        $this->assertSame('1', $DB->get_field('tool_turbo_snapshots', 'reverted', ['id' => $change->id]));
        // A change that was refused is not on record.
        $result = muc_optimizer::apply(['changes' => [['definition' => 'core/string', 'to' => ['missing']]]]);
        $this->assertCount(1, $result['failed']);
        $this->assertFalse($DB->record_exists('tool_turbo_snapshots', ['target' => 'core/string']));
    }

    /**
     * Caches do not return to a Redis that does not answer, and the calm hour starts again.
     */
    public function test_silent_redis_is_not_calm(): void {
        global $DB;
        $this->add_store('silent', 'redis', ['server' => '127.0.0.1:1']);
        $DB->insert_record('tool_turbo_snapshots', (object)['actiontype' => 'muc_mapping', 'target' => 'core/questiondata',
            'source' => 'redis_guardian', 'batchid' => 'b1', 'previousstate' => '["silent"]', 'newstate' => '[]', 'userid' => 0,
            'reverted' => 0, 'timereverted' => 0, 'timecreated' => time() - DAYSECS]);
        set_config('redisautorestore', 1, 'tool_turbo');
        set_config('redicalmsince', time() - 2 * HOURSECS, 'tool_turbo');
        $result = redis_guardian::guard();
        $this->resetDebugging();
        \core_cache\config_writer::instance()->edit_store_instance('silent', 'redis', []);
        $this->assertSame([], $result['restored']);
        $this->assertArrayNotHasKey('core/questiondata', cache_inventory::definition_mappings());
        $this->assertEquals(0, get_config('tool_turbo', 'redicalmsince'));
    }

    /**
     * A store change records only the changed settings, and undoing it keeps a password changed in between.
     */
    public function test_store_snapshot_without_password(): void {
        global $DB;
        // The file store needs no extension; the snapshot code is the same for every store.
        $this->add_store('teststore', 'file', ['password' => 'first-secret', 'serializer' => 1]);
        $id = snapshot_manager::apply('store_config', 'teststore', ['serializer' => 2, 'compressor' => 2,
            'password' => 'first-secret'], 'redis_guardian', snapshot_manager::new_batch());
        $row = $DB->get_record('tool_turbo_snapshots', ['id' => $id], '*', MUST_EXIST);
        $this->assertStringNotContainsString('first-secret', $row->previousstate . $row->newstate);
        $configuration = cache_inventory::stores()['teststore']['configuration'];
        $this->assertSame(
            ['first-secret', 2, 2],
            [$configuration['password'], $configuration['serializer'], $configuration['compressor']]
        );

        \core_cache\config_writer::instance()->edit_store_instance(
            'teststore',
            'file',
            ['password' => 'second-secret'] + $configuration
        );
        snapshot_manager::revert($id);
        $configuration = cache_inventory::stores()['teststore']['configuration'];
        $this->assertSame('second-secret', $configuration['password']);
        $this->assertSame(1, $configuration['serializer']);
        $this->assertArrayNotHasKey('compressor', $configuration);
    }

    /**
     * The serializer fix does not copy the password into the database.
     */
    public function test_optimise_serializer(): void {
        global $DB;
        // Without a server name no connection is tried.
        $this->add_store('testredis', 'redis', ['password' => 'first-secret', 'serializer' => 1]);
        $id = redis_guardian::optimise_serializer('testredis');
        $row = $DB->get_record('tool_turbo_snapshots', ['id' => $id], '*', MUST_EXIST);
        $this->assertStringNotContainsString('first-secret', $row->previousstate . $row->newstate);
        $this->assertSame('first-secret', cache_inventory::stores()['testredis']['configuration']['password']);
    }

    /**
     * The upgrade removes passwords from existing records, also from undone ones.
     */
    public function test_clean_store_snapshots(): void {
        global $DB;
        $row = ['actiontype' => 'store_config', 'target' => 'teststore', 'source' => 'redis_guardian', 'batchid' => 'b1',
            'previousstate' => json_encode(['server' => 'redis.example.org', 'password' => 'old-secret', 'serializer' => 1]),
            'newstate' => json_encode(['server' => 'redis.example.org', 'password' => 'old-secret', 'serializer' => 2,
                'compressor' => 2]),
            'userid' => 0, 'reverted' => 0, 'timereverted' => 0, 'timecreated' => time()];
        $active = $DB->insert_record('tool_turbo_snapshots', (object)$row);
        $undone = $DB->insert_record('tool_turbo_snapshots', (object)(['reverted' => 1] + $row));
        $other = $DB->insert_record('tool_turbo_snapshots', (object)(['actiontype' => 'config', 'previousstate' => '"0"',
            'newstate' => '"1"'] + $row));

        $this->assertSame(2, snapshot_manager::clean_store_snapshots());
        foreach ([$active, $undone] as $id) {
            $clean = $DB->get_record('tool_turbo_snapshots', ['id' => $id], '*', MUST_EXIST);
            $this->assertSame(['serializer' => 1, 'compressor' => null], json_decode($clean->previousstate, true));
            $this->assertSame(['serializer' => 2, 'compressor' => 2], json_decode($clean->newstate, true));
        }
        $this->assertSame('"1"', $DB->get_field('tool_turbo_snapshots', 'newstate', ['id' => $other]));
    }

    /**
     * Caches of one session or one page never get a store of the plan: they would be shared with other people.
     */
    public function test_plan_leaves_caches_of_one_person_alone(): void {
        $this->add_store('testapcu', 'apcu');
        $definitions = \core_cache\config::instance()->get_definitions();
        foreach (topology_detector::PROFILES as $profile) {
            $plan = muc_optimizer::plan($profile);
            foreach ($plan['changes'] as $change) {
                $name = $change['definition'];
                $this->assertSame(\cache_store::MODE_APPLICATION, (int)$definitions[$name]['mode'], $name);
            }
            foreach ($plan['skipped'] as $skipped) {
                if ((int)$definitions[$skipped['definition']]['mode'] !== \cache_store::MODE_APPLICATION) {
                    $this->assertSame('skip_mode', $skipped['reason']);
                }
            }
        }
    }
}
