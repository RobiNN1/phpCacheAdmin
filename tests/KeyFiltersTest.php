<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use RobiNN\Pca\KeyFilters;

final class KeyFiltersTest extends TestCase {
    protected function tearDown(): void {
        Request::get([]);
    }

    public function testDefaults(): void {
        $filters = new KeyFilters(['nf', 'expin']);

        $this->assertSame('contains', $filters->values['match']);
        $this->assertFalse($filters->active());
        $this->assertFalse($filters->narrowed());
        $this->assertNull($filters->matcher());
        $this->assertSame(['s', 'match', 'nf', 'expin'], $filters->params());
    }

    public function testUnsupportedFiltersAreIgnored(): void {
        Request::get(['nf' => '1', 'idle' => '60', 'type' => 'hash', 'match' => 'bogus']);
        $filters = new KeyFilters(['nf']);

        $this->assertTrue($filters->values['nf']);
        $this->assertSame(0, $filters->values['idle']);
        $this->assertSame('', $filters->values['type']);
        $this->assertSame('contains', $filters->values['match']);
    }

    public function testTypeMustBeAnOption(): void {
        Request::get(['type' => 'hash']);
        $this->assertSame('hash', (new KeyFilters(['type'], ['hash' => 'Hash']))->values['type']);

        Request::get(['type' => 'nope']);
        $this->assertSame('', (new KeyFilters(['type'], ['hash' => 'Hash']))->values['type']);
    }

    public function testOnlyType(): void {
        Request::get(['type' => 'hash', 's' => 'user']);
        $this->assertTrue((new KeyFilters(['type', 'noexp'], ['hash' => 'Hash']))->onlyType());

        Request::get(['type' => 'hash', 'noexp' => '1']);
        $this->assertFalse((new KeyFilters(['type', 'noexp'], ['hash' => 'Hash']))->onlyType());

        Request::get(['noexp' => '1']);
        $this->assertFalse((new KeyFilters(['type', 'noexp'], ['hash' => 'Hash']))->onlyType());
    }

    public function testMatchModes(): void {
        Request::get(['s' => 'User.']);
        $contains = (new KeyFilters([]))->matcher();
        $this->assertNotNull($contains);
        $this->assertTrue($contains('app:user.1'));
        $this->assertFalse($contains('app:userx1'));

        Request::get(['s' => 'app:', 'match' => 'prefix']);
        $prefix = (new KeyFilters([]))->matcher();
        $this->assertNotNull($prefix);
        $this->assertTrue($prefix('app:1'));
        $this->assertFalse($prefix('x:app:1'));

        Request::get(['s' => '^a~b$', 'match' => 'regex']);
        $regex = (new KeyFilters([]))->matcher();
        $this->assertNotNull($regex);
        $this->assertTrue($regex('a~b'));
    }

    public function testInvalidRegexMatchesNothing(): void {
        Request::get(['s' => '(', 'match' => 'regex']);
        $filters = new KeyFilters([]);
        $matcher = $filters->matcher();

        $this->assertNotNull($matcher);
        $this->assertFalse($matcher('('));
        $this->assertStringContainsString('Invalid regular expression', (string) $filters->error);
    }

    public function testMatches(): void {
        Request::get(['noexp' => '1']);
        $filters = new KeyFilters(['noexp']);
        $this->assertTrue($filters->matches(['ttl' => -1]));
        $this->assertFalse($filters->matches(['ttl' => 10]));

        Request::get(['expin' => '60', 'minsize' => '10', 'maxsize' => '100', 'idle' => '30', 'nf' => '1', 'type' => 'list']);
        $filters = new KeyFilters(['expin', 'minsize', 'maxsize', 'idle', 'nf', 'type'], ['list' => 'List']);
        $meta = ['ttl' => 30, 'size' => 50, 'idle' => 60, 'read' => false, 'type' => 'list'];

        $this->assertTrue($filters->matches($meta));
        $this->assertFalse($filters->matches(['ttl' => -1] + $meta));
        $this->assertFalse($filters->matches(['ttl' => 120] + $meta));
        $this->assertFalse($filters->matches(['size' => 5] + $meta));
        $this->assertFalse($filters->matches(['size' => 500] + $meta));
        $this->assertFalse($filters->matches(['idle' => 10] + $meta));
        $this->assertFalse($filters->matches(['read' => true] + $meta));
        $this->assertFalse($filters->matches(['type' => 'hash'] + $meta));
    }

    public function testView(): void {
        Request::get(['dashboard' => 'redis', 'db' => '2', 's' => 'x', 'p' => '3']);
        $view = (new KeyFilters(['nf']))->view(7, ['nf' => 'Never hit'], null);

        $this->assertSame(7, $view['matching']);
        $this->assertTrue($view['open']);
        $this->assertNull($view['delete']);
        $this->assertSame('Never hit', $view['labels']['nf']);
        $this->assertSame(['dashboard' => 'redis', 'db' => '2'], $view['query']); // the page and the search are not kept
    }

    public function testRegexWithAnEscapedTilde(): void {
        Request::get(['s' => 'a\\~b', 'match' => 'regex']);
        $filters = new KeyFilters([]);
        $matcher = $filters->matcher();

        $this->assertNotNull($matcher);
        $this->assertTrue($matcher('a~b'));
        $this->assertNull($filters->error);
    }
}
