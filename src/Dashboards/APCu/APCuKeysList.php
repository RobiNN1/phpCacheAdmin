<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\APCu;

use APCUIterator;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\KeyFilters;
use RobiNN\Pca\KeyNamespaces;

trait APCuKeysList {
    private ?string $filter_error = null;

    /**
     * The search and filters from the URL.
     */
    public function keyFilters(): KeyFilters {
        return new KeyFilters(['nf', 'noexp', 'expin', 'idle', 'minsize', 'maxsize']);
    }

    /**
     * @return array<int, array<string, string|int>>
     */
    public function getAllKeys(): array {
        $filters = $this->keyFilters();
        $this->template->addGlobal('search_value', $filters->values['s']);

        // APCUIterator matches the keys itself.
        $entries = $this->entries($filters->pattern());
        $this->filter_error = $filters->error;

        if (!$filters->active()) {
            return is_array($entries) ? $entries : iterator_to_array($entries, false);
        }

        $now = time();
        $keys = [];

        foreach ($entries as $item) {
            if ($this->entryMatches($item, $filters, $now)) {
                $keys[] = $item;
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function entryMatches(array $item, KeyFilters $filters, int $now): bool {
        $ttl = (int) ($item['ttl'] ?? 0);
        $left = (int) max(0, (int) ($item['creation_time'] ?? 0) + $ttl - $now);

        return $filters->matches([
            'ttl'  => $ttl === 0 ? -1 : $left,
            'size' => (int) ($item['mem_size'] ?? 0),
            'read' => (int) ($item['num_hits'] ?? 0) > 0,
            'idle' => $now - (int) ($item['access_time'] ?? $now),
        ]);
    }

    /**
     * Entry field and APC_ITER_* flag of a sortable column.
     *
     * @return array{0: string, 1: int}|null
     */
    private function sortField(string $column): ?array {
        return match ($column) {
            'bytes_size' => ['mem_size', APC_ITER_MEM_SIZE],
            'number_hits' => ['num_hits', APC_ITER_NUM_HITS],
            'timediff_last_used' => ['access_time', APC_ITER_ATIME],
            'time_created' => ['creation_time', APC_ITER_CTIME],
            'ttl' => ['ttl', APC_ITER_TTL],
            default => null,
        };
    }

    /**
     * Matching key names with the values of the sorted column, full entries are read only for the shown page.
     *
     * @return array{names: array<int, string>, values: array<int, int>}
     */
    private function keyNames(string $sort_column): array {
        $filters = $this->keyFilters();
        $this->template->addGlobal('search_value', $filters->values['s']);

        $pattern = $filters->pattern();
        $this->filter_error = $filters->error;
        $sort = $this->sortField($sort_column);
        $with_filters = $filters->active();
        $fields = $with_filters ? $this->entryFields() : APC_ITER_KEY | ($sort[1] ?? 0);
        $now = time();
        $names = [];
        $values = [];

        foreach (new APCUIterator($pattern, $fields, 1000, APC_LIST_ACTIVE) as $item) {
            if ($with_filters && !$this->entryMatches($item, $filters, $now)) {
                continue;
            }

            $names[] = (string) $item['key'];

            if ($sort !== null) {
                $values[] = (int) ($item[$sort[0]] ?? 0);
            }
        }

        return ['names' => $names, 'values' => $values];
    }

    /**
     * Full entries of the given keys, in the same order.
     *
     * @param array<int, string> $names
     *
     * @return array<int, array<string, mixed>>
     */
    private function entriesOf(array $names): array {
        if ($names === []) {
            return [];
        }

        $entries = [];

        // An array matches exact keys, not regexes.
        foreach (new APCUIterator(array_values($names), $this->entryFields(), 1000, APC_LIST_ACTIVE) as $item) {
            $entries[(string) $item['key']] = $item;
        }

        $ordered = [];

        foreach ($names as $name) {
            if (isset($entries[$name])) {
                $ordered[] = $entries[$name];
            }
        }

        return $ordered;
    }

    /**
     * Key => size of the matching keys inside the prefix.
     *
     * @return iterable<int|string, int>
     */
    private function namespaceKeys(string $prefix): iterable {
        $start = $prefix === '' ? '' : $prefix.$this->separator();
        $filters = $this->keyFilters();
        $matcher = $filters->matcher();
        $this->filter_error = $filters->error;

        if (!$filters->active()) {
            if ($this->remote === null) {
                $pattern = $start === '' ? null : '/^'.preg_quote($start, '/').'/';

                foreach (new APCUIterator($pattern, APC_ITER_KEY | APC_ITER_MEM_SIZE, 1000, APC_LIST_ACTIVE) as $item) {
                    if ($matcher === null || $matcher((string) $item['key'])) {
                        yield $item['key'] => (int) $item['mem_size'];
                    }
                }

                return;
            }

            /** @var array<int|string, int>|null $sizes */
            $sizes = $this->remote->fetched('apcu')['key_sizes'] ?? null;

            // Already matched by pca-remote.php.
            if (is_array($sizes)) {
                yield from $matcher === null ? $sizes : array_filter($sizes, static fn (int|string $key): bool => $matcher((string) $key), ARRAY_FILTER_USE_KEY);

                return;
            }
        }

        $now = time();
        $with_filters = $filters->active();

        foreach ($this->entries($filters->pattern()) as $item) {
            $key = (string) $item['key'];

            if (($start === '' || str_starts_with($key, $start)) && (!$with_filters || $this->entryMatches($item, $filters, $now))) {
                yield $key => (int) ($item['mem_size'] ?? 0);
            }
        }
    }

    /**
     * An older pca-remote.php ignores these and sends the full entries.
     *
     * @return array<string, string>
     */
    private function namespaceRemoteParams(string $prefix): array {
        if ($this->keyFilters()->active()) {
            return [];
        }

        return ['fields' => 'sizes'] + ($prefix === '' ? [] : ['prefix' => $prefix.$this->separator()]);
    }

    /**
     * One request reads the whole level.
     *
     * @return array<string, mixed>
     */
    public function namespaceStep(string $prefix, int $keys_limit): array {
        $scanned = 0;
        $sizes = (function () use ($prefix, &$scanned): iterable {
            foreach ($this->namespaceKeys($prefix) as $key => $size) {
                $scanned++;

                yield $key => $size;
            }
        })();

        $group = KeyNamespaces::group($sizes, $prefix, $this->separator(), $keys_limit);

        return ['cursor' => '0', 'scanned' => $scanned] + $group;
    }

    /**
     * Deletes the keys of a namespace, with the search and filters of the view.
     *
     * @return array{cursor: string, deleted: int}
     */
    private function deleteNamespaceStep(string $namespace): array {
        $deleted = 0;

        // Collected first, deleting while iterating could skip keys.
        foreach (array_keys(iterator_to_array($this->namespaceKeys($namespace))) as $key) {
            $deleted += apcu_delete((string) $key) ? 1 : 0;
        }

        return ['cursor' => '0', 'deleted' => $deleted];
    }

    /**
     * Delete every key that matches the search and filters.
     */
    private function deleteMatchingKeys(): string {
        if (!$this->keyFilters()->narrowed()) {
            return Helpers::alert('Set a search or a filter first, use "Delete all" to remove every key.', 'error');
        }

        $keys = $this->getAllKeys();

        if ($this->filter_error !== null) {
            return Helpers::alert($this->filter_error, 'error');
        }

        $deleted = 0;

        foreach ($keys as $item) {
            $deleted += apcu_delete((string) $item['key']) ? 1 : 0;
        }

        return Helpers::alert(sprintf('%s matching %s been deleted.', Format::number($deleted), $deleted === 1 ? 'key has' : 'keys have'), 'success');
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, string|int>
     */
    private function keyInfo(array $item): array {
        $ttl = $item['ttl'] ?? 0;

        return [
            'bytes_size'         => $item['mem_size'] ?? 0,
            'number_hits'        => $item['num_hits'] ?? 0,
            'timediff_last_used' => $item['access_time'] ?? 0,
            'time_created'       => $item['creation_time'] ?? 0,
            'ttl'                => $ttl === 0 ? 'Doesn\'t expire' : (($item['creation_time'] ?? 0) + $ttl - time()),
        ];
    }

    /**
     * @param array<int|string, mixed> $keys
     *
     * @return array<int, array<string, string|int>>
     */
    public function keysTableView(array $keys): array {
        $formatted_keys = [];

        foreach ($keys as $key_data) {
            $formatted_keys[] = [
                'key'  => $key_data['key'],
                'info' => ['link_title' => $key_data['key']] + $this->keyInfo($key_data),
            ];
        }

        return Helpers::sortKeys($formatted_keys);
    }

    /**
     * @param array<int|string, mixed> $keys
     *
     * @return array<int|string, mixed>
     */
    public function keysTreeView(array $keys): array {
        $separator = $this->separator();
        $this->template->addGlobal('separator', $separator);

        $tree_keys = [];

        foreach ($keys as $key_data) {
            $tree_keys[] = [
                'key'  => $key_data['key'],
                'info' => $this->keyInfo($key_data),
            ];
        }

        return Helpers::keysTree($tree_keys, $separator);
    }
}
