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
use RobiNN\Pca\Template;

final class TtlMacroTest extends TestCase {
    private function render(int|string $ttl): string {
        return (new Template())->render("{% import 'components/macros.twig' as macros %}{{ macros.ttl(ttl) }}", ['ttl' => $ttl], true);
    }

    /**
     * @return Iterator<string, array{int|string, string}>
     */
    public static function ttlProvider(): Iterator {
        yield 'days' => [90061, '<span data-ttl="90061" title="1 day 1 hour 1 minute 1 second">1 day</span>'];
        yield 'seconds' => [45, '<span data-ttl="45" title="45 seconds">45 seconds</span>'];
        yield 'expired' => [0, '<span data-ttl="0" title="Expired">Expired</span>'];
        yield 'removed key' => [-2, '<span data-ttl="-2" title="Expired">Expired</span>'];
        yield 'never expires' => ["Doesn't expire", 'Doesn&#039;t expire'];
    }

    #[DataProvider('ttlProvider')]
    public function testTtl(int|string $ttl, string $html): void {
        $this->assertSame($html, trim($this->render($ttl)));
    }
}
