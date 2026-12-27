<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use Iterator;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;

final class HelpersTest extends TestCase {
    public function testConvertTypesToString(): void {
        $input = [
            'string'       => 'value',
            'bool_true'    => true,
            'bool_false'   => false,
            'null_value'   => null,
            'empty_string' => '',
            'nested_array' => [
                'inner_bool'  => true,
                'inner_null'  => null,
                'inner_empty' => '',
            ],
            'integer'      => 123,
        ];

        $expected = [
            'string'       => 'value',
            'bool_true'    => 'true',
            'bool_false'   => 'false',
            'null_value'   => 'null',
            'empty_string' => 'empty',
            'nested_array' => [
                'inner_bool'  => 'true',
                'inner_null'  => 'null',
                'inner_empty' => 'empty',
            ],
            'integer'      => 123,
        ];

        $this->assertSame($expected, Helpers::convertTypesToString($input));
    }

    /**
     * @return Iterator<string, array{0: string, 1: mixed}>
     */
    public static function mixedToStringProvider(): Iterator {
        yield 'string' => ['Hello, world!', 'Hello, world!'];
        yield 'int' => ['123', 123];
        yield 'true' => ['1', true];
        yield 'false' => ['', false];
        yield 'null' => ['', null];

        $array = ['a' => 1, 'b' => 2];
        yield 'array' => [serialize($array), $array];

        $object = (object) ['name' => 'John', 'age' => 30];
        yield 'object' => [serialize($object), $object];
    }

    #[DataProvider('mixedToStringProvider')]
    public function testMixedToString(string $expected, mixed $value): void {
        $this->assertSame($expected, Helpers::mixedToString($value));
    }

    /**
     * @throws JsonException
     */
    public function testImport(): void {
        Request::setFile('import', [
            'name'     => 'test.json',
            'type'     => 'application/json',
            'tmp_name' => __DIR__.'/test.json',
            'error'    => 0,
            'size'     => 1234,
        ]);

        file_put_contents($_FILES['import']['tmp_name'], json_encode([
            ['key' => 'testkey1', 'value' => 'value1', 'ttl' => 3600],
            ['key' => 'testkey2', 'value' => 'value2', 'ttl' => 3600],
        ], JSON_THROW_ON_ERROR));

        $stored = [];

        Http::stopRedirect();

        $result = Helpers::import(
            static fn ($key): false => false,
            static function (string $key, string $value, int $ttl) use (&$stored): bool {
                $stored[] = ['key' => $key, 'value' => $value, 'ttl' => $ttl];

                return true;
            },
            true
        );

        unlink($_FILES['import']['tmp_name']);

        $this->assertSame('testkey1', $stored[0]['key']);
        $this->assertSame('value1', $stored[0]['value']);
        $this->assertSame(3600, $stored[0]['ttl']);
        $this->assertSame(['imported' => 2, 'skipped' => 0, 'failed' => 0, 'error' => null], $result);
    }

    /**
     * @throws JsonException
     */
    public function testImportCounts(): void {
        Request::setFile('import', ['name' => 'test.json', 'type' => 'application/json', 'tmp_name' => __DIR__.'/test.json', 'error' => 0, 'size' => 1]);

        file_put_contents($_FILES['import']['tmp_name'], json_encode([
            ['key' => 'existing', 'value' => 'v', 'ttl' => 0],
            ['key' => 'new', 'value' => 'v', 'ttl' => 0],
            ['key' => 'broken', 'value' => 'v', 'ttl' => 0],
            ['key' => 'missing-value', 'ttl' => 0],
        ], JSON_THROW_ON_ERROR));

        $result = Helpers::import(
            static fn (string $key): bool => $key === 'existing',
            static fn (string $key): bool => $key !== 'broken',
            true
        );

        unlink($_FILES['import']['tmp_name']);

        $this->assertSame(['imported' => 1, 'skipped' => 1, 'failed' => 2, 'error' => null], $result);
    }

    /**
     * @return Iterator<string, array{0: string, 1: string}>
     */
    public static function invalidImportProvider(): Iterator {
        yield 'invalid json' => ['{not json', 'The file is not valid JSON'];
        yield 'object instead of list' => ['{"key": "a", "value": "b", "ttl": 0}', 'The file does not contain a list of keys.'];
        yield 'scalar' => ['"text"', 'The file does not contain a list of keys.'];
    }

    #[DataProvider('invalidImportProvider')]
    public function testImportInvalidFile(string $content, string $error): void {
        Request::setFile('import', ['name' => 'test.json', 'type' => 'application/json', 'tmp_name' => __DIR__.'/test.json', 'error' => 0, 'size' => 1]);

        file_put_contents($_FILES['import']['tmp_name'], $content);

        $result = Helpers::import(static fn (): bool => false, static fn (): bool => true, true);

        unlink($_FILES['import']['tmp_name']);

        $this->assertStringStartsWith($error, (string) $result['error']);
        $this->assertSame(0, $result['imported']);
    }

    public function testImportWithoutFile(): void {
        Request::unsetFile('import');

        $result = Helpers::import(static fn (): bool => false, static fn (): bool => true, true);

        $this->assertSame('No file was uploaded.', $result['error']);
    }

    /**
     * @throws JsonException
     */
    public function testExport(): void {
        $keys = [
            ['key' => 'testkey1', 'info' => ['ttl' => 3600]],
            ['key' => 'testkey2', 'info' => ['ttl' => -1]],
        ];

        $output = Helpers::export($keys, 'export_test', static fn ($key) => $key, true);

        $expected = json_encode([
            ['key' => 'testkey1', 'ttl' => 3600, 'value' => 'testkey1'],
            ['key' => 'testkey2', 'ttl' => 0, 'value' => 'testkey2'],
        ], JSON_THROW_ON_ERROR);

        $this->assertJsonStringEqualsJsonString($expected, $output);
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     * @param array<int, array<string, mixed>> $expected
     */
    #[DataProvider('sortKeysProvider')]
    public function testSortKeys(string $sortdir, string $sortcol, array $keys, array $expected): void {
        Request::setGet('sortdir', $sortdir);
        Request::setGet('sortcol', $sortcol);

        $this->assertSame($expected, Helpers::sortKeys($keys));
    }

    /**
     * @return Iterator<array<array<int, mixed>, mixed>>
     */
    public static function sortKeysProvider(): Iterator {
        yield 'no sorting' => [
            'none',
            'column1',
            [['info' => ['column1' => 'value1']], ['info' => ['column1' => 'value2']], ['info' => ['column1' => 'value3']],],
            [['info' => ['column1' => 'value1']], ['info' => ['column1' => 'value2']], ['info' => ['column1' => 'value3']],],
        ];
        yield 'ascending sort' => [
            'asc',
            'column1',
            [['info' => ['column1' => 'value3']], ['info' => ['column1' => 'value1']], ['info' => ['column1' => 'value2']],],
            [['info' => ['column1' => 'value1']], ['info' => ['column1' => 'value2']], ['info' => ['column1' => 'value3']],],
        ];
        yield 'descending sort' => [
            'desc',
            'column1',
            [['info' => ['column1' => 'value1']], ['info' => ['column1' => 'value2']], ['info' => ['column1' => 'value3']],],
            [['info' => ['column1' => 'value3']], ['info' => ['column1' => 'value2']], ['info' => ['column1' => 'value1']],],
        ];
        yield 'ascending sort with integers' => [
            'asc',
            'column1',
            [['info' => ['column1' => 3]], ['info' => ['column1' => 1]], ['info' => ['column1' => 2]],],
            [['info' => ['column1' => 1]], ['info' => ['column1' => 2]], ['info' => ['column1' => 3]],],
        ];
        yield 'descending sort with integers' => [
            'desc',
            'column1',
            [['info' => ['column1' => 1]], ['info' => ['column1' => 2]], ['info' => ['column1' => 3]],],
            [['info' => ['column1' => 3]], ['info' => ['column1' => 2]], ['info' => ['column1' => 1]],],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     * @param array<int, array<string, mixed>> $expected
     */
    #[DataProvider('sortKeysProvider')]
    public function testSortOrderMatchesSortKeys(string $sortdir, string $sortcol, array $keys, array $expected): void {
        Request::setGet('sortdir', $sortdir);
        Request::setGet('sortcol', $sortcol);

        $order = Helpers::sortOrder(static fn (string $column): array => array_map(static fn (array $key): mixed => $key['info'][$column], $keys));

        $this->assertSame($expected, $order === null ? $keys : array_map(static fn (int $i): array => $keys[$i], $order));
    }

    public function testSortOrderIsNaturalAndKeepsTies(): void {
        Request::setGet('sortdir', 'desc');
        Request::setGet('sortcol', 'name');

        $values = ['b9', 'a', 'b10', 'b9'];
        $keys = array_map(static fn (string $value): array => ['info' => ['name' => $value]], $values);
        $expected = array_map(static fn (array $key): string => $key['info']['name'], Helpers::sortKeys($keys));

        $order = Helpers::sortOrder(static fn (string $column): array => $values);

        $this->assertSame([2, 0, 3, 1], $order);
        $this->assertSame($expected, array_map(static fn (int $i): string => $values[$i], (array) $order));
        $this->assertNull(Helpers::sortOrder(static fn (string $column): ?array => null));
    }

    public function testAlertEscapesHtmlInMessage(): void {
        $alert = Helpers::alert('Key "<script>alert(1)</script>" has been deleted.', 'success');

        $this->assertStringNotContainsString('<script>', $alert);
        $this->assertStringContainsString('&lt;script&gt;', $alert);
    }

    public function testPanelsEscapesHtmlInError(): void {
        $panels = Helpers::panels(['error' => 'Connection to <script>alert(1)</script> failed.']);

        $this->assertStringNotContainsString('<script>', $panels);
        $this->assertStringContainsString('&lt;script&gt;', $panels);
    }

    public function testPanelsCanCollapse(): void {
        $panels = Helpers::panels([['title' => 'Memory', 'data' => ['Used' => '1MB']]]);

        // Open by default, scripts.js closes them on a phone.
        $this->assertStringContainsString('<details class="group/side" open data-side-panels>', $panels);
        $this->assertStringContainsString('Memory', $panels);
    }

    public function testSortKeysWithUnknownColumnKeepsOrder(): void {
        Request::setGet('sortdir', 'asc');
        Request::setGet('sortcol', 'missing');

        $keys = [['info' => ['column1' => 'b']], ['info' => ['column1' => 'a']]];

        $this->assertSame($keys, Helpers::sortKeys($keys));
    }

    public function testCountChildren(): void {
        $tree = [
            [
                'type'     => 'folder',
                'children' => [
                    ['type' => 'file'],
                    ['type' => 'file'],
                    [
                        'type'     => 'folder',
                        'children' => [['type' => 'file'], ['type' => 'file'],],
                    ],
                ],
            ],
            ['type' => 'file'],
            ['type' => 'file'],
        ];

        $expected = [
            [
                'type'     => 'folder',
                'children' => [
                    ['type' => 'file'],
                    ['type' => 'file'],
                    [
                        'type'     => 'folder',
                        'children' => [['type' => 'file'], ['type' => 'file'],],
                        'count'    => 2,
                    ],
                ],
                'count'    => 4,
            ],
            ['type' => 'file'],
            ['type' => 'file'],
        ];

        $count = Helpers::countChildren($tree);
        $this->assertSame(6, $count);
        $this->assertSame($expected, $tree);
    }

    public function testCountChildrenEmpty(): void {
        $tree = [];
        $count = Helpers::countChildren($tree);
        $this->assertSame(0, $count);
    }

    public function testCountChildrenNoFolders(): void {
        $tree = [['type' => 'file'], ['type' => 'file'], ['type' => 'file'],];
        $count = Helpers::countChildren($tree);
        $this->assertSame(3, $count);
    }

    public function testSnakeCase(): void {
        $this->assertSame('test_name_22', Helpers::snakeCase('Test name (22)'));
    }

    public function testServerColor(): void {
        $this->assertSame(Helpers::SERVER_COLORS['red'], Helpers::serverColor('Red'));
        $this->assertSame('#abc', Helpers::serverColor('#ABC'));
        $this->assertSame('#112233', Helpers::serverColor('#112233'));
        $this->assertNull(Helpers::serverColor('#12'));
        $this->assertNull(Helpers::serverColor('red;background:url(x)'));
        $this->assertNull(Helpers::serverColor(null));
        $this->assertNull(Helpers::serverColor(''));
    }

    protected function tearDown(): void {
        parent::tearDown();

        Request::unsetGet('ajax', 'view', 'key', 'namespaces');
    }

    public function testRouteRunsTheFirstMatchingRoute(): void {
        Request::get([...$_GET, 'ajax' => '', 'view' => 'namespaces', 'namespaces' => 'user']);

        $this->assertSame('namespaces', Helpers::route([
            'panels'     => static fn (): string => 'panels',
            'namespaces' => static fn (): string => 'namespaces',
            'view'       => static fn (): string => 'view',
        ]));
    }

    public function testRouteNeedsAllJoinedParams(): void {
        Request::get([...$_GET, 'ajax' => '', 'view' => 'namespaces']);

        $this->assertSame('', Helpers::route(['view,key' => static fn (): string => 'key']));
    }

    public function testRouteWithJoinedParams(): void {
        Request::get([...$_GET, 'ajax' => '', 'view' => 'key', 'key' => 'user:1']);

        $this->assertSame('key', Helpers::route(['view,key' => static fn (): string => 'key']));
    }

    /**
     * @throws JsonException
     */
    public function testExportSkipsMissingKeys(): void {
        $keys = [['key' => 'gone', 'ttl' => 0], ['key' => 'kept', 'ttl' => 0]];

        $output = Helpers::export($keys, 'export_test', static fn (string $key): ?string => $key === 'gone' ? null : 'v', true);

        $this->assertSame(['kept'], array_column(json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR), 'key'));
    }

    public function testExportWithoutKeys(): void {
        $this->assertSame('[]', Helpers::export([], 'export_test', static fn (string $key): string => $key, true));
    }

    public function testBinaryKeySurvivesExportAndImport(): void {
        $output = Helpers::export([['key' => "bin\xff", 'ttl' => 0]], 'export_test', static fn (string $key): string => 'v', true);
        $tmp_file = (string) tempnam(sys_get_temp_dir(), 'pu-');
        file_put_contents($tmp_file, (string) $output);
        Request::setFile('import', ['name' => 'i.json', 'type' => 'application/json', 'tmp_name' => $tmp_file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp_file)]);
        $stored = [];

        Helpers::import(static fn (): bool => false, static function (string $key) use (&$stored): bool {
            $stored[] = $key;

            return true;
        }, true);

        unlink($tmp_file);

        $this->assertSame(["bin\xff"], $stored);
    }

    /**
     * @throws JsonException
     */
    public function testImportCountsNonScalarFieldsAsFailed(): void {
        $tmp_file = (string) tempnam(sys_get_temp_dir(), 'pu-');
        file_put_contents($tmp_file, json_encode([['key' => ['a'], 'value' => 'v', 'ttl' => 0], ['key' => 'b', 'value' => ['v'], 'ttl' => 0]], JSON_THROW_ON_ERROR));
        Request::setFile('import', ['name' => 'i.json', 'type' => 'application/json', 'tmp_name' => $tmp_file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp_file)]);

        $result = Helpers::import(static fn (): bool => false, static fn (): bool => true, true);

        unlink($tmp_file);

        $this->assertSame(['imported' => 0, 'skipped' => 0, 'failed' => 2, 'error' => null], $result);
    }

    public function testExportBatchesLimitTheNumberOfKeys(): void {
        $batches = iterator_to_array(Helpers::exportBatches(array_fill(0, 5, ['key' => 'k']), 2), false);

        $this->assertSame([2, 2, 1], array_map(count(...), $batches));
    }

    public function testExportBatchesLimitTheSize(): void {
        $keys = array_map(static fn (int $size): array => ['key' => 'k', 'info' => ['bytes_size' => $size]], [60, 60, 500, 10]);

        $this->assertSame([1, 1, 1, 1], array_map(count(...), iterator_to_array(Helpers::exportBatches($keys, 100, 100), false)));
    }

    /**
     * @throws JsonException
     */
    public function testDeleteKeyIgnoresOtherTypes(): void {
        Request::setPost('delete', json_encode([['a'], 1, base64_encode('pu-key')], JSON_THROW_ON_ERROR));

        $deleted = [];

        Helpers::deleteKey(static function (string $key) use (&$deleted): bool {
            $deleted[] = $key;

            return true;
        });

        Request::unsetPost('delete');

        $this->assertSame(['pu-key'], $deleted);
    }

    public function testNumericFoldersAreNotMixedWithKeys(): void {
        $keys = array_map(static fn (string $key): array => ['key' => $key], ['user:1', 'user:2', 'user:0:name', 'user:1:x']);
        $user = array_values(Helpers::keysTree($keys, ':'))[0];
        $folders = array_filter($user['children'], static fn (array $item): bool => $item['type'] === 'folder');

        $this->assertSame(4, $user['count']);
        $this->assertCount(4, $user['children']);
        $this->assertSame(['user:0', 'user:1'], array_column($folders, 'path'));
    }

    public function testServersWithoutAHostHaveTheirOwnId(): void {
        $this->assertNotSame(Helpers::getServerId(['path' => '/a.sock']), Helpers::getServerId(['path' => '/b.sock']));
        $this->assertNotSame(Helpers::getServerId(['nodes' => ['a:1']]), Helpers::getServerId(['nodes' => ['b:1']]));
        $this->assertSame('Localhost - 127.0.0.1:6379', Helpers::getServerId(['name' => 'Localhost', 'host' => '127.0.0.1', 'port' => 6379]));
    }
}
