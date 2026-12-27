<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests\Dashboards\APCu;

use APCUIterator;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionException;
use RobiNN\Pca\Dashboards\APCu\APCuDashboard;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\Template;
use RobiNN\Pca\Value;
use Tests\Request;
use Tests\TestCase;

final class APCuTest extends TestCase {
    private APCuDashboard $dashboard;

    public static function setUpBeforeClass(): void {
        if (ini_get('apc.enable_cli') !== '1') {
            self::markTestSkipped('APC CLI is not enabled. Skipping tests.');
        }
    }

    protected function setUp(): void {
        $this->dashboard = new APCuDashboard(new Template());
    }

    protected function tearDown(): void {
        Request::get([]);
        Request::post([]);
        Request::files([]);

        apcu_clear_cache();
    }

    /**
     * @param array<int, string>|string $keys
     */
    private function deleteApcuKeys(array|string $keys): void {
        $this->deleteKeysHelper($keys, static fn (string $key): bool => apcu_delete($key));
    }

    public function testDeleteKey(): void {
        $key = 'pu-test-delete-key';

        apcu_store($key, 'data');
        $this->deleteApcuKeys($key);
        $this->assertFalse(apcu_exists($key));
    }

    public function testDeleteKeys(): void {
        $key1 = 'pu-test-delete-key1';
        $key2 = 'pu-test-delete-key2';
        $key3 = 'pu-test-delete-key3';

        apcu_store($key1, 'data1');
        apcu_store($key2, 'data2');
        apcu_store($key3, 'data3');

        $this->deleteApcuKeys([$key1, $key2, $key3]);

        $this->assertFalse(apcu_exists($key1));
        $this->assertFalse(apcu_exists($key2));
        $this->assertFalse(apcu_exists($key3));
    }

    #[DataProvider('keysProvider')]
    public function testSetGetKey(string $type, mixed $original, mixed $expected): void {
        apcu_store('pu-test-'.$type, $original);
        $this->assertSame($expected, Helpers::mixedToString(apcu_fetch('pu-test-'.$type)));
        apcu_delete('pu-test-'.$type);
    }

    public function testSaveKey(): void {
        $key = 'pu-test-save';

        Request::setPost('key', $key);
        Request::setPost('value', 'test-value');
        Request::setPost('encoder', 'none');

        Http::stopRedirect();
        $this->dashboard->saveKey();

        $this->assertSame('test-value', Helpers::mixedToString(apcu_fetch($key)));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function saveForm(array $post): bool {
        // The old name is in the URL, a new key has none.
        Request::setGet('key', $post['old_key'] ?? '');
        unset($post['old_key']);
        Request::post(array_merge(['encoder' => 'none', 'expire' => '0'], $post));
        Http::stopRedirect();

        return $this->dashboard->saveKey();
    }

    public function testEditKeepsTheNewlines(): void {
        apcu_store('pu-newline', "a\nb");

        // A browser sends every newline as CRLF.
        $this->assertTrue($this->saveForm(['key' => 'pu-newline', 'old_key' => 'pu-newline', 'value' => "a\r\nc", 'checksum' => Value::checksum("a\nb")]));
        $this->assertSame("a\nc", apcu_fetch('pu-newline'));
    }

    public function testNewKeyDoesNotOverwriteAnExistingKey(): void {
        apcu_store('pu-new-exists', 'original');

        $this->assertFalse($this->saveForm(['key' => 'pu-new-exists', 'old_key' => '', 'value' => 'new']));
        $this->assertSame('original', apcu_fetch('pu-new-exists'));
    }

    public function testRenameDoesNotOverwriteAnExistingKey(): void {
        apcu_store('pu-rename-a', 'a');
        apcu_store('pu-rename-b', 'b');

        $this->assertFalse($this->saveForm(['key' => 'pu-rename-b', 'old_key' => 'pu-rename-a', 'value' => 'a']));
        $this->assertSame('a', apcu_fetch('pu-rename-a'));
        $this->assertSame('b', apcu_fetch('pu-rename-b'));
    }

    public function testRenameToAFreeName(): void {
        apcu_store('pu-rename-old', 'value');

        $this->assertTrue($this->saveForm(['key' => 'pu-rename-new', 'old_key' => 'pu-rename-old', 'value' => 'value']));
        $this->assertSame('value', apcu_fetch('pu-rename-new'));
        $this->assertFalse(apcu_exists('pu-rename-old'));
    }

    public function testTooBigValueKeepsTheOldKey(): void {
        apcu_store('pu-too-big', 'original');
        $value = str_repeat('x', (int) apcu_sma_info(true)['seg_size'] + 1);

        $this->assertFalse($this->saveForm(['key' => 'pu-too-big', 'old_key' => 'pu-too-big', 'value' => $value]));
        $this->assertFalse($this->saveForm(['key' => 'pu-too-big-new', 'old_key' => 'pu-too-big', 'value' => $value]));
        $this->assertSame('original', apcu_fetch('pu-too-big'));
        $this->assertFalse(apcu_exists('pu-too-big-new'));
    }

    public function testEditIsRefusedWhenTheValueChanged(): void {
        apcu_store('pu-edit-changed', 'opened');
        $checksum = Value::checksum('opened');
        apcu_store('pu-edit-changed', 'changed by someone else');

        $this->assertFalse($this->saveForm(['key' => 'pu-edit-changed', 'old_key' => 'pu-edit-changed', 'value' => 'mine', 'checksum' => $checksum]));
        $this->assertSame('changed by someone else', apcu_fetch('pu-edit-changed'));
    }

    /**
     * @throws ReflectionException
     */
    public function testRefusedSaveKeepsWhatWasTypedInTheForm(): void {
        apcu_store('pu-form-exists', 'original');
        $_SESSION['csrf_token'] = 'pu-test-csrf';
        Request::get(['form' => 'new']);
        Request::post(['submit' => '', 'csrf_token' => 'pu-test-csrf', 'key' => 'pu-form-exists', 'value' => 'my draft', 'encoder' => 'none', 'expire' => '0']);
        Http::stopRedirect();

        try {
            $form = (string) $this->callPrivate($this->dashboard, 'form');
        } finally {
            unset($_SESSION['csrf_token']);
        }

        $this->assertStringContainsString('my draft', $form);
        $this->assertSame('original', apcu_fetch('pu-form-exists'));
    }

    public function testGetAllKeysTableView(): void {
        apcu_store('pu-test-table1', 'value1');
        apcu_store('pu-test-table2', 'value2');
        Request::setGet('s', 'pu-test-table');

        $result = $this->dashboard->getAllKeys();

        $info = [
            'bytes_size'         => 0,
            'number_hits'        => 0,
            'timediff_last_used' => 0,
            'time_created'       => 0,
            'ttl'                => 'Doesn\'t expire',
        ];

        $expected = [
            [
                'key'  => 'pu-test-table1',
                'info' => array_merge(['link_title' => 'pu-test-table1'], $info),
            ],
            [
                'key'  => 'pu-test-table2',
                'info' => array_merge(['link_title' => 'pu-test-table2'], $info),
            ],
        ];

        $result = $this->dashboard->keysTableView($result);
        $result = $this->normalizeInfoFields($result, ['bytes_size', 'number_hits', 'timediff_last_used', 'time_created']);

        $this->assertEquals($this->sortKeys($expected), $this->sortKeys($result));
    }

    public function testGetAllKeysTreeView(): void {
        apcu_store('pu-test-tree1:sub1', 'value1');
        apcu_store('pu-test-tree1:sub2', 'value2');
        apcu_store('pu-test-tree2', 'value3');
        Request::setGet('s', 'pu-test-tree');

        $result = $this->dashboard->getAllKeys();

        $info = [
            'bytes_size'         => 0,
            'number_hits'        => 0,
            'timediff_last_used' => 0,
            'time_created'       => 0,
            'ttl'                => 'Doesn\'t expire',
        ];

        $expected = [
            'pu-test-tree1:' => [
                'type'     => 'folder',
                'name'     => 'pu-test-tree1',
                'path'     => 'pu-test-tree1',
                'children' => [
                    ['type' => 'key', 'name' => 'sub1', 'key' => 'pu-test-tree1:sub1', 'info' => $info,],
                    ['type' => 'key', 'name' => 'sub2', 'key' => 'pu-test-tree1:sub2', 'info' => $info,],
                ],
                'expanded' => false,
                'count'    => 2,
            ],
            ['type' => 'key', 'name' => 'pu-test-tree2', 'key' => 'pu-test-tree2', 'info' => $info,],
        ];

        $result = $this->dashboard->keysTreeView($result);
        $result = $this->normalizeInfoFields($result, ['bytes_size', 'number_hits', 'timediff_last_used', 'time_created']);

        $this->assertEquals($this->sortTreeKeys($expected), $this->sortTreeKeys($result));
    }

    /**
     * @throws JsonException
     */
    public function testAjaxPanels(): void {
        Request::setGet('panels', '');

        $panels = $this->dashboard->ajax();

        $this->assertJson($panels);
        $this->assertStringNotContainsString('"error"', $panels);
    }

    /**
     * @throws JsonException
     */
    public function testAjaxViewKey(): void {
        $key = 'pu-test-ajax-view';
        apcu_store($key, 'view-data');

        Request::setGet('view', 'key');
        Request::setGet('key', $key);

        $rendered = $this->dashboard->ajax();

        $this->assertStringContainsString($key, $rendered);
        $this->assertStringContainsString('view-data', $rendered);
    }

    /**
     * @throws JsonException
     */
    public function testAjaxDeleteKeyWithInvalidCsrf(): void {
        $key = 'pu-test-ajax';
        apcu_store($key, 'data');

        Request::setGet('delete', '');
        Request::setPost('delete', json_encode(base64_encode($key), JSON_THROW_ON_ERROR));
        $this->setCsrfToken(false);

        $this->assertSame(Helpers::alert('Invalid CSRF token.', 'error'), $this->dashboard->ajax());
        $this->assertTrue(apcu_exists($key));
    }

    /**
     * @throws JsonException
     */
    public function testAjaxDeleteKey(): void {
        $key = 'pu-test-ajax';
        apcu_store($key, 'data');

        Request::setGet('delete', '');
        Request::setPost('delete', json_encode(base64_encode($key), JSON_THROW_ON_ERROR));
        $this->setCsrfToken();

        $this->assertSame(
            Helpers::alert(sprintf('Key "%s" has been deleted.', $key), 'success'),
            $this->dashboard->ajax()
        );
        $this->assertFalse(apcu_exists($key));
    }

    public function testExportAndImport(): void {
        $keys_to_test = [
            'pu:apcu:key1' => ['value' => 'simple-value', 'ttl' => 120],
            'pu:apcu:key2' => ['value' => 'no-expire-value', 'ttl' => 0],
            'pu:apcu:key3' => ['value' => ['json' => 'data'], 'ttl' => 300],
        ];

        $export_keys_array = [];

        foreach ($keys_to_test as $key => $data) {
            apcu_store($key, $data['value'], $data['ttl']);
            $export_keys_array[] = ['key' => $key, 'info' => ['ttl' => $data['ttl']]];
        }

        $exported_json = Helpers::export(
            $export_keys_array,
            'apcu_backup',
            static fn (string $key): string => base64_encode(serialize(apcu_fetch($key))),
            true
        );

        apcu_clear_cache();

        foreach (array_keys($keys_to_test) as $key) {
            $this->assertFalse(apcu_exists($key));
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
            static fn (string $key): bool => apcu_exists($key),
            static function (string $key, string $value, int $ttl): bool {
                return apcu_store($key, unserialize(base64_decode($value), ['allowed_classes' => false]), $ttl);
            },
            true
        );

        foreach ($keys_to_test as $key => $data) {
            $this->assertTrue(apcu_exists($key));
            $this->assertSame($data['value'], apcu_fetch($key));
        }

        unlink($tmp_file_path);
    }

    /**
     * @return array<string, mixed>
     */
    private function runAnalysis(): array {
        apcu_clear_cache();

        apcu_store('pu:cache:big', str_repeat('x', 50_000), 30);
        apcu_store('pu:cache:small', 'value', 7200);
        apcu_store('pu:session:abc', 'value');
        apcu_store('pu-no-namespace', 'value');

        foreach (range(1, 5) as $ignored) {
            apcu_fetch('pu:cache:small');
        }

        $fields = APC_ITER_KEY | APC_ITER_TTL | APC_ITER_MEM_SIZE | APC_ITER_NUM_HITS | APC_ITER_ATIME | APC_ITER_CTIME;

        $entries = [];

        foreach (new APCUIterator(null, $fields, 0, APC_LIST_ACTIVE) as $item) {
            $entries[] = $item;
        }

        return $this->dashboard->analyzeKeys($entries);
    }

    public function testAnalysisSummary(): void {
        $summary = $this->runAnalysis()['summary'];

        $this->assertSame(4, $summary['analyzed']);
        $this->assertSame(2, $summary['namespaces']); // "pu" and the bucket for the key without a separator
        $this->assertSame(2, $summary['no_expiry']['count']);
    }

    public function testAnalysisTiles(): void {
        $tiles = $this->runAnalysis()['tiles'];

        $this->assertCount(4, $tiles);
        $this->assertSame('Keys analyzed', $tiles[0]['label']);
    }

    public function testAnalysisBiggestKey(): void {
        $top_memory = $this->runAnalysis()['top_memory'];

        $this->assertSame('pu:cache:big', $top_memory[0]['key']);
        $this->assertGreaterThan(50_000, $top_memory[0]['size']);
    }

    public function testAnalysisMostRequestedKey(): void {
        $top_hits = $this->runAnalysis()['top_hits'];

        $this->assertSame('pu:cache:small', $top_hits[0]['key']);
        $this->assertSame(5, $top_hits[0]['hits']);
    }

    public function testAnalysisGroupsKeysByNamespace(): void {
        $namespaces = array_column($this->runAnalysis()['namespaces'], 'count', 'name');

        $this->assertSame(3, $namespaces['pu']);
        $this->assertSame(1, $namespaces['(no namespace)']);
    }

    public function testAnalysisExpiryBuckets(): void {
        $expiry = array_column($this->runAnalysis()['expiry'], 'count', 'name');

        $this->assertSame(2, $expiry['No expiry']);
        $this->assertSame(1, $expiry['< 1 minute']);
        $this->assertSame(1, $expiry['< 1 day']);
    }

    public function testAnalysisWithoutKeys(): void {
        apcu_clear_cache();

        $this->assertSame([], $this->dashboard->analyzeKeys([]));
    }

    /**
     * One segment of 1000 bytes with 300 free ones in two blocks.
     */
    private const SMA = [
        'num_seg'     => 1,
        'seg_size'    => 1000,
        'avail_mem'   => 300,
        'block_lists' => [[['size' => 100, 'offset' => 600], ['size' => 200, 'offset' => 200]]],
    ];

    public function testMemoryMap(): void {
        $this->assertSame([[
            'segment' => 0,
            'size'    => 1000,
            'used'    => 700,
            'free'    => 300,
            'largest' => 200,
            'blocks'  => 2,
            'spans'   => [
                ['bytes' => 200, 'start' => 20.0, 'percent' => 20.0],
                ['bytes' => 100, 'start' => 60.0, 'percent' => 10.0],
            ],
        ]], $this->dashboard->memoryMap(self::SMA));
    }

    public function testMemoryMapShowsOnlyTheBiggestBlocks(): void {
        $segment = $this->dashboard->memoryMap(self::SMA, 1)[0];

        $this->assertSame([200], array_column($segment['spans'], 'bytes'));
        $this->assertSame([2, 300], [$segment['blocks'], $segment['free']]);
    }

    public function testMemoryMapOfAFullSegment(): void {
        $segment = $this->dashboard->memoryMap(['seg_size' => 500, 'block_lists' => [[]]])[0];

        $this->assertSame([500, []], [$segment['used'], $segment['spans']]);
    }

    public function testBlocksFitInTheMemoryLimit(): void {
        $this->assertTrue($this->dashboard->blocksFit(50_000, 256 * 1024 ** 2));
        $this->assertFalse($this->dashboard->blocksFit(600_000, 256 * 1024 ** 2));
        $this->assertTrue($this->dashboard->blocksFit(600_000, -1));
    }

    public function testMissingBlockLists(): void {
        $sma = array_diff_key(self::SMA, ['block_lists' => 0]);

        $this->assertNotContains('Fragmentation', array_column($this->dashboard->getHealthChecks([], $sma), 'name'));
        $this->assertSame([], $this->dashboard->memoryMap($sma));
    }

    public function testMemoryMapOfEverySegment(): void {
        $map = $this->dashboard->memoryMap([
            'seg_size'    => 100,
            'block_lists' => [[['size' => 50, 'offset' => 0]], [['size' => 20, 'offset' => 80]]],
        ]);

        $this->assertSame([0, 1], array_column($map, 'segment'));
        $this->assertSame([50, 80], array_column($map, 'used'));
    }

    public function testMemoryMapWithoutSegments(): void {
        $this->assertSame([], $this->dashboard->memoryMap([]));
    }

    /**
     * @param array<string, string> $filters
     *
     * @return array<int, string>
     */
    private function filteredKeys(array $filters): array {
        Request::get($filters);
        $keys = array_map(static fn (array $item): string => (string) $item['key'], $this->dashboard->getAllKeys());
        sort($keys);

        return $keys;
    }

    public function testKeyFilters(): void {
        apcu_store('pu-filter:small', 'x');
        apcu_store('pu-filter:big', str_repeat('x', 5000));
        apcu_store('pu-filter:ttl', 'x', 60);
        apcu_store('pu-filter:read', 'x');
        apcu_fetch('pu-filter:read');
        apcu_store('other:pu-filter', 'x');

        $this->assertSame(['other:pu-filter', 'pu-filter:big', 'pu-filter:read', 'pu-filter:small', 'pu-filter:ttl'], $this->filteredKeys(['s' => 'pu-filter']));
        $this->assertSame(['pu-filter:big', 'pu-filter:read', 'pu-filter:small', 'pu-filter:ttl'], $this->filteredKeys(['s' => 'pu-filter:', 'match' => 'prefix']));
        $this->assertSame(['pu-filter:big', 'pu-filter:small'], $this->filteredKeys(['s' => '^pu-filter:(big|small)$', 'match' => 'regex']));
        $this->assertSame(['pu-filter:big'], $this->filteredKeys(['s' => 'pu-filter', 'minsize' => '1000']));
        $this->assertSame(['pu-filter:ttl'], $this->filteredKeys(['s' => 'pu-filter', 'expin' => '120']));
        $this->assertNotContains('pu-filter:ttl', $this->filteredKeys(['s' => 'pu-filter', 'noexp' => '1']));
        $this->assertNotContains('pu-filter:read', $this->filteredKeys(['s' => 'pu-filter', 'nf' => '1']));
    }

    /**
     * @throws ReflectionException
     */
    public function testNamespaceView(): void {
        for ($i = 0; $i < 3; $i++) {
            apcu_store('pu-ns:user:'.$i, 'x');
        }

        apcu_store('pu-ns:cache:page:1', str_repeat('x', 3000));
        apcu_store('pu-ns:config', 'x');

        $data = $this->dashboard->namespaceStep('pu-ns', 500);
        $namespaces = array_column($data['namespaces'], null, 'name');

        $this->assertSame('0', $data['cursor']);
        $this->assertSame(3, $namespaces['user']['count']);
        $this->assertTrue($namespaces['cache']['nested']);
        $this->assertSame(['pu-ns:config'], array_column($data['keys'], 0));

        Request::get(['minsize' => '1000']);
        $this->assertSame(['cache'], array_column($this->dashboard->namespaceStep('pu-ns', 500)['namespaces'], 'name'));

        Request::get([]);
        $this->assertSame(['cursor' => '0', 'deleted' => 3], $this->callPrivate($this->dashboard, 'deleteNamespaceStep', 'pu-ns:user'));
        $this->assertFalse(apcu_exists('pu-ns:user:0'));
        $this->assertTrue(apcu_exists('pu-ns:config'));
    }

    /**
     * @throws ReflectionException
     */
    public function testDeleteMatchingKeys(): void {
        for ($i = 0; $i < 5; $i++) {
            apcu_store('pu-bulk:'.$i, 'x');
        }

        apcu_store('pu-keep', 'x');
        Request::get(['s' => 'pu-bulk:', 'match' => 'prefix']);

        $message = (string) $this->callPrivate($this->dashboard, 'deleteMatchingKeys');

        $this->assertStringContainsString('5 matching keys have been deleted', $message);
        $this->assertFalse(apcu_exists('pu-bulk:0'));
        $this->assertTrue(apcu_exists('pu-keep'));
    }

    /**
     * @throws ReflectionException
     */
    public function testBinaryValueCannotBeEdited(): void {
        $key = 'pu-binary';
        apcu_store($key, "\x00\x01\xff\xfe binary \x80");

        Request::get(['view' => 'key', 'key' => $key]);
        $this->assertStringContainsString('Binary value, it cannot be edited as text.', $this->dashboard->ajax());

        Request::get(['form' => 'edit', 'key' => $key]);
        $this->assertStringContainsString('This value is binary data', (string) $this->callPrivate($this->dashboard, 'form'));
    }

    public function testEditKeepsAnInteger(): void {
        apcu_store('pu-type-int', 5);

        $this->saveForm(['key' => 'pu-type-int', 'old_key' => 'pu-type-int', 'value' => '6']);

        $this->assertSame(6, apcu_fetch('pu-type-int'));
    }

    public function testEditKeepsAnArray(): void {
        apcu_store('pu-type-array', ['a' => 1]);

        $this->saveForm(['key' => 'pu-type-array', 'old_key' => 'pu-type-array', 'value' => serialize(['a' => 2])]);

        $this->assertSame(['a' => 2], apcu_fetch('pu-type-array'));
    }

    public function testInvalidEditOfAnArrayIsRefused(): void {
        apcu_store('pu-type-broken', ['a' => 1]);

        $this->assertFalse($this->saveForm(['key' => 'pu-type-broken', 'old_key' => 'pu-type-broken', 'value' => 'a:1:{broken']));
        $this->assertSame(['a' => 1], apcu_fetch('pu-type-broken'));
    }

    /**
     * @throws ReflectionException
     */
    public function testExportValueOfAMissingKey(): void {
        $this->assertNull($this->callPrivate($this->dashboard, 'exportValue', 'pu-missing'));
    }
}
