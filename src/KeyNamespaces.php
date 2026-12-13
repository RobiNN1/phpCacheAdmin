<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

/**
 * Namespace view: keys grouped by prefix, one level at a time. The browser sums up the batches of each request.
 */
class KeyNamespaces {
    /**
     * Direct keys listed on one level, more are left to the table view.
     */
    public const KEYS_LIMIT = 500;


    public static function shown(): bool {
        return Http::get('view', Config::get('listview', 'table')) === 'namespaces' && !isset($_GET['export_btn']);
    }

    /**
     * The page reads no keys, so an invalid regex would only show up as an empty list.
     */
    public static function alertInvalidSearch(KeyFilters $filters): void {
        if ($filters->error !== null && $filters->pattern() !== null) {
            Helpers::alert($filters->error, 'error');
        }
    }

    /**
     * @param iterable<int|string, int> $sizes Key => size in bytes, only keys inside the prefix.
     *
     * @return array{
     *     namespaces: array<int, array{name: string, count: int, size: int, nested: bool}>,
     *     direct: array{count: int, size: int},
     *     keys: array<int, array{0: string, 1: int}>
     * }
     */
    public static function group(iterable $sizes, string $prefix, string $separator, int $keys_limit = self::KEYS_LIMIT): array {
        $offset = $prefix === '' ? 0 : strlen($prefix.$separator);
        $namespaces = [];
        $direct = ['count' => 0, 'size' => 0];
        $keys = [];

        $separator_length = strlen($separator);

        foreach ($sizes as $key => $size) {
            $key = (string) $key;
            $position = $separator === '' ? false : strpos($key, $separator, $offset);

            if ($position === false) {
                $direct['count']++;
                $direct['size'] += $size;

                if (count($keys) < $keys_limit) {
                    $keys[] = [$key, $size];
                }

                continue;
            }

            $name = substr($key, $offset, $position - $offset);

            $namespaces[$name] ??= ['name' => $name, 'count' => 0, 'size' => 0, 'nested' => false];

            $namespaces[$name]['count']++;
            $namespaces[$name]['size'] += $size;

            if (!$namespaces[$name]['nested'] && strpos($key, $separator, $position + $separator_length) !== false) {
                $namespaces[$name]['nested'] = true;
            }
        }

        return ['namespaces' => array_values($namespaces), 'direct' => $direct, 'keys' => $keys];
    }

    /**
     * How many keys a namespace request may still list (nskeys), at most KEYS_LIMIT.
     */
    public static function keysLimit(): int {
        return min(self::KEYS_LIMIT, max(0, Http::get('nskeys', self::KEYS_LIMIT)));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data): string {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }

        return Helpers::ajaxJson($data);
    }

    public static function error(string $message): string {
        return self::json(['error' => $message, 'alert' => Helpers::alert($message, 'error')]);
    }

    /**
     * One request of deleting a namespace, the browser repeats it until the cursor is '0'.
     *
     * @param callable(string, string): array{cursor: string, deleted: int} $step
     */
    public static function delete(callable $step): string {
        if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
            return self::error('Invalid CSRF token.');
        }

        $namespace = (string) Http::post('namespace', '');

        if ($namespace === '') {
            return self::error('No namespace is selected.');
        }

        $result = $step($namespace, (string) Http::post('cursor', '0'));
        $deleted = max(0, (int) Http::post('deleted', 0)) + $result['deleted'];
        $done = $result['cursor'] === '0';

        return self::json([
            'cursor'  => $result['cursor'],
            'deleted' => $deleted,
            'alert'   => $done ? Helpers::alert(sprintf('%s %s from "%s" deleted.', Format::number($deleted), $deleted === 1 ? 'key' : 'keys', $namespace), 'success') : null,
        ]);
    }

    /**
     * Glob of every key inside the namespace.
     */
    public static function glob(string $namespace, string $separator): string {
        return addcslashes($namespace.$separator, '*?[]\\').'*';
    }
}
