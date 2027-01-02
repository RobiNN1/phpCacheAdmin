<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests\Dashboards\Redis;

use Exception;
use Iterator;
use JsonException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client;
use RedisClusterException;
use RedisException;
use ReflectionException;
use ReflectionProperty;
use RobiNN\Pca\Config;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Dashboards\Redis\Compatibility\Cluster\PredisCluster;
use RobiNN\Pca\Dashboards\Redis\Compatibility\Cluster\RedisCluster;
use RobiNN\Pca\Dashboards\Redis\Compatibility\Predis;
use RobiNN\Pca\Dashboards\Redis\Compatibility\Redis;
use RobiNN\Pca\Dashboards\Redis\RedisDashboard;
use RobiNN\Pca\Dashboards\Redis\RedisMetrics;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\Template;
use RobiNN\Pca\Value;
use Tests\Request;
use Tests\TestCase;
use Throwable;

abstract class RedisTestCase extends TestCase {
    use SentinelTrait;

    private const CLIENT_LIST =
        "id=3 addr=127.0.0.1:50001 laddr=127.0.0.1:6379 name=worker age=10 idle=5 flags=N db=0 cmd=get user=default tot-mem=20512\r\n"
        ."id=4 addr=127.0.0.1:50002 name= age=1 idle=0 flags=O db=1 cmd=monitor user=alice tot-mem=100\n"
        ."id=5 addr=127.0.0.1:50003 name=app=worker age=1 idle=0 flags=N db=0 cmd=ping user=default tot-mem=100\n";

    private RedisDashboard $dashboard;

    private Redis|Predis|RedisCluster|PredisCluster $redis;

    protected string $client;

    protected static bool $is_cluster = false;

    protected static bool $is_sentinel = false;

    public static function setUpBeforeClass(): void {
        parent::setUpBeforeClass();

        self::$is_cluster = !empty(Config::get('redis.0.nodes'));
        self::$is_sentinel = !empty(Config::get('redis.0.sentinels'));

        if (self::$is_sentinel) {
            self::skipWithoutServer((string) Config::get('redis.0.sentinels.0'), 'Sentinel');
        } elseif (self::$is_cluster) {
            self::skipWithoutServer((string) Config::get('redis.0.nodes.0'), 'Cluster node');
        }
    }

    /**
     * @throws DashboardException
     */
    protected function setUp(): void {
        $this->dashboard = new RedisDashboard(new Template(), $this->client);

        if (self::$is_cluster) {
            $config = ['nodes' => Config::get('redis.0.nodes'), 'database' => 10]; // Redis ignores it.
        } elseif (self::$is_sentinel) {
            $config = [
                'sentinels'      => Config::get('redis.0.sentinels'),
                'sentinelmaster' => Config::get('redis.0.sentinelmaster', 'mymaster'),
                'database'       => 10,
            ];
        } else {
            $config = [
                'host'     => Config::get('redis.0.host'),
                'port'     => Config::get('redis.0.port'),
                'database' => 10,
            ];
        }

        $this->redis = $this->dashboard->connect($config);
        $this->dashboard->redis = $this->redis;
    }

    /**
     * @throws Exception
     */
    protected function tearDown(): void {
        Request::get([]);
        Request::post([]);
        Request::files([]);
        putenv('PCA_CONSOLE');
        putenv('PCA_REDISOPTIONS_BLOCKEDCOMMANDS');
        Config::reset();

        @unlink($this->consoleHistoryFile());

        $this->redis->flushDatabase();
        $this->closeConnection();

        // PHPUnit keeps the tests until the end.
        unset($this->redis, $this->dashboard);
    }

    private function closeConnection(): void {
        try {
            if ($this->redis instanceof Redis || $this->redis instanceof RedisCluster) {
                $this->redis->close();
            } else {
                $this->redis->disconnect();
            }
        } catch (Throwable) {
            // Already gone, which is all this is after.
        }
    }

    private function consoleHistoryFile(): string {
        $name = 'redis_history_'.md5(Helpers::getServerId(Config::get('redis.0')).Config::get('hash', 'pca')).'.json';

        return Config::get('tmpdir', dirname(__DIR__, 3).'/tmp').'/console/'.$name;
    }

    /**
     * @throws Exception
     */
    private function skipOnDragonfly(string $feature): void {
        if (isset($this->redis->getInfo('server')['dragonfly_version'])) {
            self::markTestSkipped('Dragonfly has no '.$feature.'.');
        }
    }

    /**
     * @throws Exception
     */
    private function skipBelowRedis(string $version, string $feature): void {
        $server_version = $this->redis->getInfo('server')['redis_version'] ?? '0';
        // Cluster mode returns one value per node when they are not all the same.
        $server_version = is_array($server_version) ? (string) min($server_version) : (string) $server_version;

        if (version_compare($server_version, $version, '<')) {
            self::markTestSkipped($feature.' requires Redis >= '.$version.', the server runs '.$server_version.'.');
        }
    }

    /**
     * @throws Exception
     */
    public function testAjaxPanels(): void {
        Request::setGet('db', 10);
        Request::setGet('panels', '');

        $panels = $this->dashboard->ajax();

        $this->assertJson($panels);
        $this->assertStringNotContainsString('"error"', $panels);
    }

    /**
     * @throws Exception
     */
    public function testAjaxViewKey(): void {
        $key = 'pu-test-ajax-view';
        $this->redis->set($key, 'view-data');

        Request::setGet('db', 10);
        Request::setGet('view', 'key');
        Request::setGet('key', $key);

        $rendered = $this->dashboard->ajax();

        $this->assertStringContainsString($key, $rendered);
        $this->assertStringContainsString('view-data', $rendered);
    }

    /**
     * @throws Exception
     */
    public function testAjaxDeleteKeyWithInvalidCsrf(): void {
        $key = 'pu-test-ajax';
        $this->redis->set($key, 'data');

        Request::setGet('db', 10);
        Request::setGet('delete', '');
        Request::setPost('delete', json_encode(base64_encode($key), JSON_THROW_ON_ERROR));
        $this->setCsrfToken(false);

        $this->assertSame(Helpers::alert('Invalid CSRF token.', 'error'), $this->dashboard->ajax());
        $this->assertSame(1, $this->redis->exists($key));
    }

    /**
     * @throws Exception
     */
    public function testAjaxDeleteKey(): void {
        $key = 'pu-test-ajax';
        $this->redis->set($key, 'data');

        Request::setGet('db', 10);
        Request::setGet('delete', '');
        Request::setPost('delete', json_encode(base64_encode($key), JSON_THROW_ON_ERROR));
        $this->setCsrfToken();

        $this->assertSame(
            Helpers::alert(sprintf('Key "%s" has been deleted.', $key), 'success'),
            $this->dashboard->ajax()
        );
        $this->assertSame(0, $this->redis->exists($key));
    }

    private function metricsDb(string $server_name): string {
        $dir = Config::get('metricsdir', dirname(__DIR__, 3).'/tmp/metrics');

        return $dir.'/redis_metrics_'.md5($server_name.Config::get('hash', 'pca')).'.db';
    }

    /**
     * @throws JsonException
     */
    public function testMetrics(): void {
        $server_name = 'pu-metrics-'.uniqid('', true);
        $metrics = new RedisMetrics($this->redis, [['name' => $server_name]], 0);

        $data = json_decode($metrics->collectAndRespond(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertArrayHasKey('hit_rate', $data[0]);
        $this->assertArrayHasKey('memory', $data[0]);
        $this->assertIsArray($data[0]['commands_stats']);

        $data = json_decode($metrics->collectAndRespond(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $data);

        @unlink($this->metricsDb($server_name));
    }

    /**
     * @throws JsonException
     */
    public function testMetricsLegacyRowsWithoutCommandsStats(): void {
        $server_name = 'pu-metrics-'.uniqid('', true);
        $metrics = new RedisMetrics($this->redis, [['name' => $server_name]], 0);
        $metrics->collectAndRespond();

        $db = $this->metricsDb($server_name);

        // Databases from before the commands_stats column existed hold NULL in the rows collected back then.
        (new PDO('sqlite:'.$db))->exec('INSERT INTO metrics (timestamp) VALUES ('.(time() - 100).')');

        $data = json_decode($metrics->collectAndRespond(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(2, $data);
        $this->assertSame([], $data[0]['commands_stats']);

        @unlink($db);
    }

    /**
     * @param array<string, mixed> $post
     *
     * @throws Exception
     * @throws Throwable
     */
    private function saveData(array $post): bool {
        // The old name is in the URL, a new key has none.
        Request::setGet('key', $post['old_key'] ?? $post['key'] ?? '');
        unset($post['old_key']);
        Request::post(array_merge(['encoder' => 'none', 'expire' => -1], $post));

        Http::stopRedirect();

        return $this->dashboard->saveKey();
    }

    /**
     * @param array<int, string>|string $keys
     */
    private function deleteRedisKeys(array|string $keys): void {
        $this->deleteKeysHelper($keys, function (string $key): bool {
            $delete_key = $this->redis->del($key);

            return is_int($delete_key) && $delete_key > 0;
        });
    }

    /**
     * @throws Exception
     */
    public function testDeleteKey(): void {
        $key = 'pu-test-delete-key';

        $this->redis->set($key, 'data');
        $this->deleteRedisKeys($key);
        $this->assertSame(0, $this->redis->exists($key));
    }

    /**
     * @throws Exception
     */
    public function testDeleteKeys(): void {
        $key1 = 'pu-test-delete-key1';
        $key2 = 'pu-test-delete-key2';
        $key3 = 'pu-test-delete-key3';

        $this->redis->set($key1, 'data1');
        $this->redis->set($key2, 'data2');
        $this->redis->set($key3, 'data3');

        $this->deleteRedisKeys([$key1, $key2, $key3]);

        $this->assertSame(0, $this->redis->exists($key1));
        $this->assertSame(0, $this->redis->exists($key2));
        $this->assertSame(0, $this->redis->exists($key3));
    }

    /**
     * @throws Exception
     */
    #[DataProvider('keysProvider')]
    public function testSetGetKey(string $type, mixed $original, mixed $expected): void {
        $original = is_array($original) || is_object($original) ? serialize($original) : $original;

        $this->redis->set('pu-test-'.$type, $original);
        $this->assertSame($expected, Helpers::mixedToString($this->redis->get('pu-test-'.$type)));
        $this->redis->del('pu-test-'.$type);
    }

    /**
     * @throws Exception
     */
    public function testGetInfo(): void {
        $this->assertArrayHasKey('redis_version', $this->redis->getInfo('server'));

        $databases = implode("\n", array_keys($this->redis->getInfo('keyspace')));
        $this->assertMatchesRegularExpression('/^(db\d+\n?)*$/', $databases);
    }

    /**
     * @throws Exception
     */
    public function testParseInfoOutput(): void {
        $parsed = $this->redis->parseInfoOutput("# Server\r\nredis_version:1.0.0\r\n\r\n# Keyspace\ndb0:keys=5,expires=0,avg_ttl=0\n");

        $this->assertSame('1.0.0', $parsed['server']['redis_version']);
        $this->assertSame('keys=5,expires=0,avg_ttl=0', $parsed['keyspace']['db0']);
    }

    /**
     * @throws Exception
     */
    public function testCombineValues(): void {
        $this->assertSame('8.0.0', $this->redis->combineValues('redis_version', ['8.0.0', '8.0.0'], null)); // identical values collapse
        $this->assertSame(30, $this->redis->combineValues('used_memory', [10, 20], ['used_memory'])); // listed keys are summed
        $this->assertEqualsWithDelta(1.5, $this->redis->combineValues('mem_fragmentation_ratio', [1.0, 2.0], null), PHP_FLOAT_EPSILON); // averaged
        $this->assertSame(20, $this->redis->combineValues('used_memory_peak', [10, 20], null)); // highest value
        $this->assertSame([10, 20], $this->redis->combineValues('unknown_key', [10, 20], null)); // kept per node
    }

    /**
     * @throws Exception
     */
    public function testAggregatedData(): void {
        $result = $this->redis->aggregatedData([
            'stats'    => ['keyspace_hits' => [1, 2]],
            'keyspace' => ['db0' => ['keys=1', 'keys=2']],
        ], ['keyspace_hits']);

        $this->assertSame(3, $result['stats']['keyspace_hits']);
        $this->assertSame(['keys=1', 'keys=2'], $result['keyspace']['db0']); // keyspace stays per node
    }

    /**
     * @throws Exception
     */
    public function testScanKeys(): void {
        for ($i = 0; $i < 50; $i++) {
            $this->redis->set('pu-scan:'.$i, 'value');
        }

        // SCAN batches can overshoot, the limit must still be honored.
        $this->assertCount(10, $this->redis->scanKeys('pu-scan:*', 10));

        $all = $this->redis->scanKeys('pu-scan:*', 1000);
        $this->assertCount(50, $all);
        $this->assertContains('pu-scan:25', $all);

        // A small COUNT hint with a higher limit keeps scanning past the first batch.
        $this->assertCount(30, $this->redis->scanKeys('pu-scan:*', 10, 30));
        $this->assertCount(50, $this->redis->scanKeys('pu-scan:*', 10, PHP_INT_MAX));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testNewKeyDoesNotOverwriteAnExistingKey(): void {
        $this->redis->set('pu-new-exists', 'original');

        $this->assertFalse($this->saveData(['rtype' => 'string', 'key' => 'pu-new-exists', 'old_key' => '', 'value' => 'new']));
        $this->assertSame('original', $this->redis->get('pu-new-exists'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testRenameDoesNotOverwriteAnExistingKey(): void {
        $this->redis->set('{pu-rename}:a', 'a');
        $this->redis->set('{pu-rename}:b', 'b');

        $this->assertFalse($this->saveData(['rtype' => 'string', 'key' => '{pu-rename}:b', 'old_key' => '{pu-rename}:a', 'value' => 'a']));
        $this->assertSame('a', $this->redis->get('{pu-rename}:a'));
        $this->assertSame('b', $this->redis->get('{pu-rename}:b'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testRenameToAFreeName(): void {
        $this->redis->set('{pu-rename}:old', 'value');

        $this->assertTrue($this->saveData(['rtype' => 'string', 'key' => '{pu-rename}:new', 'old_key' => '{pu-rename}:old', 'value' => 'value']));
        $this->assertSame('value', $this->redis->get('{pu-rename}:new'));
        $this->assertSame(0, $this->redis->exists('{pu-rename}:old'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testAddSeveralHashFieldsAtOnce(): void {
        $this->assertTrue($this->saveData(['rtype' => 'hash', 'key' => 'pu-more-hash', 'hash_key' => 'a', 'value' => '1', 'more' => [
            ['hash_key' => 'b', 'value' => '2'],
            ['hash_key' => 'c', 'value' => '3'],
        ]]));

        $fields = $this->redis->hGetAll('pu-more-hash');
        ksort($fields);

        $this->assertSame(['a' => '1', 'b' => '2', 'c' => '3'], $fields);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testAddSeveralListItemsKeepsTheirOrder(): void {
        $this->saveData(['rtype' => 'list', 'key' => 'pu-more-list', 'index' => '', 'value' => 'a', 'more' => [['value' => 'b'], ['value' => 'c']]]);
        $this->saveData(['rtype' => 'list', 'key' => 'pu-more-list', 'index' => '-1', 'value' => 'x', 'more' => [['value' => 'y'], ['value' => 'z']]]);

        $this->assertSame(['x', 'y', 'z', 'a', 'b', 'c'], $this->redis->lRange('pu-more-list', 0, -1));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testAddSeveralZsetMembersWithTheirScores(): void {
        $this->saveData(['rtype' => 'zset', 'key' => 'pu-more-zset', 'score' => '1', 'value' => 'one', 'more' => [['score' => '2', 'value' => 'two']]]);

        $this->assertEquals(2.0, $this->redis->zScore('pu-more-zset', 'two'));
        $this->assertSame(2, $this->redis->zCard('pu-more-zset'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testMoreItemsAreIgnoredForAString(): void {
        $this->saveData(['rtype' => 'string', 'key' => 'pu-more-string', 'value' => 'first', 'more' => [['value' => 'second']]]);

        $this->assertSame('first', $this->redis->get('pu-more-string'));
    }

    /**
     * @throws Exception
     */
    public function testCopyKeyWithItsTtl(): void {
        $this->skipBelowRedis('6.2', 'COPY');

        $this->redis->rPush('{pu-copy}:src', 'a', 'b');
        $this->redis->expire('{pu-copy}:src', 100);

        $this->assertTrue($this->dashboard->copyKey('{pu-copy}:src', '{pu-copy}:dst'));
        $this->assertSame(['a', 'b'], $this->redis->lRange('{pu-copy}:dst', 0, -1));
        $this->assertGreaterThan(0, $this->redis->ttl('{pu-copy}:dst'));
    }

    /**
     * @throws Exception
     */
    public function testCopyKeyDoesNotOverwriteAnExistingKey(): void {
        $this->skipBelowRedis('6.2', 'COPY');

        $this->redis->set('{pu-copy}:from', 'new');
        $this->redis->set('{pu-copy}:taken', 'old');

        $this->assertFalse($this->dashboard->copyKey('{pu-copy}:from', '{pu-copy}:taken'));
        $this->assertSame('old', $this->redis->get('{pu-copy}:taken'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditIsRefusedWhenTheValueChanged(): void {
        $this->redis->set('pu-edit-changed', 'opened');
        $checksum = Value::checksum('opened');
        $this->redis->set('pu-edit-changed', 'changed by someone else');

        $this->assertFalse($this->saveData(['rtype' => 'string', 'key' => 'pu-edit-changed', 'value' => 'mine', 'checksum' => $checksum]));
        $this->assertSame('changed by someone else', $this->redis->get('pu-edit-changed'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditOfAListElementIsRefusedWhenTheListShifted(): void {
        $this->redis->rPush('pu-edit-list', 'a', 'b', 'c');
        Request::setGet('index', 1); // The form was opened for 'b'.
        $checksum = Value::checksum('b');
        $this->redis->lPush('pu-edit-list', 'z');

        $this->assertFalse($this->saveData(['rtype' => 'list', 'key' => 'pu-edit-list', 'index' => '1', 'value' => 'B', 'checksum' => $checksum]));
        $this->assertSame(['z', 'a', 'b', 'c'], $this->redis->lRange('pu-edit-list', 0, -1));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditOfAnUnchangedValueSaves(): void {
        $this->redis->set('pu-edit-same', 'opened');

        $this->assertTrue($this->saveData(['rtype' => 'string', 'key' => 'pu-edit-same', 'value' => 'mine', 'checksum' => Value::checksum('opened')]));
        $this->assertSame('mine', $this->redis->get('pu-edit-same'));
    }

    /**
     * @throws Exception
     */
    public function testCollectionPageOfAList(): void {
        $this->redis->rPush('pu-page-list', ...array_map(static fn (int $i): string => 'v'.$i, range(0, 9)));

        $page = $this->dashboard->collectionPage('list', 'pu-page-list', 4, 3);

        $this->assertSame([[4, 'v4', '4'], [5, 'v5', '5'], [6, 'v6', '6']], $page['items']);
        $this->assertSame(10, $page['total']);
        $this->assertSame(10, $page['matched']);
    }

    /**
     * @throws Exception
     */
    public function testCollectionPageOfASortedSetHasTheScores(): void {
        $this->redis->zAdd('pu-page-zset', 1, 'a', 2, 'b', 3, 'c');

        $page = $this->dashboard->collectionPage('zset', 'pu-page-zset', 1, 5);

        $this->assertSame(['b', 'c'], array_column($page['items'], 0));
        $this->assertSame([2.0, 3.0], array_map(floatval(...), array_column($page['items'], 2)));
    }

    /**
     * @throws Exception
     */
    public function testCollectionPagesOfAHashCoverEveryField(): void {
        foreach (range(1, 25) as $i) {
            $this->redis->hSet('pu-page-hash', 'f'.$i, 'v'.$i);
        }

        $fields = [];

        foreach ([0, 10, 20] as $offset) {
            $page = $this->dashboard->collectionPage('hash', 'pu-page-hash', $offset, 10);
            $fields = [...$fields, ...array_column($page['items'], 0)];
            $this->assertSame(25, $page['matched']);
        }

        $this->assertEqualsCanonicalizing(array_map(static fn (int $i): string => 'f'.$i, range(1, 25)), $fields);
    }

    /**
     * @throws Exception
     */
    public function testCollectionPageOfASetIsByMember(): void {
        $this->redis->sAdd('pu-page-set', 'x', 'y');

        $page = $this->dashboard->collectionPage('set', 'pu-page-set', 0, 10);

        $this->assertEqualsCanonicalizing(['x', 'y'], array_column($page['items'], 0));
    }

    /**
     * @throws Exception
     */
    public function testCollectionPageOfAStreamPastTheFirstBatch(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        // More than one XRANGE batch.
        foreach (range(1, 1005) as $i) {
            $this->redis->streamAdd('pu-page-stream', $i.'-0', ['n' => (string) $i]);
        }

        $page = $this->dashboard->collectionPage('stream', 'pu-page-stream', 1000, 10);

        $this->assertSame(['1001-0', '1002-0', '1003-0', '1004-0', '1005-0'], array_column($page['items'], 0));
        $this->assertSame(1005, $page['total']);
    }

    /**
     * @throws Exception
     */
    public function testCollectionSearchCountsTheMatches(): void {
        foreach (range(1, 30) as $i) {
            $this->redis->hSet('pu-page-search', 'f'.$i, $i % 3 === 0 ? 'Needle '.$i : 'hay');
        }

        $page = $this->dashboard->collectionPage('hash', 'pu-page-search', 0, 4, 'needle');

        $this->assertSame(10, $page['matched']);
        $this->assertCount(4, $page['items']);
        $this->assertTrue($page['complete']);
    }

    /**
     * @throws Exception
     */
    public function testCollectionSearchStopsAtTheLimit(): void {
        (new ReflectionProperty($this->dashboard, 'collection_search_limit'))->setValue($this->dashboard, 5);
        $this->redis->rPush('pu-page-limit', ...array_fill(0, 8, 'same'));

        $page = $this->dashboard->collectionPage('list', 'pu-page-limit', 0, 10, 'same');

        $this->assertFalse($page['complete']);
        $this->assertSame(5, $page['searched']);
        $this->assertCount(5, $page['items']);
    }

    /**
     * @throws Exception
     */
    public function testCollectionSearchMatchesTheLabel(): void {
        $this->redis->zAdd('pu-page-label', 42, 'm');

        $page = $this->dashboard->collectionPage('zset', 'pu-page-label', 0, 10, '42');

        $this->assertSame(['m'], array_column($page['items'], 0));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditFormFindsASetMemberByName(): void {
        $this->redis->sAdd('pu-edit-set', 'a', 'b');
        Request::setGet('member', 'b');

        $this->assertSame('b', $this->dashboard->getKeyValue('set', 'pu-edit-set')[0]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditFormFindsASortedSetMemberWithItsScore(): void {
        $this->redis->zAdd('pu-edit-zset', 1, 'a', 7, 'b');
        Request::setGet('range', 'b');

        [$value, , $score] = $this->dashboard->getKeyValue('zset', 'pu-edit-zset');

        $this->assertSame('b', $value);
        $this->assertSame(7.0, $score);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditOfASortedSetMemberKeepsAllDigitsOfTheScore(): void {
        $key = 'pu-edit-zset-digits';
        $score = 3674575808458382.0;
        $this->redis->consoleCommand(['ZADD', $key, '3674575808458382', 'geo']);
        $this->assertSame($score, (float) $this->redis->zScore($key, 'geo'));

        $this->assertSame('3674575808458382', $this->dashboard->collectionPage('zset', $key, 0, 10)['items'][0][2]);

        Request::get(['db' => 10, 'key' => $key, 'form' => 'edit', 'range' => 'geo']);
        $this->assertStringContainsString('value="3674575808458382"', $this->dashboard->dashboard());

        $this->saveData(['rtype' => 'zset', 'key' => $key, 'value' => 'geo', 'score' => '3674575808458382']);
        $this->assertSame($score, (float) $this->redis->zScore($key, 'geo'));

        $this->saveData(['rtype' => 'zset', 'key' => $key, 'value' => 'geo', 'score' => '0.1234567890123456']);
        $this->assertSame(0.1234567890123456, (float) $this->redis->zScore($key, 'geo'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testKeyOfAnUnknownTypeCannotBeEdited(): void {
        $key = 'pu-edit-unknown';

        try {
            $this->redis->consoleCommand(['TS.ADD', $key, '1000', '5']);
        } catch (Throwable) {
            $this->markTestSkipped('The server has no time series.');
        }

        $this->assertSame('TSDB-TYPE', $this->redis->getKeyType($key));

        Request::get(['db' => 10, 'view' => 'key', 'key' => $key]);
        $view = $this->dashboard->dashboard();
        $this->assertStringContainsString('cannot be shown or edited here', $view);
        $this->assertStringNotContainsString('form=edit', $view);

        Http::stopRedirect();
        Request::get(['db' => 10, 'key' => $key, 'form' => 'edit']);
        Request::post(['submit' => '1', 'rtype' => 'string', 'key' => $key, 'value' => '', 'checksum' => Value::checksum('')]);
        $this->setCsrfToken();
        $this->assertStringContainsString('cannot be edited here', $this->dashboard->dashboard());
        $this->assertSame('TSDB-TYPE', $this->redis->getKeyType($key));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditFormOfARemovedMemberIsEmpty(): void {
        $this->redis->sAdd('pu-edit-gone', 'a');
        Request::setGet('member', 'gone');

        $this->assertSame('', $this->dashboard->getKeyValue('set', 'pu-edit-gone')[0]);
    }

    /**
     * @throws Exception
     */
    public function testViewOfABigStringShowsOnlyTheStart(): void {
        $this->redis->set('pu-big-string', str_repeat('a', 1_048_576).'pu-end-of-value');
        Request::setGet('key', 'pu-big-string');

        $html = (string) $this->callPrivate($this->dashboard, 'viewKey');

        $this->assertStringContainsString('Only the first 1', $html);
        $this->assertStringNotContainsString('pu-end-of-value', $html);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testDeleteSubKeyFromHash(): void {
        $this->saveData(['rtype' => 'hash', 'key' => 'pu-del-hash', 'value' => 'v1', 'hash_key' => 'f1']);
        $this->saveData(['rtype' => 'hash', 'key' => 'pu-del-hash', 'value' => 'v2', 'hash_key' => 'f2']);

        $this->dashboard->deleteSubKey('hash', 'pu-del-hash', 'f1');

        $this->assertSame(['f2' => 'v2'], $this->dashboard->getAllKeyValues('hash', 'pu-del-hash'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testDeleteSubKeyFromList(): void {
        foreach (['a', 'b', 'c'] as $value) {
            $this->saveData(['rtype' => 'list', 'key' => 'pu-del-list', 'value' => $value, 'index' => '']);
        }

        $this->dashboard->deleteSubKey('list', 'pu-del-list', 1);

        $this->assertSame(['a', 'c'], $this->dashboard->getAllKeyValues('list', 'pu-del-list'));
    }

    /**
     * @throws Exception
     */
    public function testDeleteSubKeyFromListRemovesTheIndexNotTheValue(): void {
        $this->redis->rPush('pu-del-dup', 'x', 'y', 'x', 'y');

        // LREM would remove the first or the last 'x'.
        $this->assertTrue($this->dashboard->deleteSubKey('list', 'pu-del-dup', 2, sha1('x')));

        $this->assertSame(['x', 'y', 'y'], $this->dashboard->getAllKeyValues('list', 'pu-del-dup'));
    }

    /**
     * @throws Exception
     */
    public function testDeleteSubKeyFromListIsRefusedWhenTheListShifted(): void {
        $this->redis->rPush('pu-del-shift', 'a', 'b', 'c');
        $this->redis->lPush('pu-del-shift', 'z'); // 'b' was at index 1.

        $this->assertFalse($this->dashboard->deleteSubKey('list', 'pu-del-shift', 1, sha1('b')));

        $this->assertSame(['z', 'a', 'b', 'c'], $this->dashboard->getAllKeyValues('list', 'pu-del-shift'));
    }

    /**
     * @throws Exception
     */
    public function testDeleteSubKeyFromListPastTheEnd(): void {
        $this->redis->rPush('pu-del-end', 'a');

        $this->assertTrue($this->dashboard->deleteSubKey('list', 'pu-del-end', 5));

        $this->assertSame(['a'], $this->dashboard->getAllKeyValues('list', 'pu-del-end'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testDeleteSubKeyFromSet(): void {
        $this->saveData(['rtype' => 'set', 'key' => 'pu-del-set', 'value' => 'm1']);
        $this->saveData(['rtype' => 'set', 'key' => 'pu-del-set', 'value' => 'm2']);

        $this->dashboard->deleteSubKey('set', 'pu-del-set', 'm1');

        $this->assertSame(['m2'], $this->dashboard->getAllKeyValues('set', 'pu-del-set'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testDeleteSubKeyFromZSet(): void {
        $this->saveData(['rtype' => 'zset', 'key' => 'pu-del-zset', 'value' => 'm1', 'score' => 1]);
        $this->saveData(['rtype' => 'zset', 'key' => 'pu-del-zset', 'value' => 'm2', 'score' => 2]);

        $this->dashboard->deleteSubKey('zset', 'pu-del-zset', 'm1');

        $this->assertSame(['m2'], $this->dashboard->getAllKeyValues('zset', 'pu-del-zset'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testDeleteSubKeyFromStream(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        $this->saveData(['rtype' => 'stream', 'key' => 'pu-del-stream', 'value' => '{"f":"1"}', 'stream_id' => '*']);
        $this->saveData(['rtype' => 'stream', 'key' => 'pu-del-stream', 'value' => '{"f":"2"}', 'stream_id' => '*']);

        $ids = array_keys($this->dashboard->getAllKeyValues('stream', 'pu-del-stream'));
        $this->dashboard->deleteSubKey('stream', 'pu-del-stream', $ids[0]);

        $this->assertCount(1, $this->dashboard->getAllKeyValues('stream', 'pu-del-stream'));
    }

    /**
     * @throws Exception|Throwable
     */
    private function seedSubSearchHash(): void {
        $this->saveData(['rtype' => 'hash', 'key' => 'pu-test-subsearch-hash', 'hash_key' => 'apple', 'value' => 'redfruit']);
        $this->saveData(['rtype' => 'hash', 'key' => 'pu-test-subsearch-hash', 'hash_key' => 'banana', 'value' => 'yellowfruit']);
        $this->saveData(['rtype' => 'hash', 'key' => 'pu-test-subsearch-hash', 'hash_key' => 'carrot', 'value' => 'orangeveg']);

        Request::setGet('db', 10);
        Request::setGet('view', 'key');
        Request::setGet('key', 'pu-test-subsearch-hash');
    }

    /**
     * @throws Exception|Throwable
     */
    public function testViewKeySubSearchShowsSearchBox(): void {
        $this->seedSubSearchHash();

        $this->assertStringContainsString('id="subsearch_key"', $this->dashboard->ajax());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testViewKeySubSearchMatchesSubKey(): void {
        $this->seedSubSearchHash();

        Request::setGet('subsearch', 'banana');
        $rendered = $this->dashboard->ajax();

        $this->assertStringContainsString('yellowfruit', $rendered);
        $this->assertStringNotContainsString('redfruit', $rendered);
        $this->assertStringNotContainsString('orangeveg', $rendered);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testViewKeySubSearchMatchesValue(): void {
        $this->seedSubSearchHash();

        Request::setGet('subsearch', 'orangeveg');
        $rendered = $this->dashboard->ajax();

        $this->assertStringContainsString('orangeveg', $rendered);
        $this->assertStringNotContainsString('redfruit', $rendered);
        $this->assertStringNotContainsString('yellowfruit', $rendered);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testViewKeySubSearchWithoutMatches(): void {
        $this->seedSubSearchHash();

        Request::setGet('subsearch', 'zzzznomatch');

        $this->assertStringContainsString('No items match your search.', $this->dashboard->ajax());
    }

    /**
     * @throws Exception|Throwable
     */
    public function testStringType(): void {
        $key = 'pu-test-type-string';

        $this->saveData(['rtype' => 'string', 'key' => $key, 'value' => 'initial_value']);
        $this->assertSame('initial_value', $this->dashboard->getAllKeyValues('string', $key));

        $this->saveData(['rtype' => 'string', 'key' => $key, 'value' => 'updated_value']);
        $this->assertSame('updated_value', $this->dashboard->getAllKeyValues('string', $key));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testSetType(): void {
        $key = 'pu-test-type-set';

        $this->saveData(['rtype' => 'set', 'key' => $key, 'value' => 'member1']);
        $this->saveData(['rtype' => 'set', 'key' => $key, 'value' => 'member2']);
        $this->assertEqualsCanonicalizing(['member1', 'member2'], $this->dashboard->getAllKeyValues('set', $key));

        Request::setGet('member', 'member2');
        $this->saveData(['rtype' => 'set', 'key' => $key, 'value' => 'member2_updated']);
        Request::unsetGet('member');
        $this->assertEqualsCanonicalizing(['member1', 'member2_updated'], $this->dashboard->getAllKeyValues('set', $key));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testListType(): void {
        $key = 'pu-test-type-list';

        $this->saveData(['rtype' => 'list', 'key' => $key, 'value' => 'lvalue1']);
        $this->saveData(['rtype' => 'list', 'key' => $key, 'value' => 'lvalue2', 'index' => '1']);
        $this->assertSame(['lvalue1', 'lvalue2'], $this->dashboard->getAllKeyValues('list', $key));

        $this->saveData(['rtype' => 'list', 'key' => $key, 'value' => 'lvalue1_updated', 'index' => '0']);
        $this->assertSame(['lvalue1_updated', 'lvalue2'], $this->dashboard->getAllKeyValues('list', $key));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testZSetType(): void {
        $key = 'pu-test-type-zset';

        $this->saveData(['rtype' => 'zset', 'key' => $key, 'value' => 'zvalue1', 'score' => 10]);
        $this->saveData(['rtype' => 'zset', 'key' => $key, 'value' => 'zvalue2', 'score' => 20]);
        $this->assertEqualsCanonicalizing(['zvalue1', 'zvalue2'], $this->dashboard->getAllKeyValues('zset', $key));
        $this->assertEqualsWithDelta(20.0, $this->redis->zScore($key, 'zvalue2'), PHP_FLOAT_EPSILON);

        Request::setGet('range', 'zvalue2');
        $this->saveData(['rtype' => 'zset', 'key' => $key, 'value' => 'zvalue2_updated', 'score' => 30]);
        Request::unsetGet('range');
        $this->assertEqualsCanonicalizing(['zvalue1', 'zvalue2_updated'], $this->dashboard->getAllKeyValues('zset', $key));
        $this->assertEqualsWithDelta(30.0, $this->redis->zScore($key, 'zvalue2_updated'), PHP_FLOAT_EPSILON);
        $this->assertEmpty($this->redis->zScore($key, 'zvalue2'));

        $key = 'pu-test-type-zset-float';
        $this->saveData(['rtype' => 'zset', 'key' => $key, 'value' => 'zfloat', 'score' => '1.5']);
        $this->assertEqualsWithDelta(1.5, $this->redis->zScore($key, 'zfloat'), PHP_FLOAT_EPSILON);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testHashFieldTtl(): void {
        $this->skipBelowRedis('7.4', 'Hash field expiration');

        $key = 'pu-test-hash-field-ttl';

        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'expiring', 'value' => 'v', 'hash_expire' => 100]);
        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'permanent', 'value' => 'v']);

        $ttls = $this->redis->hashFieldTtl($key, ['expiring', 'permanent']);

        $this->assertArrayNotHasKey('permanent', $ttls); // fields that never expire are left out
        $this->assertGreaterThan(0, $ttls['expiring']);
        $this->assertLessThanOrEqual(101, $ttls['expiring']); // Dragonfly rounds up.
    }

    /**
     * @throws Exception|Throwable
     */
    public function testHashFieldTtlRemoved(): void {
        $this->skipBelowRedis('7.4', 'Hash field expiration');

        $key = 'pu-test-hash-field-persist';

        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field', 'value' => 'v', 'hash_expire' => 100]);
        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field', 'value' => 'v', 'hash_expire' => -1]);

        $this->assertSame([], $this->redis->hashFieldTtl($key, ['field']));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testViewKeyShowsHashFieldTtl(): void {
        $this->skipBelowRedis('7.4', 'Hash field expiration');

        $key = 'pu-test-hash-field-ttl-view';

        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field', 'value' => 'v', 'hash_expire' => 100]);

        Request::setGet('db', 10);
        Request::setGet('view', 'key');
        Request::setGet('key', $key);

        $this->assertMatchesRegularExpression('/1 minute 4[01] seconds/', $this->dashboard->ajax()); // Dragonfly rounds up.
    }

    /**
     * @throws Exception|Throwable
     */
    public function testViewKeyShowsEncodingAndItemSize(): void {
        $key = 'pu-test-view-info';

        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field', 'value' => 'twelve chars']);

        Request::setGet('db', 10);
        Request::setGet('view', 'key');
        Request::setGet('key', $key);

        $html = $this->dashboard->ajax();

        if ($this->redis->keyEncoding($key) !== '') { // Dragonfly has no OBJECT.
            $this->assertStringContainsString('Encoding', $html);
        }

        $this->assertStringContainsString('12B', $html); // the size of the value itself
    }

    /**
     * @throws Exception|Throwable
     */
    public function testHashType(): void {
        $key = 'pu-test-type-hash';

        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field1', 'value' => 'hvalue1']);
        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field2', 'value' => 'hvalue2']);
        $this->assertSame(['field1' => 'hvalue1', 'field2' => 'hvalue2'], $this->dashboard->getAllKeyValues('hash', $key));

        $this->saveData(['rtype' => 'hash', 'key' => $key, 'hash_key' => 'field1', 'value' => 'hvalue1_updated']);
        $this->assertSame('hvalue1_updated', $this->dashboard->getAllKeyValues('hash', $key)['field1']);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testStreamType(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        $key = 'pu-test-type-stream';

        $this->saveData([
            'rtype' => 'stream',
            'key'   => $key,
            'value' => json_encode(['field1' => 'v1', 'field2' => 'v2'], JSON_THROW_ON_ERROR),
        ]);
        $this->saveData([
            'rtype' => 'stream',
            'key'   => $key,
            'value' => json_encode(['field3' => 'v3'], JSON_THROW_ON_ERROR),
        ]);

        $all_values = array_values($this->dashboard->getAllKeyValues('stream', $key));
        $this->assertEquals(['field1' => 'v1', 'field2' => 'v2'], $all_values[0]);
        $this->assertEquals(['field3' => 'v3'], $all_values[1]);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testStreamTypeEditEntry(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        $key = 'pu-test-type-stream';

        $this->saveData(['rtype' => 'stream', 'key' => $key, 'value' => json_encode(['field1' => 'v1'], JSON_THROW_ON_ERROR)]);
        $this->saveData(['rtype' => 'stream', 'key' => $key, 'value' => json_encode(['field3' => 'v3'], JSON_THROW_ON_ERROR)]);

        Request::setGet('stream_id', array_key_last($this->redis->xRange($key, '-', '+')));
        $this->saveData(['rtype' => 'stream', 'key' => $key, 'value' => json_encode(['field3' => 'edited'], JSON_THROW_ON_ERROR)]);

        $all_values = array_values($this->dashboard->getAllKeyValues('stream', $key));

        $this->assertEquals(['field1' => 'v1'], $all_values[0]); // other entries stay untouched
        $this->assertEquals(['field3' => 'edited'], $all_values[1]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Throwable
     */
    private function streamWithGroups(string $key): array {
        $this->skipBelowRedis('5.0', 'Streams');

        foreach (range(1, 5) as $i) {
            $this->redis->streamAdd($key, '*', ['order' => (string) $i]);
        }

        $this->redis->streamCreateGroup($key, 'pu-workers');
        $this->redis->streamCreateGroup($key, 'pu-audit');

        $this->redis->streamReadGroup($key, 'pu-workers', 'pu-worker-1', 2);
        $this->redis->streamReadGroup($key, 'pu-workers', 'pu-worker-2', 1);

        return $this->dashboard->streamGroupsInfo($key);
    }

    /**
     * @throws Throwable
     */
    public function testStreamGroups(): void {
        $groups = array_column($this->streamWithGroups('pu-test-stream-groups')['groups'], null, 'name');

        $this->assertCount(2, $groups);
        $this->assertSame(2, $groups['pu-workers']['consumers']);
        $this->assertSame(3, $groups['pu-workers']['pending']);
        $this->assertSame(0, $groups['pu-audit']['consumers']);
        $this->assertSame(0, $groups['pu-audit']['pending']);
    }

    /**
     * @throws Throwable
     */
    public function testStreamGroupsTotalPending(): void {
        $this->assertSame(3, $this->streamWithGroups('pu-test-stream-pending')['total_pending']);
    }

    /**
     * @throws Throwable
     */
    public function testStreamGroupsOldestPendingEntry(): void {
        $key = 'pu-test-stream-oldest';
        $groups = array_column($this->streamWithGroups($key)['groups'], null, 'name');

        $this->assertSame(array_key_first($this->redis->xRange($key, '-', '+')), $groups['pu-workers']['oldest_pending']);
        $this->assertNull($groups['pu-audit']['oldest_pending']); // nothing was delivered, so nothing is pending
    }

    /**
     * @throws Throwable
     */
    public function testStreamGroupConsumers(): void {
        $groups = array_column($this->streamWithGroups('pu-test-stream-consumers')['groups'], null, 'name');
        $consumers = array_column($groups['pu-workers']['consumer_list'], null, 'name');

        $this->assertSame(2, $consumers['pu-worker-1']['pending']);
        $this->assertSame(1, $consumers['pu-worker-2']['pending']);
        $this->assertSame([], $groups['pu-audit']['consumer_list']);
    }

    /**
     * @throws Exception
     */
    public function testStreamWithoutGroups(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        $key = 'pu-test-stream-nogroups';

        $this->redis->streamAdd($key, '*', ['field' => 'value']);

        $this->assertSame([], $this->dashboard->streamGroupsInfo($key));
    }

    /**
     * @throws Exception
     */
    public function testStreamGroupsOfAMissingKey(): void {
        $this->assertSame([], $this->dashboard->streamGroupsInfo('pu-test-stream-missing'));
    }

    /**
     * @throws Exception
     */
    private function vectorSet(string $key): void {
        if (!$this->redis->checkModule('vectorset')) {
            $this->markTestSkipped('The vectorset module is not loaded.');
        }

        $this->redis->del($key);

        $this->redis->vectorAdd($key, 'cat', [1.0, 0.2, 0.1]);
        $this->redis->vectorAdd($key, 'dog', [0.9, 0.3, 0.1]);
        $this->redis->vectorAdd($key, 'car', [0.1, 0.1, 1.0]);
    }

    /**
     * @throws Exception
     */
    public function testVectorSetType(): void {
        $key = 'pu-test-type-vectorset';
        $this->vectorSet($key);

        $this->assertSame('vectorset', $this->redis->getKeyType($key));
        $this->assertEqualsCanonicalizing(['cat', 'dog', 'car'], array_keys($this->dashboard->getAllKeyValues('vectorset', $key)));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testVectorSetEmbedding(): void {
        $key = 'pu-test-vectorset-embedding';
        $this->vectorSet($key);

        $vector = $this->redis->vectorEmbedding($key, 'car');

        // int8 quantization is lossy, so the values only come back close to what was stored.
        $this->assertCount(3, $vector);
        $this->assertEqualsWithDelta([0.1, 0.1, 1.0], $vector, 0.02);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testVectorSetEmbeddingOfAMissingElement(): void {
        $key = 'pu-test-vectorset-missing';
        $this->vectorSet($key);

        $this->assertSame([], $this->redis->vectorEmbedding($key, 'gone'));
        $this->assertSame([], $this->redis->vectorEmbedding($key.'-gone', 'gone'));

        Request::get(['db' => 10, 'key' => $key, 'form' => 'edit', 'element' => 'gone']);
        $this->assertStringContainsString('name="element"', $this->dashboard->dashboard());
    }

    /**
     * @throws Exception
     */
    public function testVectorSetInfo(): void {
        $key = 'pu-test-vectorset-info';
        $this->vectorSet($key);

        $info = $this->dashboard->vectorSetInfo($key);

        $this->assertSame(3, $info['dimension']);
        $this->assertSame(3, $info['size']);
        $this->assertSame(0, $info['truncated']);
        $this->assertCount(4, $this->dashboard->vectorSetTiles($info));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testVectorSetSaveAddsAnElement(): void {
        $key = 'pu-test-vectorset-save';
        $this->vectorSet($key);

        $this->saveData(['rtype' => 'vectorset', 'key' => $key, 'value' => '[0.5, 0.5, 0.5]', 'element' => 'bike']);

        $this->assertEqualsCanonicalizing(['cat', 'dog', 'car', 'bike'], $this->redis->vectorMembers($key, 100));
        $this->assertEqualsWithDelta([0.5, 0.5, 0.5], $this->redis->vectorEmbedding($key, 'bike'), 0.02);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testVectorSetSaveAcceptsPlainNumbers(): void {
        $key = 'pu-test-vectorset-plain';
        $this->vectorSet($key);

        $this->saveData(['rtype' => 'vectorset', 'key' => $key, 'value' => '0.5 0.5 0.5', 'element' => 'bike']);

        $this->assertContains('bike', $this->redis->vectorMembers($key, 100));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testVectorSetRenameKeepsTheAttributes(): void {
        $key = 'pu-test-vectorset-attributes';
        $this->vectorSet($key);
        $this->redis->vectorAdd($key, 'cat', [1.0, 0.2, 0.1], '{"price": 60}');
        $this->assertSame('{"price": 60}', $this->redis->vectorAttributes($key, 'cat'));
        $this->assertSame('', $this->redis->vectorAttributes($key, 'dog'));

        Request::setGet('element', 'cat');
        $this->saveData(['rtype' => 'vectorset', 'key' => $key, 'value' => '[0.5, 0.5, 0.5]', 'element' => 'cat']);
        $this->assertSame('{"price": 60}', $this->redis->vectorAttributes($key, 'cat'));

        $this->saveData(['rtype' => 'vectorset', 'key' => $key, 'value' => '[0.5, 0.5, 0.5]', 'element' => 'lion']);
        Request::unsetGet('element');
        $this->assertSame('{"price": 60}', $this->redis->vectorAttributes($key, 'lion'));
        $this->assertEqualsCanonicalizing(['lion', 'dog', 'car'], $this->redis->vectorMembers($key, 100));
    }

    /**
     * @throws Exception
     */
    public function testVectorSetDeleteSubKey(): void {
        $key = 'pu-test-vectorset-delete';
        $this->vectorSet($key);

        $this->dashboard->deleteSubKey('vectorset', $key, 'dog');

        $this->assertEqualsCanonicalizing(['cat', 'car'], $this->redis->vectorMembers($key, 100));
    }

    /**
     * @throws Exception
     */
    public function testVectorSetItemCountInTheKeyList(): void {
        $key = 'pu-test-vectorset-count';
        $this->vectorSet($key);

        $info = $this->redis->pipelineKeys([$key]);

        $this->assertSame('vectorset', $info[$key]['type']);
        $this->assertSame(3, $info[$key]['count']);
    }

    /**
     * @throws Exception
     */
    public function testVectorSetInfoOfAMissingKey(): void {
        if (!$this->redis->checkModule('vectorset')) {
            $this->markTestSkipped('The vectorset module is not loaded.');
        }

        $this->assertSame([], $this->dashboard->vectorSetInfo('pu-test-vectorset-missing'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testJSONType(): void {
        if (!$this->redis->checkModule('ReJSON')) {
            $this->markTestSkipped('The ReJSON module is not loaded.');
        }

        $key = 'pu-test-type-json';
        $json = '{"name":"phpCacheAdmin","numbers":[1,2,3],"nested":{"enabled":true}}';

        $this->saveData(['rtype' => 'json', 'key' => $key, 'value' => $json]);

        $stored = $this->dashboard->getAllKeyValues('json', $key);
        $this->assertJson($stored);
        $this->assertEquals(
            json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            json_decode($stored, true, 512, JSON_THROW_ON_ERROR)
        );

        $updated = '{"name":"updated","numbers":[4,5]}';
        $this->saveData(['rtype' => 'json', 'key' => $key, 'value' => $updated]);
        $this->assertEquals(
            json_decode($updated, true, 512, JSON_THROW_ON_ERROR),
            json_decode($this->dashboard->getAllKeyValues('json', $key), true, 512, JSON_THROW_ON_ERROR)
        );

        $this->redis->del($key);
    }

    /**
     * @throws Exception
     */
    public function testGetAllKeysTableView(): void {
        $this->redis->set('pu-test-table1', 'value1');
        $this->redis->set('pu-test-table2', 'value2');
        Request::setGet('s', 'pu-test-table*');

        $result = $this->dashboard->getAllKeys();

        $info = [
            'bytes_size' => 0,
            'type'       => 'string',
            'ttl'        => 'Doesn\'t expire',
        ];

        $expected = [
            [
                'key'   => 'pu-test-table1',
                'items' => null,
                'info'  => array_merge(['link_title' => 'pu-test-table1'], $info),
            ],
            [
                'key'   => 'pu-test-table2',
                'items' => null,
                'info'  => array_merge(['link_title' => 'pu-test-table2'], $info),
            ],
        ];

        $result = $this->dashboard->keysTableView($result);
        $result = $this->normalizeInfoFields($result, ['bytes_size']);

        $this->assertEquals($this->sortKeys($expected), $this->sortKeys($result));
    }

    /**
     * @throws Exception
     */
    public function testGetAllKeysTreeView(): void {
        $this->redis->set('pu-test-tree1:sub1', 'value1');
        $this->redis->set('pu-test-tree1:sub2', 'value2');
        $this->redis->set('pu-test-tree2', 'value3');
        Request::setGet('s', 'pu-test-tree*');

        $result = $this->dashboard->getAllKeys();

        $info = [
            'bytes_size' => 0,
            'type'       => 'string',
            'ttl'        => 'Doesn\'t expire',
        ];

        $expected = [
            'pu-test-tree1:' => [
                'type'     => 'folder',
                'name'     => 'pu-test-tree1',
                'path'     => 'pu-test-tree1',
                'children' => [
                    ['type' => 'key', 'name' => 'sub1', 'key' => 'pu-test-tree1:sub1', 'items' => null, 'info' => $info,],
                    ['type' => 'key', 'name' => 'sub2', 'key' => 'pu-test-tree1:sub2', 'items' => null, 'info' => $info,],
                ],
                'expanded' => false,
                'count'    => 2,
            ],
            ['type' => 'key', 'name' => 'pu-test-tree2', 'key' => 'pu-test-tree2', 'items' => null, 'info' => $info,],
        ];

        $result = $this->dashboard->keysTreeView($result);
        $result = $this->normalizeInfoFields($result, ['bytes_size']);

        $this->assertEquals($this->sortTreeKeys($expected), $this->sortTreeKeys($result));
    }

    /**
     * @throws Exception
     */
    public function testPipelineKeys(): void {
        $this->dashboard->store('string', 'pu-test-string', 'some-value');
        $this->dashboard->store('string', 'pu-test-ttl', 'expires soon', '', ['ttl' => 60]);

        foreach (['a', 'b', 'c'] as $value) {
            $this->dashboard->store('list', 'pu-test-list', $value);
        }

        foreach (['m1', 'm2', 'm3', 'm4'] as $member) {
            $this->dashboard->store('set', 'pu-test-set', $member);
        }

        foreach (['field1' => 'val1', 'field2' => 'val2'] as $field => $value) {
            $this->dashboard->store('hash', 'pu-test-hash', $value, '', ['hash_key' => $field]);
        }

        $keys_to_test = ['pu-test-string', 'pu-test-list', 'pu-test-hash', 'pu-test-set', 'pu-test-ttl'];
        $results = $this->redis->pipelineKeys($keys_to_test);

        $expected_data = [
            'pu-test-string' => ['type' => 'string', 'count' => null, 'ttl_check' => -1],
            'pu-test-list'   => ['type' => 'list', 'count' => 3, 'ttl_check' => -1],
            'pu-test-hash'   => ['type' => 'hash', 'count' => 2, 'ttl_check' => -1],
            'pu-test-set'    => ['type' => 'set', 'count' => 4, 'ttl_check' => -1],
            'pu-test-ttl'    => ['type' => 'string', 'count' => null, 'ttl_check' => 'positive'],
        ];

        $this->assertCount(count($expected_data), $results);

        foreach ($expected_data as $key => $expected) {
            $this->assertArrayHasKey($key, $results);
            $actual = $results[$key];

            $this->assertSame($expected['type'], $actual['type']);
            $this->assertSame($expected['count'], $actual['count']);
            $this->assertGreaterThanOrEqual(0, $actual['size']); // Dragonfly reports 0 for the shortest ones.

            if ($expected['ttl_check'] === 'positive') {
                $this->assertGreaterThan(0, $actual['ttl']);
            } else {
                $this->assertSame($expected['ttl_check'], $actual['ttl']);
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function findRow(array $rows, string $name): array {
        foreach ($rows as $row) {
            if ($row['name'] === $name) {
                return $row;
            }
        }

        self::fail(sprintf('No "%s" row in %s.', $name, implode(', ', array_column($rows, 'name'))));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function runAnalysis(): array {
        for ($i = 0; $i < 200; $i++) {
            $this->redis->set('pu-analysis:cache:page:'.$i, str_repeat('x', 50));
        }

        $this->redis->set('pu-analysis:zz-blob:huge', str_repeat('x', 50000));
        $this->redis->set('pu-analysis:ttl:soon', 'value');
        $this->redis->expire('pu-analysis:ttl:soon', 300);
        $this->redis->set('pu-analysis-no-namespace', 'value');

        foreach (range(1, 30) as $i) {
            $this->dashboard->store('list', 'pu-analysis:list:big', 'item'.$i);
        }

        $keys = $this->redis->scanKeys('pu-analysis*', 10000);

        sort($keys);

        return $this->dashboard->analyzeKeys($keys, $this->redis->pipelineKeys($keys), 2, count($keys));
    }

    /**
     * @throws Exception
     */
    public function testAnalysisSummary(): void {
        $analysis = $this->runAnalysis();

        $this->assertSame(204, $analysis['summary']['scanned']);
        $this->assertSame(5, $analysis['summary']['namespaces']);
        $this->assertSame(203, $analysis['summary']['no_expiry']['count']);
        $this->assertCount(4, $analysis['tiles']);
        $this->assertTrue($analysis['memory']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisTopKeys(): void {
        $analysis = $this->runAnalysis();

        $this->assertSame('pu-analysis:zz-blob:huge', $analysis['top_memory'][0]['key']);
        $this->assertGreaterThan(40000, $analysis['top_memory'][0]['size']); // Dragonfly packs the text.

        $this->assertSame('pu-analysis:list:big', $analysis['top_length'][0]['key']);
        $this->assertSame(30, $analysis['top_length'][0]['items']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisNamespaces(): void {
        $analysis = $this->runAnalysis();

        $cache = $this->findRow($analysis['namespaces'], 'pu-analysis:cache');
        $this->assertSame(200, $cache['count']);
        $this->assertGreaterThan(0, $cache['memory']);

        $this->assertSame(1, $this->findRow($analysis['namespaces'], '(no namespace)')['count']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisTypeAndExpiryBreakdown(): void {
        $analysis = $this->runAnalysis();

        $this->assertSame(203, $this->findRow($analysis['types'], 'string')['count']);
        $this->assertSame(1, $this->findRow($analysis['types'], 'list')['count']);

        $this->assertSame(203, $this->findRow($analysis['expiry'], 'No expiry')['count']);
        $this->assertSame(1, $this->findRow($analysis['expiry'], '< 1 hour')['count']);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    private function recommendationsFor(): array {
        $keys = $this->redis->scanKeys('pu-rec*', 1000);
        $pipeline = $this->redis->pipelineKeys($keys);

        $context = ['maxmemory' => 0, 'maxmemory_policy' => 'noeviction', 'hash_directive' => 'hash-max-listpack-entries', 'hash_limit' => 128];

        return $this->dashboard->analyzeKeys($keys, $pipeline, 2, count($keys), $context)['recommendations'];
    }

    /**
     * @throws Exception
     */
    public function testAnalysisRecommendsBigKeys(): void {
        $this->redis->set('pu-rec:blob:big', str_repeat('x', 1_200_000));
        $this->redis->set('pu-rec:small:1', 'value');

        $big = $this->findRow($this->recommendationsFor(), 'Big keys');

        $this->assertSame('warning', $big['status']); // over 1 MB but under the 10 MB mark
        $this->assertCount(1, $big['keys']);
        $this->assertSame('pu-rec:blob:big', $big['keys'][0]['key']);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testAnalysisRecommendsLongCollections(): void {
        // Seeded with one command, 5200 individual round trips only add wall time.
        $items = array_map(static fn (int $i): string => 'item'.$i, range(1, 5200));
        $this->redis->consoleCommand(['RPUSH', 'pu-rec:list:long', ...$items]);

        $long = $this->findRow($this->recommendationsFor(), 'Long collections');

        $this->assertSame('pu-rec:list:long', $long['keys'][0]['key']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisRecommendsHashesPastListpackLimit(): void {
        foreach (range(1, 200) as $i) {
            $this->dashboard->store('hash', 'pu-rec:hash:wide', 'v'.$i, '', ['hash_key' => 'f'.$i]);
        }

        $hashes = $this->findRow($this->recommendationsFor(), 'Hashes past the listpack limit');

        $this->assertSame('info', $hashes['status']);
        $this->assertSame('pu-rec:hash:wide', $hashes['keys'][0]['key']);
        $this->assertStringContainsString('128', (string) $hashes['directive']);
    }

    /**
     * @param array<int, array<string, mixed>> $recommendations
     *
     * @return array<int, string>
     */
    private function recommendationNames(array $recommendations): array {
        return array_column($recommendations, 'name');
    }

    /**
     * @throws Exception
     */
    public function testAnalysisRecommendsKeysExpiringAtOnce(): void {
        foreach (range(1, 60) as $i) {
            $this->redis->setex('pu-rec:wave:'.$i, 3600, 'v');
        }

        $wave = $this->findRow($this->recommendationsFor(), 'Keys expiring at once');

        $this->assertSame('warning', $wave['status']);
        $this->assertStringStartsWith('60 of the sampled keys (100', (string) $wave['detail']);
        $this->assertCount(5, $wave['keys']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisDoesNotFlagASteadyExpiryRate(): void {
        // One key per minute is what keys written all the time with the same TTL look like.
        foreach (range(0, 59) as $i) {
            $this->redis->setex('pu-rec:steady:'.$i, $i * 60 + 30, 'v');
        }

        $this->assertNotContains('Keys expiring at once', $this->recommendationNames($this->recommendationsFor()));
    }

    /**
     * @throws Exception
     */
    public function testAnalysisDoesNotFlagAFewKeysExpiringAtOnce(): void {
        foreach (range(1, 40) as $i) {
            $this->redis->setex('pu-rec:few:'.$i, 3600, 'v');
        }

        $this->assertNotContains('Keys expiring at once', $this->recommendationNames($this->recommendationsFor()));
    }

    /**
     * @throws Exception
     */
    public function testAnalysisRecommendsShorterKeyNames(): void {
        foreach (range(1, 10) as $i) {
            $this->redis->set('pu-rec:long:'.$i.':'.str_repeat('x', 250), 'v');
        }

        $names = $this->findRow($this->recommendationsFor(), 'Long key names');

        $this->assertSame('info', $names['status']);
        $this->assertStringStartsWith('10 of the sampled keys', (string) $names['detail']);
        $this->assertCount(5, $names['keys']);
        $this->assertStringEndsWith('bytes', (string) $names['keys'][0]['note']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisRecommendsShorterKeyNamesByTheAverage(): void {
        // None is 200 bytes long, but all of them are long.
        $this->redis->set('pu-rec:avg:a:'.str_repeat('x', 150), 'v');
        $this->redis->set('pu-rec:avg:b:'.str_repeat('x', 150), 'v');

        $this->assertContains('Long key names', $this->recommendationNames($this->recommendationsFor()));
    }

    /**
     * @throws Exception
     */
    public function testAnalysisDoesNotFlagShortKeyNames(): void {
        $this->redis->set('pu-rec:short:1', 'v');
        $this->redis->set('pu-rec:short:2', 'v');

        $this->assertNotContains('Long key names', $this->recommendationNames($this->recommendationsFor()));
    }

    /**
     * @throws Exception
     */
    public function testAnalysisWithoutMemoryUsage(): void {
        $this->redis->set('pu-nomem:a:1', str_repeat('x', 1_200_000));
        $this->redis->set('pu-nomem:b:1', 'value');

        $keys = $this->redis->scanKeys('pu-nomem*', 100);
        $pipeline = $this->redis->pipelineKeys($keys);

        $analysis = $this->dashboard->analyzeKeys($keys, $pipeline, 2, 2, ['memory' => false]);

        $this->assertFalse($analysis['memory']);
        $this->assertSame([], $analysis['top_memory']);
        $this->assertCount(3, $analysis['tiles']); // the memory tile is gone
        $this->assertSame('Keys scanned', $analysis['tiles'][0]['label']);
        $this->assertSame('Namespaces', $analysis['tiles'][1]['label']);

        $this->assertSame([50.0, 50.0], array_column($analysis['namespaces'], 'percent'));

        $this->assertSame([], array_filter($analysis['recommendations'], static fn (array $r): bool => $r['name'] === 'Big keys'));
    }

    /**
     * @throws Exception
     */
    public function testAnalysisMemoryIsOffWhenSizesAreMissing(): void {
        $this->redis->set('pu-nomem:a:1', 'value');
        $this->redis->set('pu-nomem:b:1', 'value');

        $keys = $this->redis->scanKeys('pu-nomem*', 100);
        $pipeline = $this->redis->pipelineKeys($keys);

        // A server without MEMORY USAGE reports every size as 0, the memory column would be all zeros.
        foreach (array_keys($pipeline) as $key) {
            $pipeline[$key]['size'] = 0;
        }

        $this->assertFalse($this->dashboard->analyzeKeys($keys, $pipeline, 2, 2, ['memory' => true])['memory']);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws Exception
     */
    #[DataProvider('noExpiryPolicyProvider')]
    public function testAnalysisNoExpiryRecommendationDependsOnThePolicy(array $context, ?string $expected): void {
        $this->redis->set('pu-policy:key', 'value');

        $keys = $this->redis->scanKeys('pu-policy*', 100);
        $found = $this->dashboard->analyzeKeys($keys, $this->redis->pipelineKeys($keys), 1, 1, $context)['recommendations'];

        $status = null;

        foreach ($found as $recommendation) {
            if ($recommendation['name'] === 'Keys without a TTL') {
                $status = $recommendation['status'];
            }
        }

        $this->assertSame($expected, $status);
    }

    /**
     * @return Iterator<string, array{0: array<string, mixed>, 1: string|null}>
     */
    public static function noExpiryPolicyProvider(): Iterator {
        yield 'volatile policy with a memory limit' => [['maxmemory' => 1_000_000, 'maxmemory_policy' => 'volatile-lru'], 'critical'];
        yield 'noeviction with a memory limit' => [['maxmemory' => 1_000_000, 'maxmemory_policy' => 'noeviction'], 'warning'];
        yield 'noeviction without a memory limit' => [['maxmemory' => 0, 'maxmemory_policy' => 'noeviction'], 'warning'];
        yield 'allkeys eviction policy' => [['maxmemory' => 1_000_000, 'maxmemory_policy' => 'allkeys-lru'], null];
        yield 'no server context' => [[], null];
    }

    /**
     * @throws Exception
     */
    public function testAnalysisNamespaceDepth(): void {
        $this->redis->set('pu-depth:a:b:c', 'value');

        $keys = $this->redis->scanKeys('pu-depth*', 100);
        $pipeline = $this->redis->pipelineKeys($keys);

        $names = static fn (array $analysis): array => array_column($analysis['namespaces'], 'name');

        $this->assertSame(['pu-depth'], $names($this->dashboard->analyzeKeys($keys, $pipeline, 1, 1)));
        $this->assertSame(['pu-depth:a'], $names($this->dashboard->analyzeKeys($keys, $pipeline, 2, 1)));
        $this->assertSame(['pu-depth:a:b'], $names($this->dashboard->analyzeKeys($keys, $pipeline, 5, 1)));
    }

    /**
     * @return array<string, string>
     */
    private function keysizesSection(): array {
        return [
            'db0_distrib_strings_sizes' => '8=2,1K=1',
            'db1_distrib_strings_sizes' => '2=1,4K=3,1M=1',
            'db1_distrib_lists_items'   => '1=4,64=1',
            'db1_distrib_hashes_items'  => '8=2',
        ];
    }

    public function testKeySizeDistribution(): void {
        $distribution = $this->dashboard->keySizeDistribution($this->keysizesSection(), 1);

        $this->assertSame(1, $distribution['db']);
        $this->assertSame(['sizes', 'items'], array_column($distribution['groups'], 'metric'));

        $sizes = $distribution['groups'][0];
        $this->assertSame(['strings'], $sizes['types']);
        $this->assertSame(5, $sizes['total']);

        // Buckets are ordered by their size, not by the string that names them.
        $this->assertSame(['2', '4K', '1M'], array_column($sizes['rows'], 'bucket'));
        $this->assertEqualsWithDelta(60.0, $this->findRow($this->rowsByBucket($sizes['rows']), '4K')['percent'], PHP_FLOAT_EPSILON);

        $items = $distribution['groups'][1];
        $this->assertSame(['hashes', 'lists'], $items['types']);
        $this->assertSame(['hashes' => 2, 'lists' => 5], $items['totals']);
        $this->assertSame(['1', '8', '64'], array_column($items['rows'], 'bucket'));
    }

    /**
     * It must not end up in the database 0.
     *
     * @throws Exception
     */
    public function testMissingDatabase(): void {
        if (self::$is_cluster) {
            $this->markTestSkipped('A cluster can have only one database.');
        }

        Request::setGet('db', 9999);

        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/DB index is out of range/');

        $this->dashboard->connect((array) Config::get('redis.0', []))->databaseSize();
    }

    public function testKeySizeDistributionOfAnEmptyDatabase(): void {
        $this->assertNull($this->dashboard->keySizeDistribution($this->keysizesSection(), 5));
        $this->assertNull($this->dashboard->keySizeDistribution([]));
    }

    public function testKeySizeDistributionSumsTheNodesOfACluster(): void {
        $section = ['db0_distrib_strings_sizes' => ['8=2,1K=1', '8=3', '2K=1']];

        $rows = $this->rowsByBucket($this->dashboard->keySizeDistribution($section)['groups'][0]['rows']);

        $this->assertSame(5, $this->findRow($rows, '8')['count']);
        $this->assertSame(1, $this->findRow($rows, '1K')['count']);
        $this->assertSame(1, $this->findRow($rows, '2K')['count']);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsByBucket(array $rows): array {
        return array_map(static fn (array $row): array => ['name' => $row['bucket']] + $row, $rows);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisTabShowsTheKeySizeHistogram(): void {
        $this->skipBelowRedis('8.0', 'The KEYSIZES section of INFO');

        $this->redis->set('pu-keysizes', str_repeat('x', 3000));

        if (!self::$is_cluster) {
            Request::setGet('db', 10); // the histogram is per database, so it has to be the one the key went into
        }

        Request::setGet('tab', 'analysis');
        $rendered = $this->dashboard->dashboard();

        $this->assertStringContainsString('String sizes', $rendered);
        $this->assertStringContainsString('not a sample', $rendered);
    }

    /**
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('monitorLineProvider')]
    public function testProfilerParsesMonitorLines(string $line, ?array $expected): void {
        $parsed = $this->dashboard->parseMonitorLine($line);

        if ($expected === null) {
            $this->assertNull($parsed);

            return;
        }

        $this->assertNotNull($parsed);

        foreach ($expected as $field => $value) {
            $this->assertSame($value, $parsed[$field], $field.' does not match');
        }
    }

    /**
     * @return Iterator<string, array{0: string, 1: array<string, mixed>|null}>
     */
    public static function monitorLineProvider(): Iterator {
        yield 'plain command' => [
            '+1700000000.123456 [0 127.0.0.1:6379] "GET" "mykey"',
            ['db' => 0, 'addr' => '127.0.0.1:6379', 'command' => 'GET', 'args' => ['mykey']],
        ];
        // A quoted argument keeps its spaces, splitting on whitespace would tear the value apart.
        yield 'value with spaces' => [
            '+1700000000.123456 [3 127.0.0.1:6379] "set" "k" "value with spaces"',
            ['db' => 3, 'command' => 'SET', 'args' => ['k', 'value with spaces']],
        ];
        yield 'escaped quotes' => [
            '+1700000000.123456 [0 127.0.0.1:6379] "set" "k" "say \"hi\""',
            ['command' => 'SET', 'args' => ['k', 'say "hi"']],
        ];
        yield 'escaped binary' => [
            '+1700000000.123456 [0 127.0.0.1:6379] "set" "k" "\x01\x02"',
            ['command' => 'SET', 'args' => ['k', "\x01\x02"]],
        ];
        // Redis reports commands a script issued with "lua" where the address would be.
        yield 'issued from a script' => [
            '+1700000000.123456 [15 lua] "set" "k" "from-lua"',
            ['db' => 15, 'addr' => 'lua', 'command' => 'SET'],
        ];
        yield 'unix socket client' => [
            '+1700000000.123456 [0 /tmp/redis.sock:0] "PING"',
            ['addr' => '/tmp/redis.sock:0', 'command' => 'PING', 'args' => []],
        ];
        yield 'no plus prefix' => [
            '1700000000.123456 [0 127.0.0.1:6379] "PING"',
            ['command' => 'PING'],
        ];
        // MONITOR sends values whole, a multi-megabyte SET would blow up the response without this.
        yield 'oversized value cut for display' => [
            '+1700000000.123456 [0 127.0.0.1:6379] "set" "k" "'.str_repeat('v', 600).'"',
            ['command' => 'SET', 'args' => ['k', str_repeat('v', 512).'…']],
        ];
        yield 'not a monitor line' => ['+OK', null];
        yield 'empty' => ['', null];
        yield 'no arguments' => ['+1700000000.123456 [0 127.0.0.1:6379] ', null];
    }

    private function backgroundNoise(string $php): void {
        $server = Config::get('redis.0');

        if (self::$is_cluster) {
            $client = sprintf('$r = new '.Client::class.'(%s, ["cluster" => "redis"]);', var_export(array_values((array) $server['nodes']), true));
        } else {
            [$host, $port] = self::$is_sentinel ? explode(':', $this->dashboard->sentinel_master) : [(string) $server['host'], (int) ($server['port'] ?? 6379)];

            $client = sprintf('$r = new '.Client::class.'(["host" => %s, "port" => %d]); $r->select(10);', var_export($host, true), (int) $port);
        }

        $bootstrap = sprintf('require %s; usleep(300000);', var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true));

        exec(sprintf('%s -r %s > /dev/null 2>&1 &', escapeshellarg(PHP_BINARY), escapeshellarg($bootstrap.' '.$client.' '.$php)));
    }

    /**
     * @throws Exception
     */
    public function testProfilerCapture(): void {
        $this->backgroundNoise('$r->set("pu-profiler-key", "a value with spaces"); $r->get("pu-profiler-key");');

        // The noise lands ~0.4s in, the rest of the window only adds wall time to the suite.
        $commands = $this->dashboard->captureCommands(1, 100);

        $this->assertNotEmpty($commands);

        $set = array_values(array_filter($commands, static fn (array $c): bool => $c['command'] === 'SET' && ($c['args'][0] ?? '') === 'pu-profiler-key'));

        $this->assertCount(1, $set);
        $this->assertSame(['pu-profiler-key', 'a value with spaces'], $set[0]['args']);
        $this->assertEqualsWithDelta(time(), $set[0]['time'], 10);

        // Sorted by the time the server ran them, so a GET that followed a SET cannot come first.
        $times = array_column($commands, 'time');
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);
    }

    /**
     * @throws Exception
     */
    public function testProfilerCaptureHonorsTheLimit(): void {
        $this->backgroundNoise(self::$is_cluster
            ? 'for ($i = 0; $i < 500; $i++) { $r->set("pu-profiler-flood-".$i, "v"); }'
            : '$p = $r->pipeline(); for ($i = 0; $i < 500; $i++) { $p->set("pu-profiler-flood-".$i, "v"); } $p->execute();');

        $this->assertCount(5, $this->dashboard->captureCommands(3, 5));
    }

    /**
     * @throws Exception
     */
    public function testSlowlog(): void {
        $config_key = 'slowlog-log-slower-than';
        $original_config_value = array_values($this->redis->execConfig('GET', $config_key))[0];

        $this->redis->resetSlowlog();
        $this->redis->execConfig('SET', $config_key, '0');
        $this->redis->set('pu-test-slowlog-key', 'some-slow-value');

        $slowlog_entries = $this->redis->getSlowlog(10);
        $this->assertIsInt($slowlog_entries[1][0]);
        $this->assertIsInt($slowlog_entries[1][1]);
        $this->assertIsInt($slowlog_entries[1][2]);
        $this->assertIsArray($slowlog_entries[1][3]);
        $this->redis->execConfig('SET', $config_key, $original_config_value);
        $this->assertTrue($this->redis->resetSlowlog());
    }

    public function testParseLatencyLatest(): void {
        $events = $this->redis->parseLatencyLatest([
            ['command', 1405067976, 251, 1001],
            ['fork', 1405067980, 12, 40],
            ['', 1405067981, 1, 1], // an event without a name is nothing to show
            ['incomplete'],
            'not an event',
        ], '127.0.0.1:7000');

        $this->assertCount(2, $events);
        $this->assertSame(['command', 1405067976, 251, 1001, '127.0.0.1:7000'], array_values($events[0]));
        $this->assertSame('fork', $events[1]['event']);
    }

    public function testParseLatencyHistoryAndInvalidReplies(): void {
        $samples = $this->redis->parseLatencyHistory([[1405067976, 251], [1405067980, 12], [1405067981]]);

        $this->assertCount(2, $samples);
        $this->assertSame(['time' => 1405067976, 'ms' => 251, 'node' => ''], $samples[0]);

        $this->assertSame([], $this->redis->parseLatencyHistory(false));
        $this->assertSame([], $this->redis->parseLatencyLatest(null));
    }

    public function testCommandLatencyJoinsPercentilesWithCommandStats(): void {
        $commands = $this->dashboard->commandLatency([
            'cmdstat_get'     => ['calls' => 100, 'usec_per_call' => 5.5, 'rejected_calls' => 0, 'failed_calls' => 2],
            'cmdstat_hgetall' => ['calls' => 10, 'usec_per_call' => 800.0, 'rejected_calls' => 1, 'failed_calls' => 0],
            'cmdstat_ping'    => ['calls' => 0, 'usec_per_call' => 0], // never called, nothing to say about it
            'not_a_command'   => ['calls' => 5],
        ], [
            'latency_percentiles_usec_get'     => 'p50=1.003,p99=2.007,p99.9=90.111',
            'latency_percentiles_usec_hgetall' => 'p50=700.415,p99=900.223,p99.9=901.223',
        ]);

        $this->assertSame(['p50', 'p99', 'p99.9'], $commands['labels']);
        // Ranked by the slowest percentile, so the command with the worst tail comes first.
        $this->assertSame(['hgetall', 'get'], array_column($commands['rows'], 'name'));

        $get = $commands['rows'][1];
        $this->assertSame(100, $get['calls']);
        $this->assertEqualsWithDelta(5.5, $get['average'], PHP_FLOAT_EPSILON);
        $this->assertSame(2, $get['failed']);
        $this->assertEqualsWithDelta(90.111, $get['percentiles']['p99.9'], PHP_FLOAT_EPSILON);
    }

    public function testCommandLatencyWithoutPercentiles(): void {
        $commands = $this->dashboard->commandLatency([
            'cmdstat_get'  => ['calls' => 100, 'usec_per_call' => 5.5],
            'cmdstat_scan' => ['calls' => 3, 'usec_per_call' => 400.0],
        ], []);

        $this->assertSame([], $commands['labels']);
        // With nothing else to rank by, the average decides.
        $this->assertSame(['scan', 'get'], array_column($commands['rows'], 'name'));
    }

    public function testCommandLatencyKeepsTheWorstNodeOfACluster(): void {
        $commands = $this->dashboard->commandLatency(
            ['cmdstat_get' => ['calls' => 2, 'usec_per_call' => 5.0]],
            ['latency_percentiles_usec_get' => ['p50=1.003,p99=2.007', 'p50=8.031,p99=1.5']]
        );

        $this->assertSame(['p50' => 8.031, 'p99' => 2.007], $commands['rows'][0]['percentiles']);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testLatencyMonitorRecordsAnEvent(): void {
        $this->skipOnDragonfly('latency monitor');

        $config_key = 'latency-monitor-threshold';
        $original_config_value = $this->redis->execConfig('GET', $config_key)[$config_key];

        $this->redis->execConfig('SET', $config_key, '1');
        $this->redis->latencyReset();

        // A short busy loop inside the server is the only way to make an event without the DEBUG command.
        $this->redis->consoleCommand(['EVAL', 'local x = 0 for i = 1, 3000000 do x = x + i end return x', '0']);

        $events = array_values(array_filter($this->redis->latencyLatest(), static fn (array $event): bool => $event['event'] === 'command'));

        $this->assertNotEmpty($events);
        $this->assertGreaterThan(0, $events[0]['max']);
        $this->assertGreaterThan(0, $events[0]['time']);

        $history = $this->redis->latencyHistory('command');
        $this->assertNotEmpty($history);
        $this->assertGreaterThan(0, $history[0]['time']);

        $this->redis->execConfig('SET', $config_key, $original_config_value);
        $this->assertTrue($this->redis->latencyReset());
    }

    /**
     * @throws Exception
     */
    public function testDoctorAdvice(): void {
        $this->skipOnDragonfly('DOCTOR');

        $this->assertNotEmpty($this->redis->latencyDoctor());
        $this->assertNotEmpty($this->redis->memoryDoctor());
    }

    /**
     * @throws Exception
     */
    public function testLatencyTab(): void {
        $this->skipOnDragonfly('latency monitor');

        Request::setGet('tab', 'latency');

        $rendered = $this->dashboard->dashboard();

        $this->assertStringContainsString('Latency events', $rendered);
        $this->assertStringContainsString('Command latency', $rendered);
        $this->assertStringContainsString('latency-monitor-threshold', $rendered);
    }

    /**
     * @throws Exception
     */
    public function testLatencyTabSavesTheThreshold(): void {
        $this->skipOnDragonfly('latency monitor');

        $config_key = 'latency-monitor-threshold';
        $original_config_value = $this->redis->execConfig('GET', $config_key)[$config_key];

        Request::setGet('tab', 'latency');
        Request::setPost('save_latency', '');
        Request::setPost('latency_threshold', 250);
        $this->setCsrfToken();
        Http::stopRedirect();

        $this->dashboard->dashboard();

        $this->assertSame('250', $this->redis->execConfig('GET', $config_key)[$config_key]);

        $this->redis->execConfig('SET', $config_key, $original_config_value);
    }

    /**
     * @throws Exception
     */
    public function testLatencyTabResetWithInvalidCsrf(): void {
        Request::setGet('tab', 'latency');
        Request::setPost('reset_latency', '');
        $this->setCsrfToken(false);

        $this->expectOutputRegex('/Invalid CSRF token/');
        $this->dashboard->dashboard();
    }

    public function testParseClientListFields(): void {
        $clients = $this->redis->parseClientList(self::CLIENT_LIST, '4', '127.0.0.1:7000');

        $this->assertCount(3, $clients);

        $this->assertSame('3', $clients[0]['id']);
        $this->assertSame('127.0.0.1:50001', $clients[0]['addr']);
        $this->assertSame('worker', $clients[0]['name']);
        $this->assertSame('20512', $clients[0]['tot-mem']);

        // An empty value still has to be a key.
        $this->assertSame('', $clients[1]['name']);
        $this->assertSame('alice', $clients[1]['user']);
    }

    public function testParseClientListNameWithEquals(): void {
        $this->assertSame('app=worker', $this->redis->parseClientList(self::CLIENT_LIST)[2]['name']);
    }

    public function testParseClientListMarksSelfAndStampsNode(): void {
        $clients = $this->redis->parseClientList(self::CLIENT_LIST, '4', '127.0.0.1:7000');

        $this->assertFalse($clients[0]['self']);
        $this->assertTrue($clients[1]['self']);

        // The node is stamped on every row.
        $this->assertSame('127.0.0.1:7000', $clients[0]['node']);
        $this->assertSame('127.0.0.1:7000', $clients[1]['node']);
    }

    public function testParseClientListWithInvalidInput(): void {
        $this->assertSame([], $this->redis->parseClientList(''));
        $this->assertSame([], $this->redis->parseClientList('garbage without an id'));
    }

    /**
     * @throws Exception
     */
    public function testClusterDatabases(): void {
        if (!self::$is_cluster) {
            $this->markTestSkipped('Not running in the cluster mode.');
        }

        $nodes = Config::get('redis.0.nodes');

        if ((int) ($this->redis->execConfig('GET', 'cluster-databases')['cluster-databases'] ?? 1) < 2) {
            $this->assertCount(1, $this->dashboard->getDatabases());
            $this->redis->set('pu-test-cluster-db', 'db0');
            $this->assertSame('db0', $this->dashboard->connect(['nodes' => $nodes, 'database' => 3])->get('pu-test-cluster-db'));

            return;
        }

        try {
            $this->dashboard->connect(['nodes' => $nodes, 'database' => 9999]);
            $this->fail('A database out of range was selected.');
        } catch (DashboardException $e) {
            $this->assertStringContainsString('out of range', $e->getMessage());
        }

        $second = $this->dashboard->connect(['nodes' => $nodes, 'database' => 3]);
        $keys = array_map(static fn (int $i): string => 'pu-test-cluster-db-'.$i, range(1, 12));

        try {
            foreach ($keys as $key) {
                $second->set($key, 'db3');
            }

            $this->assertSame(12, $second->databaseSize());
            $this->assertEqualsCanonicalizing($keys, $second->scanKeys('pu-test-cluster-db-*', 100));
            $this->assertSame(0, $this->redis->databaseSize());

            $this->dashboard->redis = $second;
            $this->assertSame('Database 3 (12 keys)', $this->dashboard->getDatabases()[3]);

            Request::setGet('db', 3);
            $this->assertStringContainsString('pu-test-cluster-db-12', $this->dashboard->dashboard());
        } finally {
            $second->flushDatabase();
        }

        $this->assertSame(0, $second->databaseSize());
    }

    /**
     * @throws Exception
     */
    public function testGetClients(): void {
        $clients = array_values($this->redis->getClients());

        $this->assertNotEmpty($clients);
        $this->assertNotSame('', $clients[0]['addr']);
        $this->assertArrayHasKey('age', $clients[0]);
    }

    /**
     * @throws Exception
     */
    public function testGetClientsMarksItself(): void {
        $this->skipBelowRedis('5.0', 'CLIENT ID');

        $self = array_values(array_filter($this->redis->getClients(), static fn (array $client): bool => $client['self'] === true));

        $this->assertNotEmpty($self);

        if (!self::$is_cluster) {
            $this->assertCount(1, $self);
        }
    }

    /**
     * @throws Exception
     */
    public function testKillClient(): void {
        [$host, $port] = $this->pubSubAddress();
        $victim = stream_socket_client('tcp://'.$host.':'.$port, $errno, $errstr, 3);
        $this->assertNotFalse($victim, 'Could not open a second connection: '.$errstr);

        fwrite($victim, $this->respCommand('CLIENT', 'SETNAME', 'pu-kill-me'));
        fgets($victim);

        $target = null;

        foreach ($this->redis->getClients() as $client) {
            if (($client['name'] ?? '') === 'pu-kill-me') {
                $target = (string) $client['id'];
            }
        }

        $this->assertNotNull($target, 'The second connection is missing from CLIENT LIST.');
        $this->assertTrue($this->redis->killClient($target));
        $this->assertNotContains('pu-kill-me', array_column($this->redis->getClients(), 'name'));

        // Killing it again reports that there was nothing to kill, rather than claiming success.
        $this->assertFalse($this->redis->killClient($target));

        fclose($victim);
    }

    public function testFormatClient(): void {
        $client = $this->dashboard->formatClient([
            'id'      => '77',
            'addr'    => '127.0.0.1:50001',
            'name'    => 'worker',
            'user'    => 'default',
            'db'      => '2',
            'age'     => '120',
            'idle'    => '5',
            'tot-mem' => '20512',
            'flags'   => 'Sx',
            'cmd'     => 'get',
            'node'    => '127.0.0.1:7000',
            'self'    => true,
        ]);

        $this->assertSame('77', $client['id']);
        $this->assertSame('127.0.0.1:50001', $client['addr']);
        $this->assertSame(120, $client['age']);
        $this->assertSame(5, $client['idle']);
        $this->assertSame(20512, $client['memory']);
        $this->assertSame(['Replica', 'In MULTI'], $client['flags']);
        $this->assertSame('get', $client['command']);
        $this->assertSame('127.0.0.1:7000', $client['node']);
        $this->assertTrue($client['self']);
    }

    public function testFormatClientDefaults(): void {
        $client = $this->dashboard->formatClient(['id' => '1', 'flags' => 'N']);

        $this->assertSame('', $client['addr']);
        $this->assertSame(0, $client['age']);
        $this->assertSame(0, $client['memory']);
        $this->assertSame([], $client['flags']);
        $this->assertFalse($client['self']);
    }

    /**
     * @throws Exception
     */
    public function testClientsTab(): void {
        Request::setGet('tab', 'clients');

        $this->assertStringContainsString('data-filter-row data-tags=', $this->dashboard->dashboard());
    }

    /**
     * @throws Exception
     */
    public function testClientsTabMarksTheOwnConnection(): void {
        $this->skipBelowRedis('5.0', 'CLIENT ID');

        Request::setGet('tab', 'clients');

        $this->assertStringContainsString('This dashboard', $this->dashboard->dashboard());
    }

    /**
     * @throws Exception
     */
    public function testClientsTabKillWithInvalidCsrf(): void {
        Request::setGet('tab', 'clients');
        Request::setPost('kill_client', '1');
        $this->setCsrfToken(false);

        $this->expectOutputRegex('/Invalid CSRF token/');
        $this->dashboard->dashboard();
    }

    /**
     * @throws Exception
     */
    public function testClientsTabKillUnknownClient(): void {
        Request::setGet('tab', 'clients');
        Request::setPost('kill_client', '999999999');
        $this->setCsrfToken();

        $this->expectOutputRegex('/no longer connected/');
        $this->dashboard->dashboard();
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function pubSubAddress(): array {
        $server = Config::get('redis.0');

        if (self::$is_cluster) {
            [$host, $port] = explode(':', (string) $server['nodes'][0]) + [1 => '6379'];

            return [$host, (int) $port];
        }

        if (self::$is_sentinel) {
            [$host, $port] = explode(':', $this->dashboard->sentinel_master);

            return [$host, (int) $port];
        }

        return [(string) $server['host'], (int) ($server['port'] ?? 6379)];
    }

    private function respCommand(string ...$args): string {
        $command = '*'.count($args)."\r\n";

        foreach ($args as $arg) {
            $command .= '$'.strlen($arg)."\r\n".$arg."\r\n";
        }

        return $command;
    }

    /**
     * @return resource
     */
    private function openSubscriber(string $channel) {
        [$host, $port] = $this->pubSubAddress();
        $subscriber = stream_socket_client('tcp://'.$host.':'.$port, $errno, $errstr, 3);
        $this->assertNotFalse($subscriber, 'Could not open a raw subscriber socket: '.$errstr);
        stream_set_timeout($subscriber, 3);

        fwrite($subscriber, $this->respCommand('SUBSCRIBE', $channel));

        for ($i = 0; $i < 6; $i++) { // subscribe confirmation (*3, $9, subscribe, $len, channel, :1)
            fgets($subscriber);
        }

        return $subscriber;
    }

    public function testParseNumSubReply(): void {
        $this->assertSame(['a' => 2, 'b' => 0], $this->redis->parseNumSubReply(['a', 2, 'b', 0]));
        $this->assertSame(['a' => 2], $this->redis->parseNumSubReply(['a' => '2'])); // phpredis can return an associative reply
        $this->assertSame([], $this->redis->parseNumSubReply([]));
    }

    /**
     * @throws Exception
     */
    public function testPubSubStats(): void {
        $channel = 'pu-pubsub-stats';
        $subscriber = $this->openSubscriber($channel);

        $stats = $this->redis->pubSubStats('pu-pubsub-*');

        $this->assertSame(1, $stats['channels'][$channel] ?? null);
        $this->assertIsInt($stats['patterns']);

        fclose($subscriber);
    }

    /**
     * @throws Exception
     */
    public function testPublishReachesSubscriber(): void {
        $channel = 'pu-pubsub-publish';

        $baseline = $this->redis->publishMessage($channel, 'baseline');
        $this->assertGreaterThanOrEqual(0, $baseline);

        $subscriber = $this->openSubscriber($channel);

        $receivers = $this->redis->publishMessage($channel, 'hello-subscriber');

        if (!self::$is_cluster) {
            $this->assertSame($baseline + 1, $receivers);
        } else {
            // In a cluster, the reply only counts receivers connected to the node that ran PUBLISH.
            $this->assertGreaterThanOrEqual(0, $receivers);
        }

        $received = '';

        while (($line = fgets($subscriber)) !== false) {
            $received .= $line;

            if (str_contains($received, 'hello-subscriber')) {
                break;
            }
        }

        $this->assertStringContainsString('hello-subscriber', $received);
        fclose($subscriber);
    }

    /**
     * @throws Exception
     */
    public function testCaptureMessages(): void {
        [$host, $port] = $this->pubSubAddress();

        // Publish two messages from a background process while captureMessages() is blocking.
        $payload = $this->respCommand('PUBLISH', 'pu-pubsub-cap-news', 'first message')
            .$this->respCommand('PUBLISH', 'pu-pubsub-cap-news', 'second message');

        $publisher = sprintf(
            'usleep(400000); $s = stream_socket_client(%s); fwrite($s, base64_decode(%s)); fclose($s);',
            var_export('tcp://'.$host.':'.$port, true),
            var_export(base64_encode($payload), true)
        );

        exec(sprintf('%s -r %s > /dev/null 2>&1 &', escapeshellarg(PHP_BINARY), escapeshellarg($publisher)));

        $messages = $this->redis->captureMessages('pu-pubsub-cap-*', 3, 2);

        $this->assertCount(2, $messages);
        $this->assertSame('pu-pubsub-cap-news', $messages[0]['channel']);
        $this->assertSame('first message', $messages[0]['message']);
        $this->assertSame('second message', $messages[1]['message']);
        $this->assertEqualsWithDelta(time(), $messages[0]['time'], 10);

        // The connection must remain usable after the blocking capture.
        $this->redis->set('pu-pubsub-after', 'ok');
        $this->assertSame('ok', Helpers::mixedToString($this->redis->get('pu-pubsub-after')));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function ajaxJson(): array {
        return json_decode($this->dashboard->ajax(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @throws Exception
     */
    public function testPubSubAjaxStats(): void {
        Request::setGet('db', 10);
        Request::setGet('pubsub', '');
        $this->setCsrfToken();

        $stats = $this->ajaxJson();

        $this->assertArrayHasKey('channels', $stats);
        $this->assertArrayHasKey('patterns', $stats);
    }

    /**
     * @throws Exception
     */
    public function testPubSubAjaxSubscribeWithInvalidCsrf(): void {
        Request::setGet('db', 10);
        Request::setGet('pubsub', '');
        Request::setGet('subscribe', '');
        $this->setCsrfToken(false);

        $this->assertSame('Invalid CSRF token.', $this->ajaxJson()['error']);
    }

    /**
     * @throws Exception
     */
    public function testProfilerAjaxWithInvalidCsrf(): void {
        Request::setGet('db', 10);
        Request::setGet('profiler', '');
        $this->setCsrfToken(false);

        $this->assertSame('Invalid CSRF token.', $this->ajaxJson()['error']);
    }

    /**
     * @throws Exception
     */
    public function testPubSubAjaxPublishWithInvalidCsrf(): void {
        Request::setGet('db', 10);
        Request::setGet('pubsub', '');
        Request::setPost('publish', '1');
        Request::setPost('channel', 'pu-pubsub-ajax');
        Request::setPost('message', 'hi');
        $this->setCsrfToken(false);

        $this->assertSame('Invalid CSRF token.', $this->ajaxJson()['error']);
    }

    /**
     * @throws Exception
     */
    public function testPubSubAjaxPublish(): void {
        Request::setGet('db', 10);
        Request::setGet('pubsub', '');
        Request::setPost('publish', '1');
        Request::setPost('channel', 'pu-pubsub-ajax');
        Request::setPost('message', 'hi');
        $this->setCsrfToken();

        $this->assertIsInt($this->ajaxJson()['receivers'] ?? null);
    }

    /**
     * @throws Exception
     */
    public function testPubSubAjaxPublishRequiresChannel(): void {
        Request::setGet('db', 10);
        Request::setGet('pubsub', '');
        Request::setPost('publish', '1');
        Request::setPost('channel', '');
        Request::setPost('message', 'hi');
        $this->setCsrfToken();

        $this->assertSame('Channel name is required.', $this->ajaxJson()['error']);
    }

    /**
     * @throws Exception
     * @throws Throwable
     */
    public function testConsoleCommand(): void {
        $this->assertSame('OK', Helpers::mixedToString($this->redis->consoleCommand(['SET', 'pu-console-key', 'hello'])));
        $this->assertSame('hello', Helpers::mixedToString($this->redis->consoleCommand(['GET', 'pu-console-key'])));
        $this->assertSame('string', Helpers::mixedToString($this->redis->consoleCommand(['TYPE', 'pu-console-key'])));
        $this->assertIsInt($this->redis->consoleCommand(['APPEND', 'pu-console-key', '!']));

        $this->redis->consoleCommand(['RPUSH', 'pu-console-list', 'a', 'b']);
        $list = $this->redis->consoleCommand(['LRANGE', 'pu-console-list', '0', '-1']);
        $this->assertSame(['a', 'b'], $list);

        $this->assertSame('PONG', Helpers::mixedToString($this->redis->consoleCommand(['PING'])));
        $this->assertIsArray($this->redis->consoleCommand(['SLOWLOG', 'GET', '1']));
        $this->assertStringContainsString('redis_version', Helpers::mixedToString($this->redis->consoleCommand(['INFO', 'server'])));
    }

    /**
     * In a cluster every key can be on another node.
     *
     * @throws Exception|Throwable
     */
    public function testConsoleCommandsWithTheKeyAfterASubcommand(): void {
        $this->skipBelowRedis('5.0', 'Streams');
        $this->skipOnDragonfly('MEMORY USAGE and OBJECT the same as Redis');

        foreach (range(1, 8) as $i) {
            $key = 'pu-console-route-'.$i;
            $this->redis->consoleCommand(['XADD', $key, '1-1', 'a', 'b']);

            $this->assertSame('OK', Helpers::mixedToString($this->redis->consoleCommand(['XGROUP', 'CREATE', $key, 'group', '0'])));
            $this->assertIsArray($this->redis->consoleCommand(['XINFO', 'STREAM', $key]));
            $this->assertIsInt($this->redis->consoleCommand(['MEMORY', 'USAGE', $key]));
            $this->assertSame('stream', $this->redis->consoleCommand(['OBJECT', 'ENCODING', $key]));
            $this->assertSame($key, $this->redis->consoleCommand(['EVAL', 'return KEYS[1]', '1', $key]));

            if ($this->redis->checkModule('ReJSON')) {
                $this->assertSame('OK', Helpers::mixedToString($this->redis->consoleCommand(['JSON.SET', $key.'-json', '$', '{"a":1}'])));
            }
        }
    }

    /**
     * @throws Exception
     *
     * @throws Throwable
     */
    public function testConsoleUnknownCommand(): void {
        $this->expectException(Exception::class);
        $this->redis->consoleCommand(['NOTAREALCOMMAND']);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function consoleAjax(string $command): array {
        Request::setGet('db', 10);
        Request::setGet('console', '');
        Request::setPost('command', $command);

        return $this->ajaxJson();
    }

    /**
     * @throws Exception
     */
    public function testConsoleAjaxWithInvalidCsrf(): void {
        $this->setCsrfToken(false);

        $this->assertSame('Invalid CSRF token.', $this->consoleAjax('PING')['error']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleAjaxExecutesCommands(): void {
        $this->setCsrfToken();

        $this->assertSame('OK', $this->consoleAjax('SET pu-console-ajax "hi there"')['output']);
        $this->assertSame('hi there', $this->consoleAjax('GET pu-console-ajax')['output']);

        $response = $this->consoleAjax('PING');
        $this->assertSame('PONG', $response['output']);
        $this->assertArrayNotHasKey('tab', $response);
    }

    /**
     * @throws Exception
     */
    public function testConsoleAjaxRejectsEmptyCommand(): void {
        $this->setCsrfToken();

        $this->assertSame('Empty command.', $this->consoleAjax('   ')['error']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleAjaxBlockedCommandSuggestsTab(): void {
        $this->setCsrfToken();

        $response = $this->consoleAjax('MONITOR');
        $this->assertStringContainsString('not allowed', (string) $response['error']);
        $this->assertStringContainsString('tab=profiler', (string) $response['tab']['url']);
        $this->assertStringContainsString('Profiler', (string) $response['tab']['label']);

        $this->assertStringContainsString('tab=pubsub', (string) $this->consoleAjax('psubscribe news.*')['tab']['url']);

        $response = $this->consoleAjax('SHUTDOWN');
        $this->assertStringContainsString('not allowed', (string) $response['error']);
        $this->assertArrayNotHasKey('tab', $response); // there is no tab to send the user to
    }

    /**
     * @throws Exception
     */
    public function testConsoleAjaxAllowedCommandSuggestsTab(): void {
        $this->setCsrfToken();

        $response = $this->consoleAjax('SLOWLOG GET');

        $this->assertArrayHasKey('output', $response);
        $this->assertArrayNotHasKey('error', $response);
        $this->assertStringContainsString('tab=slowlog', (string) $response['tab']['url']);
        $this->assertStringContainsString('Slow Log', (string) $response['tab']['label']);
    }

    /**
     * @throws Exception
     */
    #[DataProvider('dangerousCommandProvider')]
    public function testConsoleBlocksCommandsThatReachPastTheKeyspace(string $command): void {
        $this->setCsrfToken();

        $response = $this->consoleAjax($command);

        $this->assertStringContainsString('not allowed', (string) $response['error']);
        $this->assertArrayNotHasKey('output', $response);
    }

    /**
     * @return Iterator<string, array{0: string}>
     */
    public static function dangerousCommandProvider(): Iterator {
        yield 'lua' => ['EVAL "return 1" 0'];
        yield 'a cached script' => ['EVALSHA e0e1f9fabfc9d4800c877a703b823ac0578ff831 0'];
        yield 'a read-only script' => ['EVAL_RO "return 1" 0'];
        yield 'script loading' => ['SCRIPT LOAD "return 1"'];
        yield 'loading a function library' => ['FUNCTION LOAD "#!lua name=pu"'];
        yield 'loading a module' => ['MODULE LOAD /tmp/pu.so'];
        yield 'loading it with a configuration' => ['MODULE LOADEX /tmp/pu.so'];
        yield 'a scheduled script of KeyDB' => ['KEYDB.CRON pu SINGLE 1 "return 1" 0'];
        yield 'unloading one' => ['MODULE UNLOAD pu'];
        yield 'a name ended with a null byte' => ["MODULE LOAD\0pu /tmp/pu.so"];
        yield 'moving the database file' => ['CONFIG SET dir /tmp'];
        yield 'renaming the database file' => ['config set maxmemory-samples 5 DbFilename pu.rdb'];
        yield 'a subcommand ended with a null byte' => ["CONFIG SET\0pu dir /tmp"];
        yield 'a parameter ended with a null byte' => ["CONFIG SET dir\0pu /tmp"];
        yield 'replication' => ['REPLICAOF NO ONE'];
        yield 'replication, the old name' => ['SLAVEOF NO ONE'];
        yield 'replication of Dragonfly' => ['ADDREPLICAOF NO ONE'];
        yield 'turning replies off, the console would wait forever' => ['CLIENT REPLY OFF'];
    }

    /**
     * @throws Exception
     */
    #[DataProvider('inspectionCommandProvider')]
    public function testConsoleAllowsCommandsThatAreNotBlocked(string $command, string $since): void {
        $this->skipBelowRedis($since, $command);

        if ($command === 'FUNCTION LIST') {
            $this->skipOnDragonfly($command);
        }

        $this->setCsrfToken();

        $response = $this->consoleAjax($command);

        $this->assertArrayHasKey('output', $response);
        $this->assertArrayNotHasKey('error', $response);
    }

    /**
     * @return Iterator<string, array{0: string, 1: string}>
     */
    public static function inspectionCommandProvider(): Iterator {
        yield 'reading the config' => ['CONFIG GET maxmemory', '2.0'];
        yield 'writing the config' => ['CONFIG SET slowlog-max-len 128', '2.2'];
        yield 'looking for a script' => ['SCRIPT EXISTS e0e1f9fabfc9d4800c877a703b823ac0578ff831', '2.6'];
        yield 'listing modules' => ['MODULE LIST', '4.0'];
        yield 'listing functions' => ['FUNCTION LIST', '7.0'];
    }

    /**
     * @throws Exception
     */
    public function testConsoleBlocksExtraCommandsFromTheConfig(): void {
        putenv('PCA_REDISOPTIONS_BLOCKEDCOMMANDS=["CONFIG SET"]');
        Config::reset();

        $this->setCsrfToken();

        $this->assertStringContainsString('not allowed', (string) $this->consoleAjax('CONFIG SET maxmemory 0')['error']);
        $this->assertArrayHasKey('output', $this->consoleAjax('CONFIG GET maxmemory')); // Only the subcommand is refused.
    }

    /**
     * @throws Exception
     */
    public function testConfiguredBlockedCommandsIgnoreCaseAndPadding(): void {
        putenv('PCA_REDISOPTIONS_BLOCKEDCOMMANDS=["  config set  "]');
        Config::reset();

        $this->setCsrfToken();

        $this->assertStringContainsString('not allowed', (string) $this->consoleAjax('CONFIG SET maxmemory 0')['error']);
    }

    /**
     * @throws Exception
     */
    public function testConfiguredBlockedCommandsSkipNonStringEntries(): void {
        putenv('PCA_REDISOPTIONS_BLOCKEDCOMMANDS=["CONFIG SET",123,null]'); // Without the filter these would be a TypeError.
        Config::reset();

        $this->setCsrfToken();

        $this->assertStringContainsString('not allowed', (string) $this->consoleAjax('CONFIG SET maxmemory 0')['error']);
    }

    /**
     * @throws Exception|JsonException
     */
    public function testConsoleCanBeTurnedOff(): void {
        putenv('PCA_CONSOLE=false');
        Config::reset();

        $this->setCsrfToken();
        $this->assertSame('The console is disabled.', $this->consoleAjax('PING')['error']);

        Request::setGet('tab', 'console');
        $rendered = (new RedisDashboard(new Template(), $this->client))->dashboard();

        $this->assertStringNotContainsString('>Console<', $rendered);
    }

    /**
     * @throws Exception
     */
    public function testConsoleHistory(): void {
        @unlink($this->consoleHistoryFile());

        $this->setCsrfToken();

        foreach (['PING', 'DBSIZE', 'DBSIZE'] as $command) {
            $this->consoleAjax($command);
        }

        Request::unsetPost('command');
        Request::setGet('history', '');

        $this->assertSame(['PING', 'DBSIZE'], $this->ajaxJson()['history']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleHistoryWithInvalidCsrf(): void {
        Request::setGet('db', 10);
        Request::setGet('console', '');
        Request::setGet('history', '');
        $this->setCsrfToken(false);

        $this->assertSame('Invalid CSRF token.', $this->ajaxJson()['error']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleParsesQuotesAndEscapes(): void {
        $this->setCsrfToken();

        $this->assertSame('OK', $this->consoleAjax('SET pu-console-quote "hello world"')['output']);
        $this->assertSame('hello world', $this->consoleAjax('GET pu-console-quote')['output']);

        $this->assertSame('OK', $this->consoleAjax('SET pu-console-esc "a\nb"')['output']);
        $this->assertSame("a\nb", $this->consoleAjax('GET pu-console-esc')['output']);

        $this->consoleAjax('SET pu-console-dq "a\"b"');
        $this->assertSame('a"b', $this->consoleAjax('GET pu-console-dq')['output']);

        $this->consoleAjax("SET pu-console-sq 'a\\nb'");
        $this->assertSame('a\nb', $this->consoleAjax('GET pu-console-sq')['output']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleFormatsOutput(): void {
        $this->setCsrfToken();

        $this->consoleAjax('DEL pu-console-counter');
        $this->assertSame('(integer) 1', $this->consoleAjax('INCR pu-console-counter')['output']);

        $this->consoleAjax('DEL pu-console-missing');
        $this->assertSame('(nil)', $this->consoleAjax('GET pu-console-missing')['output']);

        $this->consoleAjax('DEL pu-console-list');
        $this->consoleAjax('RPUSH pu-console-list a b');
        $this->assertSame("1) \"a\"\n2) \"b\"", $this->consoleAjax('LRANGE pu-console-list 0 -1')['output']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleEmptyKeyName(): void {
        if (self::$is_cluster) {
            $this->markTestSkipped('A cluster cannot route an empty key name.');
        }

        $this->setCsrfToken();

        $this->assertSame('OK', $this->consoleAjax('SET "" pu-empty-name')['output']);
        $this->assertSame('pu-empty-name', $this->consoleAjax('GET ""')['output']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleBlocklistIsCaseInsensitive(): void {
        $this->setCsrfToken();

        $this->assertStringContainsString('not allowed', (string) $this->consoleAjax('subscribe ch')['error']);
    }

    /**
     * @throws Exception
     */
    public function testExportAndImport(): void {
        $keys_to_test = [
            'pu:test:key1' => ['value' => 'simple-value', 'ttl' => 120],
            'pu:test:key2' => ['value' => 'no-expire-value', 'ttl' => -1],
            'pu:test:key3' => ['value' => '{"json": "data"}', 'ttl' => 300],
        ];

        $export_keys_array = [];

        foreach ($keys_to_test as $key => $data) {
            $this->redis->set($key, $data['value']);

            if ($data['ttl'] > 0) {
                $this->redis->expire($key, $data['ttl']);
            }

            $export_keys_array[] = ['key' => $key, 'info' => ['ttl' => $this->redis->ttl($key)]];
        }

        $exported_json = Helpers::export(
            $export_keys_array,
            'redis_backup',
            fn (string $key): string => bin2hex($this->redis->dump($key)),
            true
        );

        $this->redis->flushDatabase();

        foreach (array_keys($keys_to_test) as $key) {
            $this->assertSame(0, $this->redis->exists($key));
        }

        $tmp_file_path = tempnam(sys_get_temp_dir(), 'pu-');
        file_put_contents($tmp_file_path, $exported_json);

        Request::setFile('import', [
            'name'     => 'test_import.json',
            'type'     => 'application/json',
            'tmp_name' => $tmp_file_path,
            'error'    => UPLOAD_ERR_OK,
            'size'     => filesize($tmp_file_path),
        ]);

        Http::stopRedirect();

        Helpers::import(
            function (string $key): bool {
                $exists = $this->redis->exists($key);

                return is_int($exists) && $exists > 0;
            },
            function (string $key, string $value, int $ttl): bool {
                return $this->redis->restoreKeys($key, $ttl * 1000, hex2bin($value));
            },
            true
        );

        foreach ($keys_to_test as $key => $data) {
            $this->assertSame(1, $this->redis->exists($key));
            $this->assertSame($data['value'], $this->redis->get($key));

            $restored_ttl = $this->redis->ttl($key);

            if ($data['ttl'] === -1) {
                $this->assertSame(-1, $restored_ttl);
            } else {
                $this->assertGreaterThan(0, $restored_ttl);
                $this->assertLessThanOrEqual($data['ttl'], $restored_ttl);
            }
        }

        unlink($tmp_file_path);
    }

    /**
     * @param array<string, string> $filters
     *
     * @return array<int, string>
     *
     * @throws Exception
     */
    private function filteredKeys(array $filters): array {
        Request::get($filters);
        $keys = $this->dashboard->getAllKeys();
        sort($keys);

        return $keys;
    }

    /**
     * @throws Exception
     */
    public function testKeyFilters(): void {
        $this->redis->set('pu-filter:small', 'x');
        $this->redis->set('pu-filter:big', str_repeat('x', 5000));
        $this->redis->set('pu-filter:ttl', 'x');
        $this->redis->expire('pu-filter:ttl', 60);
        $this->redis->rpush('pu-filter:list', 'a', 'b');
        $this->redis->set('pu-filter*star', 'x');
        $this->redis->set('other:pu-filter', 'x');

        $this->assertSame(['pu-filter*star', 'pu-filter:big', 'pu-filter:list', 'pu-filter:small', 'pu-filter:ttl'], $this->filteredKeys(['s' => 'pu-filter', 'match' => 'prefix']));
        // A glob character is matched literally in the prefix mode.
        $this->assertSame(['pu-filter*star'], $this->filteredKeys(['s' => 'pu-filter*', 'match' => 'prefix']));
        $this->assertSame(['pu-filter:big', 'pu-filter:small'], $this->filteredKeys(['s' => '^pu-filter:(big|small)$', 'match' => 'regex']));
        $this->assertSame(['pu-filter:list'], $this->filteredKeys(['s' => 'pu-filter', 'type' => 'list']));
        $this->assertSame(['pu-filter:ttl'], $this->filteredKeys(['s' => 'pu-filter', 'expin' => '120']));
        $this->assertNotContains('pu-filter:ttl', $this->filteredKeys(['s' => 'pu-filter', 'noexp' => '1']));
        $this->assertSame(['pu-filter:big'], $this->filteredKeys(['s' => 'pu-filter:', 'minsize' => '1000']));
    }

    /**
     * @throws Exception
     */
    public function testDeleteMatchingKeys(): void {
        for ($i = 0; $i < 5; $i++) {
            $this->redis->set('pu-bulk:'.$i, 'x');
        }

        $this->redis->set('pu-keep', 'x');
        Request::get(['s' => 'pu-bulk:', 'match' => 'prefix']);

        $message = (string) $this->callPrivate($this->dashboard, 'deleteMatchingKeys');

        $this->assertStringContainsString('5 matching keys have been deleted', $message);
        $this->assertSame(0, $this->redis->exists('pu-bulk:0'));
        $this->assertSame(1, $this->redis->exists('pu-keep'));
    }

    /**
     * With SCAN, the filters must find matches across the whole keyspace, not only in the first scanned batch.
     *
     * @throws Exception
     */
    public function testKeyFiltersWithScan(): void {
        putenv('PCA_REDISOPTIONS_SCANSIZE=3');
        Config::reset();

        try {
            for ($i = 0; $i < 10; $i++) {
                $this->redis->set('pu-scan:'.$i, 'x');
            }

            for ($i = 0; $i < 20; $i++) {
                $this->redis->set('pu-other:'.$i, 'x');
            }

            $this->redis->rpush('pu-scan:list', 'a');

            $partial = new ReflectionProperty($this->dashboard, 'scan_partial');

            // Three matches, the scan size, even though most scanned keys do not match.
            $this->assertCount(3, $this->filteredKeys(['s' => '^pu-scan:\\d$', 'match' => 'regex']));
            $this->assertTrue($partial->getValue($this->dashboard));

            $this->assertSame(['pu-scan:list'], $this->filteredKeys(['type' => 'list']));
            $this->assertFalse($partial->getValue($this->dashboard));

            // Deleting covers every match, not only the listed ones.
            Request::get(['s' => '^pu-scan:\\d$', 'match' => 'regex']);
            $message = (string) $this->callPrivate($this->dashboard, 'deleteMatchingKeys');

            $this->assertStringContainsString('10 matching keys have been deleted', $message);
            $this->assertSame(1, $this->redis->exists('pu-scan:list'));
            $this->assertSame(1, $this->redis->exists('pu-other:0'));
        } finally {
            putenv('PCA_REDISOPTIONS_SCANSIZE');
            Config::reset();
        }
    }

    /**
     * Read a namespace level the way the browser does, request after request until the cursor is '0'.
     *
     * @return array{namespaces: array<string, array<string, mixed>>, direct: int, keys: array<int, string>, requests: int}
     *
     * @throws Exception
     */
    private function readNamespace(string $prefix): array {
        $level = ['namespaces' => [], 'direct' => 0, 'keys' => [], 'requests' => 0];
        $cursor = '0';

        do {
            $data = $this->dashboard->namespaceStep($prefix, $cursor, 500);
            $cursor = $data['cursor'];
            $level['requests']++;
            $level['direct'] += $data['direct']['count'];
            array_push($level['keys'], ...array_column($data['keys'], 0));

            foreach ($data['namespaces'] as $namespace) {
                $known = $level['namespaces'][$namespace['name']] ?? ['count' => 0, 'nested' => false];
                $level['namespaces'][$namespace['name']] = ['count' => $known['count'] + $namespace['count'], 'nested' => $known['nested'] || $namespace['nested']];
            }
        } while ($cursor !== '0');

        ksort($level['namespaces']);
        sort($level['keys']);

        return $level;
    }

    /**
     * @throws Exception
     */
    public function testNamespaceView(): void {
        for ($i = 0; $i < 6; $i++) {
            $this->redis->set('pu-ns:user:'.$i, 'x');
        }

        $this->redis->set('pu-ns:cache:page:1', str_repeat('x', 100));
        $this->redis->rpush('pu-ns:queue', 'a');
        $this->redis->set('pu-ns:config', 'x');

        // Valkey can return a few keys in one SCAN, with these they are spread over more of them.
        for ($i = 0; $i < 100; $i++) {
            $this->redis->set('pu-other:'.$i, 'x');
        }

        $expected = [
            'cache' => ['count' => 1, 'nested' => true],
            'user'  => ['count' => 6, 'nested' => false],
        ];

        $level = $this->readNamespace('pu-ns');
        $this->assertSame($expected, $level['namespaces']);
        $this->assertSame(['pu-ns:config', 'pu-ns:queue'], $level['keys']);

        // With SCAN, in requests of two keys, the sums are the same.
        putenv('PCA_REDISOPTIONS_SCANSIZE=1000');
        Config::reset();
        (new ReflectionProperty($this->dashboard, 'namespace_batch'))->setValue($this->dashboard, 2);

        try {
            $level = $this->readNamespace('pu-ns');
            $this->assertSame($expected, $level['namespaces']);
            $this->assertSame(2, $level['direct']);
            $this->assertGreaterThan(1, $level['requests']);

            // The search and the filters apply on every level.
            Request::get(['type' => 'list']);
            $this->assertSame(['pu-ns:queue'], $this->readNamespace('pu-ns')['keys']);
            $this->assertSame([], $this->readNamespace('pu-ns')['namespaces']);

            Request::get(['s' => '*user:[0-2]']); // a glob is the whole pattern, like in the table view
            $this->assertSame(['user' => ['count' => 3, 'nested' => false]], $this->readNamespace('pu-ns')['namespaces']);

            // Deleting takes the same keys, the other namespaces stay.
            Request::get([]);
            $deleted = 0;
            $cursor = '0';

            do {
                $step = $this->callPrivate($this->dashboard, 'deleteNamespaceStep', 'pu-ns:user', $cursor);
                $cursor = $step['cursor'];
                $deleted += $step['deleted'];
            } while ($cursor !== '0');

            $this->assertSame(6, $deleted);
            $this->assertSame(0, $this->redis->exists('pu-ns:user:0'));
            $this->assertSame(1, $this->redis->exists('pu-ns:cache:page:1'));
            $this->assertSame(['cache'], array_keys($this->readNamespace('pu-ns')['namespaces']));
        } finally {
            putenv('PCA_REDISOPTIONS_SCANSIZE');
            Config::reset();
        }
    }

    /**
     * @throws Exception
     */
    public function testMemoryUsage(): void {
        $this->redis->set('pu-mem:small', 'x');
        $this->redis->set('pu-mem:big', str_repeat('x', 5000));

        $sizes = $this->redis->memoryUsage(['pu-mem:small', 'pu-mem:gone', 'pu-mem:big']);

        // A removed key is left out, the others keep their order.
        $this->assertSame(['pu-mem:small', 'pu-mem:big'], array_keys($sizes));
        $this->assertGreaterThan($sizes['pu-mem:small'], $sizes['pu-mem:big']);
        $this->assertSame($this->redis->pipelineKeys(['pu-mem:big'])['pu-mem:big']['size'], $sizes['pu-mem:big']);

        // A cluster reads the sizes from the key info, where a removed key has TTL -2.
        $this->assertSame(['pu-mem:big'], array_keys($this->callPrivate($this->redis, 'existingSizes', $this->redis->pipelineKeys(['pu-mem:gone', 'pu-mem:big']))));

        // Nor does it pass a filter it would match with its size of 0.
        Request::get(['maxsize' => '100']);
        $this->assertFalse($this->callPrivate($this->dashboard, 'metaMatches', $this->redis->pipelineKeys(['pu-mem:gone'])['pu-mem:gone'] ?? null, $this->dashboard->keyFilters()));
    }

    /**
     * @throws Exception
     */
    public function testCommandsData(): void {
        $commandstats = [
            'cmdstat_get'        => ['calls' => '100', 'usec' => '300', 'rejected_calls' => '0', 'failed_calls' => '0'],
            'cmdstat_config|set' => ['calls' => '4', 'usec' => '8', 'rejected_calls' => '0', 'failed_calls' => '1'],
        ];
        $stats = ['keyspace_hits' => 90, 'keyspace_misses' => 10, 'total_commands_processed' => 104, 'total_error_replies' => 3];

        $data = $this->dashboard->commandsData($stats, $commandstats, ['errorstat_ERR' => ['count' => '3']], null);
        $this->assertSame(['get', 'config set'], array_column($data['commands'], 'name'));
        $this->assertEqualsWithDelta(3.0, $data['commands'][0]['average'], 0.001); // usec / calls
        $this->assertEqualsWithDelta(90.0, $data['keyspace']['ratio'], 0.001);
        $this->assertNull($data['keyspace']['recent']);
        $this->assertSame(['ERR' => 3], $data['errors']['types']);
        $this->assertSame(['rejected' => false, 'failed' => true], $data['columns']);
        $this->assertSame(0, $data['idle']); // nothing to compare with yet

        // Since the previous refresh: the busiest command first, the idle one counted.
        $data = $this->dashboard->commandsData($stats, $commandstats, [], ['cmdstat_get' => 0.0, 'cmdstat_config|set' => 2.0, 'keyspace_hits' => 3.0, 'keyspace_misses' => 1.0]);
        $this->assertSame(['config set', 'get'], array_column($data['commands'], 'name'));
        $this->assertEqualsWithDelta(100.0, $data['commands'][0]['share'], 0.001);
        $this->assertSame(1, $data['idle']);
        $this->assertEqualsWithDelta(75.0, $data['keyspace']['recent'], 0.001);
    }

    /**
     * @throws ReflectionException
     */
    public function testServerVersion(): void {
        $version = fn (array $info): string => $this->callPrivate($this->dashboard, 'getVersionAndMode', ['redis_version' => '8.10.0', 'redis_mode' => 'standalone'] + $info)[0];

        $this->assertSame('8.10.0', $version([]));
        $this->assertSame('Valkey 9.0.1 (Redis 8.10.0)', $version(['valkey_version' => '9.0.1']));
        $this->assertSame('Dragonfly 1.30.0 (Redis 8.10.0)', $version(['dragonfly_version' => 'df-v1.30.0']));
        $this->assertSame('KeyDB 8.10.0', $version(['executable' => '/usr/bin/keydb-server']));
    }

    /**
     * @throws Exception
     */
    public function testDragonfly(): void {
        if (!isset($this->redis->getInfo('server')['dragonfly_version'])) {
            $this->markTestSkipped('Not running on Dragonfly.');
        }

        $this->redis->set('pu-df:key', 'value');
        $this->assertSame('', $this->redis->keyEncoding('pu-df:key'));
        $this->assertTrue($this->redis->checkModule('ReJSON'));
        $this->assertStringStartsWith('Dragonfly ', $this->callPrivate($this->dashboard, 'getVersionAndMode', $this->redis->getInfo('server'))[0]);
        $this->assertIsInt($this->callPrivate($this->dashboard, 'configValue', 'slowlog-max-len'));
        $this->assertArrayHasKey('tab_error', $this->callPrivate($this->dashboard, 'hotkeysTab'));

        Request::get(['db' => 10, 'tab' => 'latency']);
        $this->assertStringContainsString('Dragonfly has no latency monitor', $this->dashboard->dashboard());

        // KEYS stops at its limit, every key has to be listed.
        for ($i = 0; $i < 9000; $i++) {
            $this->redis->set('pu-df:many:'.$i, 'x');
        }

        Request::get(['db' => 10]);
        $this->assertCount(9001, array_unique($this->dashboard->getAllKeys()));
    }

    public function testServerFeatures(): void {
        $server = ['version' => '6.2.0', 'policy' => 'noeviction', 'keys' => true, 'memory' => true, 'hash_ttl' => false, 'latency_threshold' => 0, 'json' => false, 'vectorset' => false];
        $available = fn (array $server): array => array_column($this->dashboard->serverFeatures($server), 'available', 'label');

        $old = $available($server);
        $this->assertFalse($old['Browsing without touching']);
        $this->assertTrue($old['Type filter in SCAN']);
        $this->assertFalse($old['Hot keys by use']);
        $this->assertFalse($old['Latency monitor']);

        $dragonfly = $available(['version' => '7.4.0', 'dragonfly' => true] + $server);
        $this->assertFalse($dragonfly['Browsing without touching']);
        $this->assertFalse($dragonfly['Latency percentiles']);
        $this->assertTrue($dragonfly['Type filter in SCAN']);

        $new = $available(['version' => '8.0.0', 'policy' => 'allkeys-lfu', 'hash_ttl' => true, 'latency_threshold' => 100, 'json' => true, 'vectorset' => true] + $server);
        $this->assertNotContains(false, $new);
    }

    /**
     * @throws Exception
     */
    public function testCommandsClientsAndMoreInfoTabs(): void {
        $tabs = ['commands' => 'Hide idle commands', 'clients' => 'Filter by address, name, user or command', 'moreinfo' => 'Detected features'];

        foreach ($tabs as $tab => $text) {
            Request::get(['db' => 10, 'tab' => $tab]);
            $this->assertStringContainsString($text, $this->dashboard->dashboard(), $tab);
        }

        // The Commands tab reloads only its table.
        Request::get(['db' => 10, 'tab' => 'commands', 'ajax' => '', 'commands' => '']);
        $table = $this->dashboard->ajax();
        $this->assertStringContainsString('Keyspace', $table);
        $this->assertStringNotContainsString('Hide idle commands', $table);
    }

    /**
     * @throws ReflectionException
     */
    public function testClusterScanCursor(): void {
        $this->assertSame([0, '0'], $this->callPrivate($this->redis, 'splitClusterCursor', '0'));
        $this->assertSame([2, '1536'], $this->callPrivate($this->redis, 'splitClusterCursor', '2:1536'));

        $this->assertSame('1:77', $this->callPrivate($this->redis, 'clusterCursor', 1, '77', 3));
        $this->assertSame('2:0', $this->callPrivate($this->redis, 'clusterCursor', 1, '0', 3)); // the next master
        $this->assertSame('0', $this->callPrivate($this->redis, 'clusterCursor', 2, '0', 3)); // all done
    }

    /**
     * @throws Exception
     */
    public function testNamespaceViewSkipsTheKeyList(): void {
        Request::get(['view' => 'namespaces', 'tab' => 'keys']);
        $data = $this->callPrivate($this->dashboard, 'keysTab');

        $this->assertSame([], $data['keys']);
        $this->assertNull($data['key_filters']['matching']);
        $this->assertSame($data['all_keys'], $data['namespace_total']);

        Request::setGet('s', 'pu-');
        $this->assertNull($this->callPrivate($this->dashboard, 'keysTab')['namespace_total']);
    }

    /**
     * @throws Exception
     */
    public function testBinaryValueCannotBeEdited(): void {
        $key = 'pu-binary';
        $this->redis->set($key, "\x00\x01\xff\xfe binary \x80");

        Request::get(['db' => 10, 'view' => 'key', 'key' => $key]);
        $view = $this->dashboard->ajax();

        $this->assertStringContainsString('Binary value, it cannot be edited as text.', $view);

        Request::get(['db' => 10, 'form' => 'edit', 'key' => $key]);
        $form = (string) $this->callPrivate($this->dashboard, 'form');

        $this->assertStringContainsString('This value is binary data', $form);
        $this->assertStringNotContainsString('<textarea', $form);
    }

    /**
     * The key list reads HLEN, SCARD, ... for its columns, which would reset the idle time of every listed key.
     *
     * @throws Exception
     */
    public function testBrowsingDoesNotTouchKeys(): void {
        $this->skipOnDragonfly('CLIENT NO-TOUCH');

        $version = (string) ($this->redis->getInfo('server')['redis_version'] ?? '0');

        if (self::$is_cluster || version_compare($version, '7.2.0', '<')) {
            self::markTestSkipped('CLIENT NO-TOUCH requires Redis >= 7.2 (checked on a single node), the server runs '.$version.'.');
        }

        $info = $this->redis instanceof Predis ? $this->redis->executeRaw(['CLIENT', 'INFO']) : $this->redis->rawCommand('CLIENT', 'INFO');

        $this->assertMatchesRegularExpression('/\bflags=\S*T/', (string) $info);
    }

    public function testKeyPattern(): void {
        $this->assertSame('user:{id}:posts', $this->dashboard->keyPattern('user:12:posts', ':'));
        $this->assertSame('doc:{uuid}', $this->dashboard->keyPattern('doc:550e8400-e29b-41d4-a716-446655440000', ':'));
        $this->assertSame('session:{hash}', $this->dashboard->keyPattern('session:'.md5('x'), ':'));
        $this->assertSame('log:{date}:{id}', $this->dashboard->keyPattern('log:2026-11-23:7', ':'));
        // Letters glued to a number are part of a name, not an id.
        $this->assertSame('page2:v3', $this->dashboard->keyPattern('page2:v3', ':'));
        $this->assertSame('cache.{id}', $this->dashboard->keyPattern('cache.15', ':'));
        // 16 digits are a hash, not an id.
        $this->assertSame('token:{hash}', $this->dashboard->keyPattern('token:1234567890123456', ':'));
    }

    /**
     * @throws Exception
     */
    public function testPipelineAccessMode(): void {
        $this->skipOnDragonfly('OBJECT');

        $this->redis->set('pu-access', 'x');

        $info = $this->redis->pipelineKeys(['pu-access'], true)['pu-access'];

        $this->assertArrayHasKey('freq', $info);
        $this->assertArrayHasKey('idle', $info);
        // One of the two is tracked, depending on the maxmemory-policy.
        $this->assertTrue(is_int($info['freq']) || is_int($info['idle']));
        $this->assertArrayNotHasKey('freq', $this->redis->pipelineKeys(['pu-access'])['pu-access']);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisTabStreamsTheSampleWithPatterns(): void {
        for ($i = 0; $i < 30; $i++) {
            $this->redis->set('pu-pattern:user:'.$i, str_repeat('x', 10 + $i));
        }

        Request::get(['db' => 10, 'tab' => 'analysis', 'analyze' => '1', 'pattern' => 'pu-pattern:*', 'sample' => '1000']);
        $data = $this->callPrivate($this->dashboard, 'analysisTab');

        $this->assertIsArray($data);
        $this->assertSame(30, $data['analysis']['summary']['scanned']);
        $this->assertSame('pu-pattern:user:{id}', $data['analysis']['patterns'][0]['name']);
        $this->assertSame(30, $data['analysis']['patterns'][0]['count']);
        // The scan saw every matching key, so nothing is estimated.
        $this->assertEqualsWithDelta(1.0, $data['analysis']['scale'], PHP_FLOAT_EPSILON);
        $this->assertArrayHasKey('encoding', $data['analysis']['top_memory'][0]);
    }

    /**
     * @throws Exception
     */
    public function testAnalysisSampleSmallerThanTheMatches(): void {
        for ($i = 0; $i < 300; $i++) {
            $this->redis->set('pu-sampled:'.$i, 'x');
        }

        Request::get(['db' => 10, 'tab' => 'analysis', 'analyze' => '1', 'pattern' => 'pu-sampled:*', 'sample' => '100']);
        $data = $this->callPrivate($this->dashboard, 'analysisTab');

        $this->assertIsArray($data);
        $this->assertSame(100, $data['analysis']['summary']['scanned']);
        // A slice of the keys that match a pattern cannot be scaled to the database.
        $this->assertNull($data['analysis']['scale']);
    }

    /**
     * @throws Exception
     */
    public function testSampleSizeDefaultLimit(): void {
        Request::get(['db' => 10, 'sample' => '2000000']);

        $this->assertSame(500_000, $this->callPrivate($this->dashboard, 'sampleForm')['sample_size']);
    }

    /**
     * @throws Exception
     */
    public function testSampleSizeConfiguredLimit(): void {
        putenv('PCA_REDISOPTIONS_MAXSAMPLE=1000000');
        Config::reset();

        try {
            Request::get(['db' => 10, 'sample' => '900000']);
            $this->assertSame(900_000, $this->callPrivate($this->dashboard, 'sampleForm')['sample_size']);

            Request::setGet('sample', '2000000');
            $this->assertSame(1_000_000, $this->callPrivate($this->dashboard, 'sampleForm')['sample_size']);
        } finally {
            putenv('PCA_REDISOPTIONS_MAXSAMPLE');
            Config::reset();
        }
    }

    /**
     * @throws Exception
     */
    public function testHotKeysTab(): void {
        $this->skipOnDragonfly('OBJECT');

        for ($i = 0; $i < 10; $i++) {
            $this->redis->set('pu-hot:item:'.$i, 'x');
        }

        Request::get(['db' => 10, 'tab' => 'hotkeys', 'hot' => '1', 'pattern' => 'pu-hot:*', 'sample' => '1000']);
        $data = $this->callPrivate($this->dashboard, 'hotkeysTab');

        $this->assertIsArray($data);
        $this->assertNotNull($data['hot']);
        $this->assertContains($data['hot']['metric'], ['freq', 'idle']);
        $this->assertCount(10, $data['hot']['top']);
        $this->assertSame('pu-hot:item:{id}', $data['hot']['patterns'][0]['name']);
        $this->assertSame(10, $data['hot']['patterns'][0]['count']);

        Request::setGet('pattern', 'pu-nothing:*');
        $this->assertSame('No keys matched the pattern.', $this->callPrivate($this->dashboard, 'hotkeysTab')['tab_message'] ?? null);
    }

    /**
     * @throws Exception
     */
    public function testCombineValuesSumsIdenticalValuesOfNodes(): void {
        $this->assertSame(20, $this->redis->combineValues('used_memory', [10, 10], ['used_memory']));
    }

    public function testCommandLatencyAverageOverTheNodesOfACluster(): void {
        $commands = $this->dashboard->commandLatency(['cmdstat_get' => ['calls' => 4, 'usec' => 20, 'usec_per_call' => 10.0]], []);

        $this->assertEqualsWithDelta(5.0, $commands['rows'][0]['average'], 0.001);
    }

    /**
     * @throws Exception
     * @throws Throwable
     */
    public function testSizeOfKeysOnEveryNode(): void {
        foreach (range(1, 12) as $i) {
            $this->redis->set('pu-size-'.$i, str_repeat('value', 10)); // Dragonfly reports 0 for the shortest ones.
            $this->assertGreaterThan(0, $this->redis->size('pu-size-'.$i));
        }
    }

    /**
     * As a browser posts the form, with every newline as CRLF.
     *
     * @param array<string, string> $query
     * @param array<string, string> $post
     *
     * @throws Exception|Throwable
     */
    private function editItem(string $key, string $stored, array $query, array $post): bool {
        Request::get($query);

        return $this->saveData(['key' => $key, 'checksum' => Value::checksum($stored)] + array_map(static fn (string $value): string => str_replace("\n", "\r\n", $value), $post));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditKeepsTheNewlines(): void {
        $this->redis->set('pu-newline', "a\nb");
        $this->assertTrue($this->editItem('pu-newline', "a\nb", [], ['rtype' => 'string', 'value' => "a\nc"]));
        $this->assertSame("a\nc", $this->redis->get('pu-newline'));

        $this->redis->set('pu-newline', "a\r\nb");
        $this->assertTrue($this->editItem('pu-newline', "a\r\nb", [], ['rtype' => 'string', 'value' => "a\nc"]));
        $this->assertSame("a\r\nc", $this->redis->get('pu-newline'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditOfAMemberWithANewlineReplacesIt(): void {
        $this->redis->sAdd('pu-newline-set', "x\ny");
        $this->assertTrue($this->editItem('pu-newline-set', "x\ny", ['member' => "x\ny"], ['rtype' => 'set', 'value' => "x\nz"]));
        $this->assertSame(["x\nz"], $this->dashboard->getAllKeyValues('set', 'pu-newline-set'));

        $this->redis->zAdd('pu-newline-zset', 1, "x\ny");
        $this->assertTrue($this->editItem('pu-newline-zset', "x\ny", ['range' => "x\ny"], ['rtype' => 'zset', 'value' => "x\ny", 'score' => '5']));
        $this->assertSame(["x\ny"], $this->dashboard->getAllKeyValues('zset', 'pu-newline-zset'));
        $this->assertEqualsWithDelta(5.0, $this->redis->zScore('pu-newline-zset', "x\ny"), PHP_FLOAT_EPSILON);
    }

    /**
     * @throws Exception|Throwable
     */
    public function testEditOfAnEncodedMemberReplacesIt(): void {
        $this->redis->sAdd('pu-encoded-set', (string) gzcompress('old'));
        $query = ['member' => (string) gzcompress('old'), 'encoder' => 'gzcompress'];

        $this->assertTrue($this->editItem('pu-encoded-set', (string) gzcompress('old'), $query, ['rtype' => 'set', 'value' => 'new', 'encoder' => 'gzcompress']));
        $this->assertSame([gzcompress('new')], $this->dashboard->getAllKeyValues('set', 'pu-encoded-set'));
    }

    /**
     * A text field drops the newline.
     *
     * @throws Exception|Throwable
     */
    public function testEditKeepsAFieldNameWithANewline(): void {
        $this->redis->hSet('pu-newline-hash', "x\ny", '1');

        $this->assertTrue($this->editItem('pu-newline-hash', '1', ['hash_key' => "x\ny"], ['rtype' => 'hash', 'hash_key' => 'xy', 'value' => '2']));
        $this->assertSame(["x\ny" => '2'], $this->dashboard->getAllKeyValues('hash', 'pu-newline-hash'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testNewHashFieldKeepsTheOneWithAnEmptyName(): void {
        $this->redis->hSet('pu-empty-field', '', 'empty');

        $this->assertTrue($this->saveData(['rtype' => 'hash', 'key' => 'pu-empty-field', 'hash_key' => 'new', 'value' => 'value']));
        $this->assertEqualsCanonicalizing(['' => 'empty', 'new' => 'value'], $this->dashboard->getAllKeyValues('hash', 'pu-empty-field'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testInfiniteScoreSurvivesAnEdit(): void {
        $this->redis->zAdd('pu-inf', INF, 'member');
        Request::get(['form' => 'edit', 'key' => 'pu-inf', 'range' => 'member']);
        $this->assertMatchesRegularExpression('/name="score"\s+type="text"\s+value="INF"/', (string) $this->callPrivate($this->dashboard, 'form'));

        $this->assertTrue($this->editItem('pu-inf', 'member', ['range' => 'member'], ['rtype' => 'zset', 'value' => 'member', 'score' => 'INF']));
        $this->assertSame(INF, (float) str_ireplace('inf', '1e999', (string) $this->redis->zScore('pu-inf', 'member')));
    }

    /**
     * @throws Exception
     */
    public function testDeleteAMemberWithANewline(): void {
        $_SESSION['csrf_token'] = 'pu-test-csrf';
        $this->redis->sAdd('pu-delete-item', "x\ny", "\xff\x00", 'other');

        foreach (["x\ny", "\xff\x00"] as $member) {
            Request::get(['view' => 'key', 'key' => 'pu-delete-item']);
            Request::post(['deletesub' => '', 'csrf_token' => 'pu-test-csrf', 'item' => base64_encode($member)]);
            Http::stopRedirect();
            $this->callPrivate($this->dashboard, 'viewKey');
        }

        $this->assertSame(['other'], $this->dashboard->getAllKeyValues('set', 'pu-delete-item'));
    }

    /**
     * @throws Exception
     */
    public function testSearchWithABackslash(): void {
        $this->redis->set('pu:App\\Models\\User:1', 'value');

        foreach (['App\\Models\\User', 'Models\\', '*App\\Mod*', 'App\\\\Models'] as $search) {
            Request::get(['s' => $search]);
            $this->assertCount(1, $this->dashboard->getAllKeys(), $search);
        }
    }

    /**
     * @throws Exception|Throwable
     */
    public function testRefusedStreamEditKeepsTheOldEntry(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        $key = 'pu-stream-refused';
        $this->redis->streamAdd($key, '1-0', ['f' => 'old']);
        $this->redis->streamAdd($key, '2-0', ['f' => 'last']);

        Request::setGet('stream_id', '1-0');

        // An ID below the last one is refused by the server.
        $this->assertFalse($this->saveData(['rtype' => 'stream', 'key' => $key, 'value' => '{"f":"new"}', 'stream_id' => '1-0']));
        $this->assertSame(['1-0', '2-0'], array_keys($this->redis->xRange($key, '-', '+')));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testStreamEntryFromAScalarJson(): void {
        $this->skipBelowRedis('5.0', 'Streams');

        $this->assertTrue($this->saveData(['rtype' => 'stream', 'key' => 'pu-stream-scalar', 'value' => '123']));
        $this->assertEquals([['123']], array_values($this->dashboard->getAllKeyValues('stream', 'pu-stream-scalar')));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testRefusedVectorRenameKeepsTheOldElement(): void {
        $key = 'pu-vector-refused';
        $this->vectorSet($key);

        Request::setGet('element', 'cat');

        $this->assertFalse($this->saveData(['rtype' => 'vectorset', 'key' => $key, 'value' => '[1, 2]', 'element' => 'lion']));
        $this->assertEqualsCanonicalizing(['cat', 'dog', 'car'], $this->redis->vectorMembers($key, 100));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testNewSetMemberKeepsAnEmptyOne(): void {
        $this->redis->sAdd('pu-set-empty', '');

        $this->saveData(['rtype' => 'set', 'key' => 'pu-set-empty', 'value' => 'new']);

        $this->assertEqualsCanonicalizing(['', 'new'], $this->redis->sMembers('pu-set-empty'));
    }

    /**
     * @throws Exception|Throwable
     */
    public function testRenameToAnotherSlotIsRefused(): void {
        if (!self::$is_cluster) {
            self::markTestSkipped('Slots exist only in a cluster.');
        }

        $this->redis->set('{pu-slot-a}:key', 'value');

        $this->assertFalse($this->saveData(['rtype' => 'string', 'key' => '{pu-slot-b}:key', 'old_key' => '{pu-slot-a}:key', 'value' => 'value']));
        $this->assertSame('value', $this->redis->get('{pu-slot-a}:key'));
    }

    /**
     * @throws Exception
     */
    public function testDumpKeysSkipsMissingKeys(): void {
        $this->redis->set('pu-dump-1', 'a');
        $this->redis->set('pu-dump-2', 'b');

        $dumps = $this->redis->dumpKeys(['pu-dump-1', 'pu-dump-missing', 'pu-dump-2']);

        $this->assertSame(['pu-dump-1', 'pu-dump-2'], array_keys($dumps));
        $this->assertSame($this->redis->dump('pu-dump-2'), $dumps['pu-dump-2']);
    }

    /**
     * @throws Exception
     */
    public function testRestoreOfAnInvalidDump(): void {
        $this->assertFalse($this->redis->restoreKeys('pu-restore-invalid', 0, 'not a dump'));
    }

    /**
     * @throws Exception
     */
    public function testDamagedConsoleHistoryIsIgnored(): void {
        $this->setCsrfToken();
        $this->consoleAjax('PING');
        file_put_contents($this->consoleHistoryFile(), '{"broken');

        $this->consoleAjax('DBSIZE');
        Request::unsetPost('command');
        Request::setGet('history', '');

        $this->assertSame(['DBSIZE'], $this->ajaxJson()['history']);
    }

    /**
     * @throws Exception
     */
    public function testConsoleHistoryHidesPasswords(): void {
        $this->setCsrfToken();
        $this->consoleAjax('AUTH pu-secret');

        $this->assertStringNotContainsString('pu-secret', (string) file_get_contents($this->consoleHistoryFile()));
    }

    /**
     * Managed services refuse the same commands.
     *
     * @throws Exception|Throwable
     */
    public function testRefusedCommands(): void {
        $this->skipBelowRedis('7.0.0', 'ACL rules for subcommands');
        $this->skipOnDragonfly('ACL rules for subcommands');

        if (self::$is_sentinel) {
            $this->markTestSkipped('The user would be created on a node of the sentinel.');
        }

        $rules = ['-keys', '-memory', '-object', '-monitor', '-psubscribe', '-client|list'];
        $refused = [['KEYS', '*'], ['MEMORY', 'USAGE', 'pca'], ['OBJECT', 'IDLETIME', 'pca'], ['MONITOR'], ['PSUBSCRIBE', 'pca'], ['CLIENT', 'LIST']];
        $config = Config::get('redis.0', []);
        $nodes = self::$is_cluster ? array_map(static fn (string $node): array => array_combine(['host', 'port'], explode(':', $node)), $config['nodes']) : [$config];

        $admins = array_map(fn (array $node): Redis|Predis|RedisCluster|PredisCluster => (new RedisDashboard(new Template(), $this->client))->connect($node), $nodes);

        $acl = static function (string ...$args) use ($admins): void {
            foreach ($admins as $admin) {
                $admin->consoleCommand(['ACL', ...$args]);
            }
        };

        $this->redis->set('pu-refused:1', 'value');

        try {
            $acl('SETUSER', 'pu-limited', 'reset', 'on', '>pu-pass', '~*', '&*', '+@all', ...$rules);

            $dashboard = new RedisDashboard(new Template(), $this->client);
            $redis = $dashboard->connect(['username' => 'pu-limited', 'password' => 'pu-pass', 'database' => 10] + $config);

            foreach ($refused as $command) {
                $this->assertFalse($this->redis->isRefused($command), $command[0]);
                $this->assertTrue($redis->isRefused($command), $command[0]);
            }

            $this->assertFalse($redis->isRefused(['GET', 'pu-refused:1']));
            $this->assertSame('', $redis->keyEncoding('pu-refused:1'));

            // The transactions of the checks are closed.
            $this->assertSame('value', $redis->get('pu-refused:1'));

            // Without COMMAND INFO the server does not tell which commands exist.
            $acl('SETUSER', 'pu-limited', '-command');

            try {
                $this->assertNull($redis->commandExists('copy'));
            } catch (RedisException|RedisClusterException $e) {
                $this->assertStringContainsString('NOPERM', $e->getMessage());
            }

            $this->assertFalse($redis->isRefused(['COPY']));
            $this->assertTrue($redis->isRefused(['PU-MISSING']));
        } finally {
            $acl('DELUSER', 'pu-limited');
        }
    }
}
