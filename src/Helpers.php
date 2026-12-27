<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use JsonException;

class Helpers {
    /**
     * @param string $icon Icon name from `assets/icons/`, custom path or svg code.
     */
    public static function svg(string $icon, ?int $size = 16, ?string $class = null): string {
        static $cache = [];

        $cache_key = $icon.'|'.$size.'|'.$class;

        if (isset($cache[$cache_key])) {
            return $cache[$cache_key];
        }

        $file = is_file($icon) ? $icon : __DIR__.'/../assets/icons/'.$icon.'.svg';
        $content = is_file($file) ? trim(file_get_contents($file)) : $icon;

        preg_match('~<svg([^<>]*)>~', $content, $attributes);

        $size_attr = $size !== null ? ' width="'.$size.'" height="'.$size.'"' : '';
        $class_attr = $class !== null ? ' class="'.$class.'"' : '';
        $tag = '<svg'.($attributes[1] ?? '').$size_attr.$class_attr.'>';
        $svg = preg_replace('~<svg([^<>]*)>~', str_replace(['\\', '$'], ['\\\\', '\\$'], $tag), $content);
        $svg = preg_replace('/\s+/', ' ', $svg);

        return $cache[$cache_key] = str_replace("\n", '', $svg);
    }

    public static function makeDir(string $dir): bool {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        $htaccess = $dir.'/.htaccess';

        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
        }

        return true;
    }

    public static function alert(string $message, ?string $color = null): string {
        $template = Template::get();

        $alert = $template->render('components/alert', [
            'message'     => htmlspecialchars($message),
            'alert_color' => $color, // success/error
        ]);

        $template->addGlobal('alerts', $alert);

        return $alert;
    }

    /**
     * A save the form refuses: the error is shown and the form stays, with what was typed.
     */
    public static function formError(string $message): bool {
        Http::stopRedirect();
        self::alert($message, 'error');

        return false;
    }

    /**
     * @param array<int|string, mixed> $array
     *
     * @return array<int|string, mixed>
     */
    public static function convertTypesToString(array $array): array {
        foreach ($array as $name => $value) {
            if (is_array($value)) {
                $array[$name] = self::convertTypesToString($value);
            } elseif (is_bool($value)) {
                $array[$name] = $value ? 'true' : 'false';
            } elseif (is_null($value)) {
                $array[$name] = 'null';
            } elseif ($value === '') {
                $array[$name] = 'empty';
            } else {
                $array[$name] = $value;
            }
        }

        return $array;
    }

    public static function mixedToString(mixed $data): string {
        if (is_array($data) || is_object($data)) {
            $data = serialize($data);
        }

        return (string) $data;
    }

    /**
     * Get configuration info for a given extension.
     *
     * @return array<string, array<string, int|string|bool>>
     */
    public static function getExtIniInfo(string $extension): array {
        static $cache = [];

        if (isset($cache[$extension])) {
            return $cache[$extension];
        }

        if (!extension_loaded($extension)) {
            return $cache[$extension] = [];
        }

        $ini_config = array_map(static function (array $ini_value) {
            return $ini_value['local_value'];
        }, ini_get_all($extension));

        return $cache[$extension] = ['ini_config' => $ini_config];
    }

    public static function deleteKey(callable $delete_key): string {
        try {
            $keys = json_decode(Http::post('delete', ''), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $keys = [];
        }

        if (is_string($keys) && $delete_key(base64_decode($keys))) {
            return self::alert(sprintf('Key "%s" has been deleted.', base64_decode($keys)), 'success');
        }

        if (is_array($keys) && count($keys)) {
            foreach (array_filter($keys, is_string(...)) as $key) {
                $delete_key(base64_decode($key));
            }

            return self::alert('Keys have been deleted.', 'success');
        }

        return self::alert('No keys are selected.');
    }

    /**
     * @param callable(string): bool                                    $exists
     * @param callable(string, string, int, array<string, mixed>): bool $store The whole entry is passed last, e.g. for the Memcached flags.
     *
     * @return array{imported: int, skipped: int, failed: int, error: ?string}
     */
    public static function import(callable $exists, callable $store, bool $tests = false): array {
        $result = ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'error' => null];

        if (!isset($_FILES['import']) || $_FILES['import']['error'] !== UPLOAD_ERR_OK || (!$tests && !is_uploaded_file($_FILES['import']['tmp_name']))) {
            $result['error'] = 'No file was uploaded.';

            return self::finishImport($result, $tests);
        }

        $file = (string) file_get_contents($_FILES['import']['tmp_name']);

        try {
            $json = json_decode($file, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $result['error'] = 'The file is not valid JSON: '.$e->getMessage();

            return self::finishImport($result, $tests);
        }

        if (!is_array($json) || ($json !== [] && !array_is_list($json))) {
            $result['error'] = 'The file does not contain a list of keys.';

            return self::finishImport($result, $tests);
        }

        foreach ($json as $data) {
            if (!is_array($data) || !is_scalar($data['key'] ?? null) || !is_scalar($data['value'] ?? null) || !is_scalar($data['ttl'] ?? null)) {
                $result['failed']++;
                continue;
            }

            $key = is_string($data['key_base64'] ?? null) ? (string) base64_decode($data['key_base64']) : (string) $data['key'];

            // Existing keys are left untouched so that a backup never overwrites newer data.
            if ($exists($key)) {
                $result['skipped']++;
                continue;
            }

            if ($store($key, (string) $data['value'], (int) $data['ttl'], $data)) {
                $result['imported']++;
            } else {
                $result['failed']++;
            }
        }

        return self::finishImport($result, $tests);
    }

    /**
     * @param array{imported: int, skipped: int, failed: int, error: ?string} $result
     *
     * @return array{imported: int, skipped: int, failed: int, error: ?string}
     */
    private static function finishImport(array $result, bool $tests): array {
        if ($tests) {
            return $result;
        }

        Http::startSession();
        $_SESSION['pca_import_result'] = $result;

        Http::redirect(['view']);

        return $result;
    }

    /**
     * Alert with the result of the last import (shown once, after the redirect).
     */
    public static function importResultAlert(): string {
        Http::startSession();

        $result = $_SESSION['pca_import_result'] ?? null;
        unset($_SESSION['pca_import_result']);

        if (!is_array($result)) {
            return '';
        }

        if (($result['error'] ?? null) !== null) {
            return self::alert((string) $result['error'], 'error');
        }

        $parts = [];

        if ($result['imported'] > 0) {
            $parts[] = $result['imported'].' imported';
        }

        if ($result['skipped'] > 0) {
            $parts[] = $result['skipped'].' skipped (already exist)';
        }

        if ($result['failed'] > 0) {
            $parts[] = $result['failed'].' failed';
        }

        if ($parts === []) {
            return self::alert('The file contained no keys to import.', 'error');
        }

        return self::alert('Import finished: '.implode(', ', $parts).'.', $result['failed'] > 0 ? 'error' : 'success');
    }

    /**
     * Groups keys that can be read with one pipelined request. The server queues all the replies in its memory, so both the number
     * of keys and their size (info.bytes_size) are limited.
     *
     * @param iterable<int, array<string, mixed>> $keys
     *
     * @return iterable<int, array<int, array<string, mixed>>>
     */
    public static function exportBatches(iterable $keys, int $max_keys = 100, int $max_bytes = 1_048_576): iterable {
        $batch = [];
        $bytes = 0;

        foreach ($keys as $key) {
            $size = (int) ($key['info']['bytes_size'] ?? 0);

            if ($batch !== [] && (count($batch) >= $max_keys || $bytes + $size > $max_bytes)) {
                yield $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $key;
            $bytes += $size;
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * The file is sent entry by entry, a large export would not fit into the memory limit.
     *
     * @param iterable<int, mixed> $keys
     * @param callable             $value Gets the key and its item from $keys. Returns the value, an array with the value and more fields
     *                                    for the entry, or null when the key is gone.
     */
    public static function export(iterable $keys, string $filename, callable $value, bool $tests = false): ?string {
        if (!$tests) {
            // Other requests of the user would wait for the whole export.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $safe_filename = preg_replace('/[\x00-\x1f"\\\\]+/', '', $filename);
            header('Content-disposition: attachment; filename="'.$safe_filename.'.json"');
            header('Content-Type: application/json');
        }

        $output = '';
        $separator = '[';

        foreach (self::exportEntries($keys, $value) as $entry) {
            try {
                $json = $separator.json_encode($entry, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue; // The dashboards return values as hex or base64, which can always be encoded.
            }

            $separator = ',';

            if ($tests) {
                $output .= $json;
            } else {
                echo $json;
            }
        }

        $end = $separator === '[' ? '[]' : ']';

        if ($tests) {
            return $output.$end;
        }

        echo $end;
        exit;
    }

    /**
     * @param iterable<int, mixed> $keys
     *
     * @return iterable<int, array<string, mixed>>
     */
    private static function exportEntries(iterable $keys, callable $value): iterable {
        foreach ($keys as $key) {
            $val = $value($key['key'], $key);
            if ($val === null) {
                continue;
            }

            $ttl = $key['info']['ttl'] ?? $key['ttl'] ?? 0;
            $ttl = is_int($ttl) ? $ttl : 0;

            $entry = [
                'key' => $key['key'],
                'ttl' => $ttl === -1 ? 0 : $ttl,
            ];

            // JSON cannot hold a binary key.
            if (preg_match('//u', (string) $key['key']) !== 1) {
                $entry['key'] = mb_scrub((string) $key['key'], 'UTF-8');
                $entry['key_base64'] = base64_encode((string) $key['key']);
            }

            yield is_array($val) ? $entry + $val : $entry + ['value' => $val];
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    public static function getServerTitle(array $server): string {
        $name = $server['name'] ?? 'Server';

        if (!empty($server['sentinels']) && is_array($server['sentinels'])) {
            return $name.' - '.($server['sentinelmaster'] ?? 'mymaster');
        }

        $host = isset($server['host']) ? ' - '.$server['host'] : '';
        $port = isset($server['port']) ? ':'.$server['port'] : '';

        return $name.$host.$port;
    }

    /**
     * The title alone is the same for servers without a host.
     *
     * @param array<string, mixed> $server
     */
    public static function getServerId(array $server): string {
        $title = self::getServerTitle($server);

        // The others keep the id they have always had, their metrics are stored under it.
        return $title === 'Server' ? $title.($server['path'] ?? '').implode(',', array_filter((array) ($server['nodes'] ?? []), is_scalar(...))) : $title;
    }

    public static function cronjobUrl(string $dashboard, int $server_id): string {
        $https = Http::isHttps();
        $host = Http::server('HTTP_HOST', 'localhost');
        $path = parse_url(Http::server('REQUEST_URI', '/'), PHP_URL_PATH) ?: '/';

        $url = ($https ? 'https' : 'http').'://'.$host.$path.'?dashboard='.$dashboard.'&server='.$server_id.'&ajax&metrics';

        $token = (string) Config::get('authtoken', '');

        if ($token !== '' && Auth::isEnabled()) {
            $url .= '&token='.rawurlencode($token);
        }

        return $url;
    }

    /**
     * @param array<int|string, mixed> $panels
     */
    public static function panels(array $panels): string {
        if (isset($panels['error']) && is_string($panels['error'])) {
            return htmlspecialchars($panels['error']);
        }

        $html = '';

        foreach ($panels as $panel) {
            if (is_array($panel) && $panel !== []) {
                $html .= Template::get()->render('partials/panel', [
                    'panel_title' => $panel['title'] ?? null,
                    'array'       => $panel['data'] ?? [],
                ]);
            }
        }

        return Template::get()->render('partials/side_panels', ['panels' => $html]);
    }

    /**
     * Colors a server can be marked with, e.g. red for production.
     *
     * @var array<string, string>
     */
    public const SERVER_COLORS = [
        'red'    => '#ef4444',
        'orange' => '#f97316',
        'amber'  => '#f59e0b',
        'green'  => '#22c55e',
        'teal'   => '#14b8a6',
        'blue'   => '#3b82f6',
        'violet' => '#8b5cf6',
        'pink'   => '#ec4899',
        'gray'   => '#6b7280',
    ];

    /**
     * A named color or a hex code from the server's 'color' option, null when it is not valid.
     */
    public static function serverColor(mixed $color): ?string {
        if (!is_string($color) || $color === '') {
            return null;
        }

        $color = strtolower(trim($color));

        return self::SERVER_COLORS[$color] ?? (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/', $color) === 1 ? $color : null);
    }

    /**
     * @param array<int, array<string, mixed>> $servers
     */
    public static function serverSelector(array $servers, int $selected): string {
        if (count($servers) === 1) {
            return '';
        }

        $options = array_map(self::getServerTitle(...), $servers);

        return Template::get()->render('components/select', [
            'id'            => 'server_select',
            'options'       => $options,
            'selected'      => $selected,
            'wrapper_class' => false,
            'aria_label'    => 'Server',
        ]);
    }

    /**
     * The sort column and direction, also set as template globals.
     *
     * @return array{0: string, 1: string}
     */
    private static function sortState(): array {
        $dir = (string) Http::get('sortdir', 'none');
        $column = (string) Http::get('sortcol', 'none');

        Template::get()->addGlobal('sortdir', $dir);
        Template::get()->addGlobal('sortcol', $column);

        return [$column, $dir];
    }

    /**
     * Sort the whole list before it is paginated.
     *
     * @param array<int, mixed>                          $items
     * @param array<string, callable(mixed): mixed|true> $columns
     *
     * @return array<int, mixed>
     */
    public static function sortBeforePaginate(array $items, array $columns): array {
        [$column, $dir] = self::sortState();
        $dir = strtolower($dir);

        if (!isset($columns[$column]) || !in_array($dir, ['asc', 'desc'], true)) {
            return $items;
        }

        $threshold = (int) Config::get('sortthreshold', 100_000);

        if ($threshold > 0 && count($items) > $threshold) {
            Template::get()->addGlobal('page_sort_only', true);

            return $items;
        }

        $getter = $columns[$column];

        if ($getter === true) {
            $dir === 'desc' ? rsort($items, SORT_NATURAL) : sort($items, SORT_NATURAL);

            return $items;
        }

        $values = array_map($getter, $items);
        $flags = array_filter($values, is_int(...)) === $values ? SORT_NUMERIC : SORT_NATURAL;
        $dir === 'desc' ? arsort($values, $flags) : asort($values, $flags);

        $sorted = [];

        foreach ($values as $index => $value) {
            $sorted[] = $items[$index];
        }

        return $sorted;
    }

    /**
     * The order of sortKeys() from one value per row.
     *
     * @param callable(string): (array<int, int|string>|null) $values Values of the sorted column by position, null for an unknown column.
     *
     * @return array<int, int>|null Positions in the sorted order, null when the list stays as it is.
     */
    public static function sortOrder(callable $values): ?array {
        [$column, $dir] = self::sortState();

        if (strtolower($dir) === 'none' || strtolower($column) === 'none') {
            return null;
        }

        $list = $values($column);

        if ($list === null) {
            return null;
        }

        // Like strnatcmp(), equal values keep their order.
        $list = array_map(strval(...), $list);
        strtolower($dir) === 'desc' ? arsort($list, SORT_NATURAL) : asort($list, SORT_NATURAL);

        return array_keys($list);
    }

    /**
     * @param array<int, array<string, mixed>> $keys
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sortKeys(array $keys): array {
        $order = self::sortOrder(static fn (string $column): array => array_map(static fn (array $key): mixed => $key['info'][$column] ?? '', $keys));

        if ($order === null) {
            return $keys;
        }

        $sorted = [];

        foreach ($order as $i) {
            $sorted[] = $keys[$i];
        }

        return $sorted;
    }

    /**
     * Build a folder tree from a flat list of keys, each item needs a 'key', the rest is copied to the leaf.
     *
     * @param array<int, array<string, mixed>> $keys
     * @param callable|null                    $leaf_name Optional formatter for the displayed leaf name.
     *
     * @return array<int|string, mixed>
     */
    public static function keysTree(array $keys, string $separator, ?callable $leaf_name = null): array {
        $tree = [];

        foreach ($keys as $key_item) {
            $key = (string) $key_item['key'];
            $parts = explode($separator, $key);
            $last = count($parts) - 1;

            /** @var array<int|string, mixed> $current */
            $current = &$tree;
            $path = '';

            foreach ($parts as $i => $part) {
                // With the separator it cannot be the index of a key.
                $folder = $part.$separator;
                $path = $path === '' ? $part : $path.$separator.$part;

                if ($i === $last) {
                    $current[] = [
                        'type' => 'key',
                        'name' => $leaf_name !== null ? $leaf_name($part) : $part,
                        ...$key_item,
                    ];
                } else {
                    $current[$folder] ??= [
                        'type'     => 'folder',
                        'name'     => $part,
                        'path'     => $path,
                        'children' => [],
                        'expanded' => false,
                    ];
                    $current = &$current[$folder]['children'];
                }
            }

            unset($current);
        }

        self::countChildren($tree);

        return $tree;
    }

    /**
     * @param array<int|string, mixed> &$tree
     */
    public static function countChildren(array &$tree): int {
        $count = 0;

        foreach ($tree as &$item) {
            if (isset($item['type']) && $item['type'] === 'folder') {
                $item['count'] = self::countChildren($item['children']);
                $count += $item['count'];
            } else {
                $count++;
            }
        }

        return $count;
    }

    public static function snakeCase(string $string): string {
        $string = preg_replace('/[^a-z0-9]+/i', ' ', $string);

        return strtolower(str_replace(' ', '_', trim($string)));
    }

    /**
     * The error in the format the ajax request expects (namespaces, panels and metrics read JSON).
     */
    public static function ajaxError(string $message): string {
        if (isset($_GET['namespaces']) || isset($_GET['deletenamespace'])) {
            return KeyNamespaces::error($message);
        }

        if (isset($_GET['panels']) || isset($_GET['metrics'])) {
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }

            return self::ajaxJson(['error' => $message]);
        }

        return self::alert($message, 'error');
    }

    /**
     * Runs the handler of the first route whose query parameters are all set, so the order matters.
     *
     * @param array<string, callable(): string> $routes  Keyed by the parameter, or several joined with a comma.
     * @param ?callable(): string               $default When no route matches.
     */
    public static function route(array $routes, ?callable $default = null): string {
        foreach ($routes as $params => $handler) {
            if (array_diff(explode(',', $params), array_keys($_GET)) === []) {
                return $handler();
            }
        }

        return $default !== null ? $default() : '';
    }

    /**
     * An array or an object from JSON, null for anything else, including invalid JSON (a damaged file, an unexpected response, ...).
     *
     * @return array<int|string, mixed>|null
     */
    public static function jsonArray(string $json, int $depth = 512): ?array {
        try {
            $data = json_decode($json, true, max(1, $depth), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<int|string, mixed> $data
     */
    public static function ajaxJson(array $data, int $flags = 0): string {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | $flags);
        } catch (JsonException) {
            return '{"error":"JSON encoding failed"}';
        }
    }

    /**
     * @param array<int|string, mixed> $panel_data
     */
    public static function getPanelsJson(array $panel_data): string {
        header('Content-Type: application/json');

        $api_data = [];

        if (isset($panel_data['error'])) {
            return self::ajaxJson($panel_data);
        }

        foreach ($panel_data as $panel) {
            if (empty($panel['title'])) {
                continue;
            }

            $section_key = self::snakeCase($panel['title']);
            $api_data[$section_key] = [];

            foreach ($panel['data'] as $key => $value) {
                if (is_int($key) && is_array($value) && $value !== []) {
                    $item_key = self::snakeCase($value[0]);
                    $api_data[$section_key][$item_key] = array_slice($value, 1);
                } else {
                    $item_key = self::snakeCase((string) $key);
                    $api_data[$section_key][$item_key] = $value;
                }
            }
        }

        return self::ajaxJson($api_data);
    }

    public static function utilizationStatus(float $percentage): string {
        return match (true) {
            $percentage > 80 => 'critical',
            $percentage > 50 => 'warning',
            default => 'healthy',
        };
    }

    public static function hitRateStatus(float $percentage): string {
        return match (true) {
            $percentage >= 80 => 'healthy',
            $percentage >= 50 => 'warning',
            default => 'critical',
        };
    }
}
