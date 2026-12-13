<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests\Dashboards\Server;

use ReflectionException;
use RobiNN\Pca\Dashboards\Server\ServerDashboard;
use RobiNN\Pca\Template;
use Tests\TestCase;

final class ServerTest extends TestCase {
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
}
