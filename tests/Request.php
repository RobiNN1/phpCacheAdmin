<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

/**
 * The request the tested code reads. A write to $_GET in a test looks unused to the IDE.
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

    /**
     * @param array<string, mixed> $files
     */
    public static function files(array $files): void {
        $_FILES = $files;
    }

    public static function setGet(string $name, mixed $value): void {
        $_GET[$name] = $value;
    }

    public static function setPost(string $name, mixed $value): void {
        $_POST[$name] = $value;
    }

    public static function setFile(string $name, mixed $value): void {
        $_FILES[$name] = $value;
    }

    public static function unsetGet(string ...$names): void {
        foreach ($names as $name) {
            unset($_GET[$name]);
        }
    }

    public static function unsetPost(string ...$names): void {
        foreach ($names as $name) {
            unset($_POST[$name]);
        }
    }

    public static function unsetFile(string ...$names): void {
        foreach ($names as $name) {
            unset($_FILES[$name]);
        }
    }
}
