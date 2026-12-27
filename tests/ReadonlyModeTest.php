<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use JsonException;
use ReflectionException;
use ReflectionMethod;
use RobiNN\Pca\Admin;
use RobiNN\Pca\Config;
use RobiNN\Pca\ReadonlyMode;

final class ReadonlyModeTest extends TestCase {
    protected function setUp(): void {
        Request::get([]);
        Request::post([]);
        Request::files([]);
    }

    protected function tearDown(): void {
        putenv('PCA_READONLY');
        Config::reset();

        Request::get([]);
        Request::post([]);
        Request::files([]);
    }

    private function setReadonly(bool $enabled): void {
        putenv('PCA_READONLY='.($enabled ? 'true' : 'false'));
        Config::reset();
    }

    public function testDisabledKeepsActions(): void {
        $this->setReadonly(false);
        Request::setGet('delete', '1');

        $this->assertNull(ReadonlyMode::guard());
        $this->assertArrayHasKey('delete', $_GET);
    }

    public function testEnabled(): void {
        $this->setReadonly(true);

        $this->assertTrue(ReadonlyMode::enabled());
    }

    public function testStripsGetActions(): void {
        $this->setReadonly(true);
        Request::setGet('deleteall', '1');
        Request::setGet('form', 'new');

        $this->assertNull(ReadonlyMode::guard());
        $this->assertArrayNotHasKey('deleteall', $_GET);
        $this->assertArrayNotHasKey('form', $_GET);
    }

    public function testStripsPostActions(): void {
        $this->setReadonly(true);
        Request::setPost('submit', '1');
        Request::setPost('kill_client', '123');

        $this->assertNull(ReadonlyMode::guard());
        $this->assertArrayNotHasKey('submit', $_POST);
        $this->assertArrayNotHasKey('kill_client', $_POST);
    }

    public function testStripsImportFile(): void {
        $this->setReadonly(true);
        Request::setFile('import', ['tmp_name' => '/tmp/upload', 'error' => UPLOAD_ERR_OK]);

        $this->assertNull(ReadonlyMode::guard());
        $this->assertArrayNotHasKey('import', $_FILES);
    }

    public function testAjaxDeleteReturnsAlert(): void {
        $this->setReadonly(true);
        Request::setGet('ajax', '');
        Request::setGet('delete', '1');

        $response = ReadonlyMode::guard();

        $this->assertIsString($response);
        $this->assertStringContainsString(ReadonlyMode::MESSAGE, $response);
        $this->assertArrayNotHasKey('delete', $_GET);
    }

    /**
     * @throws JsonException
     */
    public function testAjaxConsoleReturnsJsonError(): void {
        $this->setReadonly(true);
        Request::setGet('ajax', '');
        Request::setGet('console', '');
        Request::setPost('command', 'FLUSHALL');

        $this->assertSame(json_encode(['error' => ReadonlyMode::MESSAGE], JSON_THROW_ON_ERROR), ReadonlyMode::guard());
        $this->assertArrayNotHasKey('command', $_POST);
    }

    public function testOptedOutDashboardKeepsItsActions(): void {
        $this->setReadonly(true);
        Request::setGet('deleteall', '1');
        Request::setGet('delete', '1');

        $this->assertNull(ReadonlyMode::guard(false));
        $this->assertArrayHasKey('deleteall', $_GET);
        $this->assertArrayHasKey('delete', $_GET);
    }

    public function testBlocksIsFalseForOptedOutDashboard(): void {
        $this->setReadonly(true);

        $this->assertTrue(ReadonlyMode::blocks());
        $this->assertFalse(ReadonlyMode::blocks(false));
    }

    public function testReadRequestPassesThrough(): void {
        $this->setReadonly(true);
        Request::setGet('dashboard', 'redis');
        Request::setGet('tab', 'keys');

        $this->assertNull(ReadonlyMode::guard());
        $this->assertSame('redis', $_GET['dashboard']);
    }

    public function testServerCanBeReadonlyOnItsOwn(): void {
        $this->setReadonly(false);
        Request::setPost('delete_matching', '1');
        Request::setPost('change_ttl', '1');

        $this->assertFalse(ReadonlyMode::enabled(['host' => '127.0.0.1']));
        $this->assertTrue(ReadonlyMode::enabled(['host' => '127.0.0.1', 'readonly' => true]));
        $this->assertFalse(ReadonlyMode::blocks(false, ['readonly' => true]));

        ReadonlyMode::guard(true, ['readonly' => true]);

        $this->assertArrayNotHasKey('delete_matching', $_POST);
        $this->assertArrayNotHasKey('change_ttl', $_POST);
    }

    /**
     * @throws ReflectionException
     */
    public function testReadonlyServerIsFoundInAListWithGaps(): void {
        putenv('PCA_REDIS_9_HOST=127.0.0.1');
        putenv('PCA_REDIS_9_READONLY=true');
        Config::reset();
        Request::setGet('server', '9');

        try {
            $server = (new ReflectionMethod(Admin::class, 'currentServer'))->invoke(new Admin(), 'redis');

            $this->assertTrue(ReadonlyMode::enabled($server));
        } finally {
            putenv('PCA_REDIS_9_HOST');
            putenv('PCA_REDIS_9_READONLY');
        }
    }
}
