<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RobiNN\Pca\Config;
use RobiNN\Pca\Http;

final class HttpTest extends TestCase {
    public function testQueryStringAppendsParams(): void {
        $_SERVER['REQUEST_URI'] = '/?dashboard=server';

        $this->assertSame('?dashboard=server&param1=yes&param2=0', Http::queryString([], ['param1' => 'yes', 'param2' => 0]));
    }

    public function testQueryStringKeepsOnlyGivenParams(): void {
        $_SERVER['REQUEST_URI'] = '/?dashboard=redis&server=6&p=3';

        $this->assertSame('?dashboard=redis&server=6', Http::queryString(['server']));
    }

    public function testQueryStringWithKeptAndAppendedParams(): void {
        $_SERVER['REQUEST_URI'] = '/?dashboard=redis&server=6&p=3&random=query&&view=key';

        $this->assertSame('?dashboard=redis&server=6&view=key&key=test', Http::queryString(['server', 'view'], ['key' => 'test']));
    }

    public function testQueryStringKeepsTheTab(): void {
        $_SERVER['REQUEST_URI'] = '/?dashboard=redis&tab=keys&p=2';

        $this->assertSame('?dashboard=redis&tab=keys&view=key&key=test', Http::queryString([], ['view' => 'key', 'key' => 'test']));
    }

    public function testQueryStringAdditionalWinsOverKeptParams(): void {
        $_SERVER['REQUEST_URI'] = '/?dashboard=redis&s=old&p=2';

        $this->assertSame('?dashboard=redis&s=new', Http::queryString([], ['s' => 'new']));
    }

    public function testGetString(): void {
        Request::setGet('test-string', 'data');
        $this->assertSame('data', Http::get('test-string', ''));

        Request::setGet('test-string-default', null);
        $this->assertSame('default', Http::get('test-string-default', 'default'));

        Request::setGet('test-string-empty', '');
        $this->assertSame('', Http::get('test-string-empty', ''));
    }

    public function testGetSanitizesSpecialChars(): void {
        Request::setGet('test-special', 'a<b>&"c');
        $this->assertSame('a&lt;b&gt;&amp;&quot;c', Http::get('test-special', ''));
    }

    public function testGetRawKeepsSpecialChars(): void {
        Request::setGet('test-raw', 'a<b>&"c');
        $this->assertSame('a<b>&"c', Http::get('test-raw', '', true));
    }

    public function testGetWithArrayValueReturnsDefault(): void {
        Request::setGet('test-array', ['a', 'b']);
        $this->assertSame('default', Http::get('test-array', 'default'));
        $this->assertSame(8, Http::get('test-array', 8));
        $this->assertSame('default', Http::get('test-array', 'default', true));
    }

    public function testGetInt(): void {
        Request::setGet('test-int', 4646);
        $this->assertSame(4646, Http::get('test-int', 0));

        Request::setGet('test-int-default', null);
        $this->assertSame(8888, Http::get('test-int-default', 8888));

        Request::setGet('test-int-empty', '');
        $this->assertSame(0, Http::get('test-int-empty', 0));
    }

    public function testPostString(): void {
        Request::setPost('test-string', 'data');
        $this->assertSame('data', Http::post('test-string', ''));

        Request::setPost('test-string-default', null);
        $this->assertSame('default', Http::post('test-string-default', 'default'));

        Request::setPost('test-string-empty', '');
        $this->assertSame('', Http::post('test-string-empty', ''));
    }

    public function testPostWithArrayValueReturnsDefault(): void {
        Request::setPost('test-array', ['a', 'b']);
        $this->assertSame('default', Http::post('test-array', 'default'));
        $this->assertSame(8, Http::post('test-array', 8));
    }

    public function testPostInt(): void {
        Request::setPost('test-int', 4646);
        $this->assertSame(4646, Http::post('test-int', 0));

        Request::setPost('test-int-default', null);
        $this->assertSame(8888, Http::post('test-int-default', 8888));

        Request::setPost('test-int-empty', '');
        $this->assertSame(0, Http::post('test-int-empty', 0));
    }

    public function testServer(): void {
        $_SERVER['PU_TEST'] = 443;
        $_SERVER['PU_ARRAY'] = ['x'];

        $this->assertSame('443', Http::server('PU_TEST'));
        $this->assertSame('default', Http::server('PU_ARRAY', 'default'));
        $this->assertSame('', Http::server('PU_MISSING'));

        unset($_SERVER['PU_TEST'], $_SERVER['PU_ARRAY']);
    }

    /**
     * @return Iterator<string, array{bool, array<string, string>}>
     */
    public static function httpsProvider(): Iterator {
        yield 'none' => [false, []];
        yield 'on' => [true, ['HTTPS' => 'on']];
        yield 'off' => [false, ['HTTPS' => 'off']];
        yield 'empty' => [false, ['HTTPS' => '']];
        yield 'proxy' => [true, ['HTTP_X_FORWARDED_PROTO' => 'https']];
        yield 'port' => [true, ['SERVER_PORT' => '443']];
        yield 'other port' => [false, ['SERVER_PORT' => '80']];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('httpsProvider')]
    public function testIsHttps(bool $expected, array $values): void {
        $server = $_SERVER;
        $_SERVER = $values;

        try {
            $this->assertSame($expected, Http::isHttps());
        } finally {
            $_SERVER = $server;
        }
    }

    /**
     * @return Iterator<string, array{0: bool, 1: string, 2: ?string, 3: ?string}>
     */
    public static function allowedHostProvider(): Iterator {
        yield 'no list allows any host' => [true, '', 'evil.example', 'http://evil.example'];
        yield 'listed host with port' => [true, '["127.0.0.1"]', '127.0.0.1:51234', null];
        yield 'listed host, same origin' => [true, '["127.0.0.1"]', '127.0.0.1:51234', 'http://127.0.0.1:51234'];
        yield 'case insensitive' => [true, '["LocalHost"]', 'localhost:8080', null];
        yield 'dns rebinding host' => [false, '["127.0.0.1","localhost"]', 'evil.example:51234', null];
        yield 'foreign origin' => [false, '["127.0.0.1"]', '127.0.0.1:51234', 'http://evil.example'];
        yield 'null origin' => [false, '["127.0.0.1"]', '127.0.0.1:51234', 'null'];
        yield 'missing host' => [false, '["127.0.0.1"]', null, null];
    }

    #[DataProvider('allowedHostProvider')]
    public function testIsAllowedHost(bool $expected, string $allowed, ?string $host, ?string $origin): void {
        $server = $_SERVER;

        putenv($allowed === '' ? 'PCA_ALLOWEDHOSTS' : 'PCA_ALLOWEDHOSTS='.$allowed);
        Config::reset();

        unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_ORIGIN']);

        if ($host !== null) {
            $_SERVER['HTTP_HOST'] = $host;
        }

        if ($origin !== null) {
            $_SERVER['HTTP_ORIGIN'] = $origin;
        }

        try {
            $this->assertSame($expected, Http::isAllowedHost());
        } finally {
            putenv('PCA_ALLOWEDHOSTS');
            Config::reset();
            $_SERVER = $server;
        }
    }
}
