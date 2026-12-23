<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests\Dashboards\Server;

use ReflectionException;
use RobiNN\Pca\Config;
use RobiNN\Pca\Dashboards\Server\ServerDashboard;
use RobiNN\Pca\Template;
use Tests\TestCase;

final class ServerTest extends TestCase {
    private string $tmpdir = '';

    protected function tearDown(): void {
        if ($this->tmpdir !== '') {
            array_map(unlink(...), [$this->tmpdir.'/.htaccess', ...glob($this->tmpdir.'/*') ?: []]);
            rmdir($this->tmpdir);
            putenv('PCA_TMPDIR');
            Config::reset();
        }
    }

    public function testDashboard(): void {
        $html = (new ServerDashboard(new Template()))->dashboard();

        foreach (['PHP memory usage', PHP_VERSION, 'Loaded php.ini', 'Disabled functions', 'Loaded extensions', 'Core'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    /**
     * @throws ReflectionException
     */
    public function testUsageTile(): void {
        $tile = $this->callPrivate(new ServerDashboard(new Template()), 'usageTile', 'RAM', 3 * 1024 ** 3, 8 * 1024 ** 3);

        $this->assertSame('RAM', $tile['label']);
        $this->assertEqualsWithDelta(37.5, $tile['percent'], 0.001);
        $this->assertStringContainsString('free', (string) $tile['note']);
    }

    /**
     * @throws ReflectionException
     */
    public function testDamagedStatsCacheIsReplaced(): void {
        $this->tmpdir = sys_get_temp_dir().'/pu-server-'.uniqid('', true);
        mkdir($this->tmpdir);
        putenv('PCA_TMPDIR='.$this->tmpdir);
        Config::reset();

        $dashboard = new ServerDashboard(new Template());
        $this->callPrivate($dashboard, 'cachedStats');
        $file = (string) (glob($this->tmpdir.'/pca_server_resources_*.json')[0] ?? '');
        file_put_contents($file, '{"broken');

        $this->assertArrayHasKey('disk', $this->callPrivate($dashboard, 'cachedStats'));
        $this->assertJson((string) file_get_contents($file));
    }
}
