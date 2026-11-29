<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use RobiNN\Pca\Config;
use RobiNN\Pca\KeyNamespaces;

final class KeyNamespacesTest extends TestCase {
    protected function tearDown(): void {
        Request::get([]);
        Config::reset();
    }

    public function testTopLevel(): void {
        $group = KeyNamespaces::group([
            'app:user:1'    => 10,
            'app:user:2'    => 20,
            'app:config'    => 5,
            'cache:page:/a' => 100,
            'lonely'        => 1,
        ], '', ':');

        $this->assertSame([
            ['name' => 'app', 'count' => 3, 'size' => 35, 'nested' => true],
            ['name' => 'cache', 'count' => 1, 'size' => 100, 'nested' => true],
        ], $group['namespaces']);
        $this->assertSame(['count' => 1, 'size' => 1], $group['direct']);
        $this->assertSame([['lonely', 1]], $group['keys']);
    }

    public function testInsideNamespace(): void {
        $group = KeyNamespaces::group([
            'app:user:1' => 10,
            'app:user:2' => 20,
            'app:config' => 5,
        ], 'app', ':');

        $this->assertSame([['name' => 'user', 'count' => 2, 'size' => 30, 'nested' => false]], $group['namespaces']);
        $this->assertSame(['count' => 1, 'size' => 5], $group['direct']);
        $this->assertSame([['app:config', 5]], $group['keys']);
    }

    public function testKeysLimitKeepsTheCounts(): void {
        // PHP turns numeric keys into ints, they still come back as strings.
        $group = KeyNamespaces::group([1 => 3, 2 => 4, 3 => 5], '', ':', 2);

        $this->assertSame(['count' => 3, 'size' => 12], $group['direct']);
        $this->assertSame([['1', 3], ['2', 4]], $group['keys']);
    }

    public function testMultiCharacterAndEmptySeparator(): void {
        $group = KeyNamespaces::group(['a::b::c' => 1, 'a::d' => 2], 'a', '::');
        $this->assertSame([['name' => 'b', 'count' => 1, 'size' => 1, 'nested' => false]], $group['namespaces']);
        $this->assertSame([['a::d', 2]], $group['keys']);

        $group = KeyNamespaces::group(['a:b' => 1], '', '');
        $this->assertSame([], $group['namespaces']);
        $this->assertSame(1, $group['direct']['count']);
    }

    public function testGlobEscapesTheNamespace(): void {
        $this->assertSame('app:*', KeyNamespaces::glob('app', ':'));
        $this->assertSame('a\*b\[1\]\?:*', KeyNamespaces::glob('a*b[1]?', ':'));
    }

    public function testShown(): void {
        $this->assertFalse(KeyNamespaces::shown());

        Request::get(['view' => 'namespaces']);
        $this->assertTrue(KeyNamespaces::shown());

        // The export still needs the keys.
        Request::setGet('export_btn', '1');
        $this->assertFalse(KeyNamespaces::shown());
    }
}
