<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Memcached;

use RobiNN\Pca\Dashboards\CounterRates;

trait MemcachedCommands {
    use CounterRates;

    /**
     * The counters of the Commands tab.
     *
     * @var array<int, string>
     */
    private const STAT_COUNTERS = [
        'cmd_get', 'cmd_set', 'cmd_touch', 'cmd_flush', 'cmd_meta', 'get_hits', 'get_misses', 'get_expired', 'get_flushed',
        'delete_hits', 'delete_misses', 'incr_hits', 'incr_misses', 'decr_hits', 'decr_misses', 'cas_hits', 'cas_misses',
        'cas_badval', 'touch_hits', 'touch_misses', 'store_too_large', 'store_no_memory',
    ];

    private const COMMAND_COUNTERS = [
        'get'   => 'cmd_get',
        'set'   => 'cmd_set',
        'touch' => 'cmd_touch',
        'flush' => 'cmd_flush',
    ];

    /**
     * @param array<string, mixed> $stats
     */
    private function commandRequests(array $stats, string $command): int {
        $counter = self::COMMAND_COUNTERS[$command] ?? null;

        if ($counter !== null) {
            return (int) ($stats[$counter] ?? 0);
        }

        $requests = (int) ($stats[$command.'_hits'] ?? 0) + (int) ($stats[$command.'_misses'] ?? 0);

        return $command === 'cas' ? $requests + (int) ($stats['cas_badval'] ?? 0) : $requests;
    }

    /**
     * The Commands tab: every counter with its rate, and the hit ratio of each command, like the Go memcached-manager.
     *
     * @param array<int|string, mixed>  $info
     * @param array<string, float>|null $rates Per second since the previous refresh, see ratesSince().
     *
     * @return array<string, mixed>
     */
    public function commandsData(array $info, ?array $rates): array {
        $top = $rates !== null && $rates !== [] ? max($rates) : 0.0;
        $counters = [];

        foreach (self::STAT_COUNTERS as $name) {
            if (!isset($info[$name])) {
                continue; // older versions do not have it
            }

            $rate = $rates[$name] ?? null;
            $counters[] = ['name' => $name, 'total' => (int) $info[$name], 'rate' => $rate, 'share' => $rate !== null && $top > 0 ? $rate / $top * 100 : 0];
        }

        $ratios = ['get' => null, 'delete' => null, 'others' => [], 'idle' => []];

        foreach (['get', 'delete', 'incr', 'decr', 'cas', 'touch'] as $command) {
            if (!isset($info[$command.'_hits'], $info[$command.'_misses'])) {
                continue;
            }

            $row = $this->hitRatio($command, (int) $info[$command.'_hits'], (int) $info[$command.'_misses'], $rates);

            if ($command === 'get' || $command === 'delete') {
                $ratios[$command] = $row;
            } elseif ($row['hits'] + $row['misses'] === 0) {
                $ratios['idle'][] = $command;
            } else {
                $ratios['others'][] = $row;
            }
        }

        return [
            'counters' => $counters,
            'zero'     => count(array_filter($counters, static fn (array $counter): bool => $counter['total'] === 0)),
            'ratios'   => $ratios,
        ];
    }

    /**
     * @param array<string, float>|null $rates
     *
     * @return array<string, mixed> recent: the hit ratio since the previous refresh, null before there is one
     */
    private function hitRatio(string $command, int $hits, int $misses, ?array $rates): array {
        $hit_rate = $rates[$command.'_hits'] ?? null;
        $miss_rate = $rates[$command.'_misses'] ?? null;
        $recent = $hit_rate !== null && $miss_rate !== null && $hit_rate + $miss_rate > 0 ? $hit_rate / ($hit_rate + $miss_rate) * 100 : null;

        return [
            'name'      => $command,
            'hits'      => $hits,
            'misses'    => $misses,
            'ratio'     => $hits + $misses > 0 ? $hits / ($hits + $misses) * 100 : null,
            'hit_rate'  => $hit_rate,
            'miss_rate' => $miss_rate,
            'recent'    => $recent,
        ];
    }
}
