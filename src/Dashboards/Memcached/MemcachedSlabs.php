<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Memcached;

trait MemcachedSlabs {
    /**
     * Item fields of the Items tab, summed in its total row.
     *
     * @var array<int, string>
     */
    private array $item_fields = [
        'number', 'number_hot', 'number_warm', 'number_cold', 'number_temp', 'hits_to_hot', 'hits_to_warm', 'hits_to_cold',
        'hits_to_temp', 'moves_to_cold', 'moves_to_warm', 'moves_within_lru', 'reclaimed', 'expired_unfetched', 'evicted',
        'evicted_unfetched', 'evicted_active', 'crawler_reclaimed', 'crawler_items_checked', 'direct_reclaims', 'tailrepairs',
        'lrutail_reflocked', 'outofmemory',
    ];

    /**
     * @return array<string, mixed>
     *
     * @throws MemcachedException
     */
    private function slabsTab(): array {
        $slabs = $this->memcached->getSlabsStats();

        if ($slabs['meta'] === []) {
            return ['tab_error' => 'The "stats slabs" command is not available on your server.'];
        }

        $classes = $this->slabClasses((array) $slabs['slabs'], $this->memcached->getItemsStats());
        $total = $this->columnTotals($classes, ['id', 'chunk_size', 'age']);

        return [
            'classes'  => $classes,
            'total'    => $total,
            'malloced' => (int) ($slabs['meta']['total_malloced'] ?? 0),
            'zero'     => $this->zeroColumns($total, ['evicted', 'evicted_unfetched', 'outofmemory']),
        ];
    }

    /**
     * "stats slabs" and "stats items" joined by slab class, ordered by the class id.
     *
     * @param array<int|string, mixed> $slabs
     * @param array<int|string, mixed> $items
     *
     * @return array<int, array<string, int>>
     */
    public function slabClasses(array $slabs, array $items): array {
        $classes = [];

        foreach (array_unique([...array_keys($slabs), ...array_keys($items)]) as $id) {
            $slab = (array) ($slabs[$id] ?? []);
            $item = (array) ($items[$id] ?? []);
            $class = [
                'id'                => (int) $id,
                'chunk_size'        => (int) ($slab['chunk_size'] ?? 0),
                'pages'             => (int) ($slab['total_pages'] ?? 0),
                'used_chunks'       => (int) ($slab['used_chunks'] ?? 0),
                'total_chunks'      => (int) ($slab['total_chunks'] ?? 0),
                'items'             => (int) ($item['number'] ?? 0),
                'hot'               => (int) ($item['number_hot'] ?? 0),
                'warm'              => (int) ($item['number_warm'] ?? 0),
                'cold'              => (int) ($item['number_cold'] ?? 0),
                'age'               => (int) ($item['age'] ?? 0),
                // Older versions report it per slab, newer per item class.
                'requested'         => (int) ($item['mem_requested'] ?? $slab['mem_requested'] ?? 0),
                'evicted'           => (int) ($item['evicted'] ?? 0),
                'evicted_unfetched' => (int) ($item['evicted_unfetched'] ?? 0),
                'outofmemory'       => (int) ($item['outofmemory'] ?? 0),
            ];

            // The used chunks beyond what their items asked for, free chunks are still available.
            $class['wasted'] = max(0, $class['used_chunks'] * $class['chunk_size'] - $class['requested']);
            $classes[] = $class;
        }

        usort($classes, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $classes;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws MemcachedException
     */
    private function itemsTab(): array {
        $classes = [];

        foreach ($this->memcached->getItemsStats() as $id => $item) {
            $class = ['id' => (int) $id, 'age_hot' => (int) ($item['age_hot'] ?? 0), 'age_warm' => (int) ($item['age_warm'] ?? 0), 'age' => (int) ($item['age'] ?? 0)];

            foreach ($this->item_fields as $field) {
                $class[$field] = (int) ($item[$field] ?? 0);
            }

            $classes[] = $class;
        }

        if ($classes === [] && (int) ($this->memcached->getServerStats()['curr_items'] ?? 1) > 0) {
            return ['tab_error' => 'The "stats items" command is not available on your server.'];
        }

        usort($classes, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $total = $this->columnTotals($classes, ['id', 'age_hot', 'age_warm', 'age']);

        return [
            'classes' => $classes,
            'total'   => $total,
            // The LRU counts and hits share one column each, only the other counters are hidden.
            'zero'    => $this->zeroColumns($total, array_filter($this->item_fields, static fn (string $field): bool => !str_starts_with($field, 'number') && !str_starts_with($field, 'hits_to_'))),
        ];
    }

    /**
     * @param array<int, array<string, int>> $rows
     * @param array<int, string>             $skip Columns that do not add up, e.g. a size or an age.
     *
     * @return array<string, int>
     */
    private function columnTotals(array $rows, array $skip): array {
        $total = [];

        foreach ($rows as $row) {
            foreach (array_diff_key($row, array_flip($skip)) as $column => $value) {
                $total[$column] = ($total[$column] ?? 0) + $value;
            }
        }

        return $total;
    }

    /**
     * The columns that are 0 in every row, hidden unless asked for.
     *
     * @param array<string, int> $total
     * @param array<int, string> $columns
     *
     * @return array<string, bool>
     */
    private function zeroColumns(array $total, array $columns): array {
        $zero = [];

        foreach ($columns as $column) {
            if (($total[$column] ?? 0) === 0) {
                $zero[$column] = true;
            }
        }

        return $zero;
    }
}
