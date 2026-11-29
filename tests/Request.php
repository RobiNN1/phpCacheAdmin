<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

/**
 * The request the tested code reads. A plain $_GET = [...] in a test looks unused to the IDE.
 */
final class Request {
    /**
     * @param array<string, mixed> $query
     */
    public static function get(array $query): void {
        $_GET = $query;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function post(array $data): void {
        $_POST = $data;
    }
}
