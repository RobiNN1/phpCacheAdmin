<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use JsonException;
use Random\RandomException;
use ReflectionException;
use ReflectionMethod;
use RobiNN\Pca\Helpers;

abstract class TestCase extends \PHPUnit\Framework\TestCase {
    /**
     * @throws ReflectionException
     */
    public function callPrivate(object $object, string $method, mixed ...$args): mixed {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    public static function skipWithoutServer(string $address, string $name): void {
        $socket = @stream_socket_client('tcp://'.$address, $errno, $errstr, 1);

        if ($socket === false) {
            self::markTestSkipped('No '.$name.' on '.$address.'. Skipping tests.');
        }

        fclose($socket);
    }

    /**
     * @param array<int, string>|string $keys
     */
    public function deleteKeysHelper(array|string $keys, callable $delete_key): void {
        $keys_b64 = is_array($keys) ? array_map(base64_encode(...), $keys) : base64_encode($keys);

        try {
            Request::setPost('delete', json_encode($keys_b64, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            //
        }

        $this->assertSame(
            Helpers::alert(is_array($keys) ? 'Keys have been deleted.' : 'Key "'.$keys.'" has been deleted.', 'success'),
            Helpers::deleteKey($delete_key)
        );
    }

    public function setCsrfToken(bool $valid = true): void {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $_SESSION['csrf_token'] = 'pu-test-csrf';
        Request::setPost('csrf_token', $valid ? 'pu-test-csrf' : 'invalid-token');
    }

    /**
     * @return array<int, mixed>
     * @throws RandomException
     */
    public static function keysProvider(): array {
        return [
            ['string', 'phpCacheAdmin', 'phpCacheAdmin'],
            ['int', 23, '23'],
            ['float', 23.99, '23.99'],
            ['gzcompress', gzcompress('test'), gzcompress('test')],
            ['gzencode', gzencode('test'), gzencode('test')],
            ['gzdeflate', gzdeflate('test'), gzdeflate('test')],
            ['array', ['key1', 'key2'], 'a:2:{i:0;s:4:"key1";i:1;s:4:"key2";}'],
            ['object', (object) ['key1', 'key2'], 'O:8:"stdClass":2:{s:1:"0";s:4:"key1";s:1:"1";s:4:"key2";}'],
            ['multiline', "line one\r\nline two\r\nline three", "line one\r\nline two\r\nline three"],
            ['protocol_end', "first\r\nEND\r\nlast", "first\r\nEND\r\nlast"],
            ['binary_large', $binary = random_bytes(100_000), $binary], // forces multi-chunk socket reads
        ];
    }

    /**
     * @param array<int|string, mixed> $keys
     *
     * @return array<int|string, mixed>
     */
    public function sortKeys(array $keys): array {
        usort($keys, static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));

        return $keys;
    }

    /**
     * @param array<int|string, mixed> $tree
     *
     * @return array<int|string, mixed>
     */
    public function sortTreeKeys(array $tree): array {
        foreach ($tree as &$item) {
            if (isset($item['children'])) {
                usort($item['children'], static fn (array $a, array $b): int => strcmp((string) $a['key'], (string) $b['key']));
                $item['children'] = $this->sortTreeKeys($item['children']);
            }
        }

        return $tree;
    }

    /**
     * @param array<int|string, mixed> $data
     * @param array<string>            $fields
     *
     * @return array<int|string, mixed>
     */
    public function normalizeInfoFields(array $data, array $fields): array {
        return array_map(static function (array $item) use ($fields): array {
            foreach ($fields as $field) {
                if (isset($item['info'][$field])) {
                    $item['info'][$field] = 0;
                }
            }

            if (isset($item['children']) && is_array($item['children'])) {
                $item['children'] = array_map(static function (array $child) use ($fields): array {
                    foreach ($fields as $field) {
                        if (isset($child['info'][$field])) {
                            $child['info'][$field] = 0;
                        }
                    }

                    return $child;
                }, $item['children']);
            }

            return $item;
        }, $data);
    }
}
