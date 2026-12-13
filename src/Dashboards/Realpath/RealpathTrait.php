<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Realpath;

use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\KeyFilters;
use RobiNN\Pca\Paginator;

trait RealpathTrait {
    use RealpathHealth;

    /**
     * @var array<string, string>
     */
    private array $tabs = [
        'keys'   => 'Keys',
        'health' => 'Health',
    ];

    /**
     * @var array{used: int, total: int, ttl: int, open_basedir: string, entries: array<string, mixed>}|null
     */
    private ?array $cache_info = null;

    /**
     * @return array{used: int, total: int, ttl: int, open_basedir: string, entries: array<string, mixed>}
     */
    private function cacheInfo(): array {
        // realpath_cache_get() copies the whole cache, so it is read once.
        return $this->cache_info ??= $this->readCacheInfo();
    }

    /**
     * @return array{used: int, total: int, ttl: int, open_basedir: string, entries: array<string, mixed>}
     */
    private function readCacheInfo(): array {
        if ($this->remote === null) {
            return [
                'used'         => realpath_cache_size(),
                'total'        => Format::iniSizeToBytes((string) ini_get('realpath_cache_size')),
                'ttl'          => (int) ini_get('realpath_cache_ttl'),
                'open_basedir' => (string) ini_get('open_basedir'),
                'entries'      => realpath_cache_get(),
            ];
        }

        $data = $this->remote->fetched('realpath');
        $ini = (array) ($data['ini'] ?? []);

        return [
            'used'         => (int) ($data['size'] ?? 0),
            'total'        => Format::iniSizeToBytes((string) ($ini['realpath_cache_size'] ?? '')),
            'ttl'          => (int) ($ini['realpath_cache_ttl'] ?? 0),
            'open_basedir' => (string) ($ini['open_basedir'] ?? ''),
            'entries'      => (array) ($data['entries'] ?? []),
        ];
    }

    private function mainDashboard(): string {
        return $this->renderTab(match ($this->currentTab()) {
            'keys' => ['data' => $this->keysTab(), 'tpl' => 'dashboards/realpath'],
            'health' => ['data' => ['checks' => $this->getHealthChecks()], 'tpl' => 'partials/health'],
            default => [],
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function keysTab(): array {
        $keys = $this->getAllKeys();
        $filters = $this->keyFilters();

        if ($filters->error !== null) {
            Helpers::alert($filters->error, 'error');
        }

        $paginator = new Paginator($keys, [['pp', ...$filters->params()], ['p' => '']]);
        $rows = [];
        $now = time();

        foreach ($paginator->getPaginated() as $position => $key_name) {
            $rows[$position] = $this->keyRow($key_name, $this->all_keys[$key_name], $now);
        }

        return [
            'keys'        => $rows,
            'all_keys'    => count($this->all_keys),
            'paginator'   => $paginator->render(),
            'key_filters' => $filters->view(count($keys), ['type' => 'Kind'], null),
        ];
    }

    private function panels(): string {
        $info = $this->cacheInfo();
        $total_memory = $info['total'];
        $memory_used = $info['used'];
        $memory_usage = $total_memory > 0 ? round(($memory_used / $total_memory) * 100, 2) : 0;

        $panels = [
            [
                'title' => 'Realpath info',
                'data'  => [
                    'Total' => Format::bytes($total_memory, 1),
                    ['Used', Format::bytes($memory_used).' ('.$memory_usage.'%)', $memory_usage],
                ],
            ],
            [
                'title' => 'Keys',
                'data'  => [
                    'TTL'    => $info['ttl'],
                    'Cached' => Format::number(count($this->all_keys)),
                ],
            ],
        ];

        return Helpers::panels($panels);
    }

    private function keyFilters(): KeyFilters {
        return new KeyFilters(['type'], ['dir' => 'Directories', 'file' => 'Files']);
    }

    /**
     * Sorted matching paths, rows are built only for the shown page.
     *
     * @return array<int, string>
     */
    private function getAllKeys(): array {
        $paths = [];
        $filters = $this->keyFilters();
        $matcher = $filters->matcher();
        $with_filters = $filters->active();

        $this->template->addGlobal('search_value', $filters->values['s']);

        foreach ($this->all_keys as $key_name => $key_data) {
            $key_name = (string) $key_name;

            if (($matcher === null || $matcher($key_name)) && (!$with_filters || $filters->matches(['type' => $key_data['is_dir'] ? 'dir' : 'file']))) {
                $paths[] = $key_name;
            }
        }

        $now = time();
        $order = Helpers::sortOrder(function (string $column) use ($paths, $now): ?array {
            if (!in_array($column, ['title', 'realpath', 'is_dir', 'ttl'], true)) {
                return null;
            }

            $values = [];

            foreach ($paths as $path) {
                $values[] = $this->keyRow($path, $this->all_keys[$path], $now)['info'][$column];
            }

            return $values;
        });

        if ($order === null) {
            return $paths;
        }

        // In place, to save memory.
        foreach ($order as $position => $i) {
            $order[$position] = $paths[$i];
        }

        return $order;
    }

    /**
     * @param array<string, mixed> $key_data One entry of realpath_cache_get().
     *
     * @return array<string, mixed>
     */
    private function keyRow(string $key_name, array $key_data, int $now): array {
        return [
            'key'  => $key_name,
            'info' => [
                'title'    => $key_name,
                'realpath' => $key_data['realpath'],
                'is_dir'   => $key_data['is_dir'] ? 'true' : 'false',
                'ttl'      => $key_data['expires'] - $now,
            ],
        ];
    }
}
