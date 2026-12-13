<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use RobiNN\Pca\Dashboards\CounterRates;
use RobiNN\Pca\Helpers;

/**
 * Calls per command and the keyspace hit ratio, with rates since the previous refresh, like the Memcached Commands tab.
 */
trait RedisCommands {
    use CounterRates;

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function commandsTab(): array {
        $info = $this->redis->getInfo(null, ['keyspace_hits', 'keyspace_misses', 'total_commands_processed', 'total_error_replies']);
        $stats = (array) ($info['stats'] ?? []);
        $commandstats = $this->redis->parseSectionData('commandstats');
        $errorstats = $this->redis->parseSectionData('errorstats');

        $counts = [];

        foreach (['keyspace_hits', 'keyspace_misses', 'total_commands_processed', 'total_error_replies'] as $name) {
            if (is_numeric($stats[$name] ?? null)) {
                $counts[$name] = (int) $stats[$name];
            }
        }

        foreach ($commandstats as $field => $command) {
            $counts[$field] = (int) ($command['calls'] ?? 0);
        }

        // A cluster lists the uptime of every node, the youngest one restarted last.
        $uptime = $info['server']['uptime_in_seconds'] ?? 0;
        $uptime = is_array($uptime) ? (int) min($uptime) : (int) $uptime;

        $server = Helpers::getServerTitle($this->servers[$this->current_server] ?? []);
        $rates = $this->sessionRates('redis_commands_'.md5($server), $counts, $uptime);

        return $this->commandsData($stats, $commandstats, $errorstats, $rates) + ['refresh' => 5];
    }

    /**
     * @param array<string, mixed>                $stats        INFO stats
     * @param array<string, array<string, mixed>> $commandstats INFO commandstats, "cmdstat_get" => [calls, usec, ...]
     * @param array<string, array<string, mixed>> $errorstats   INFO errorstats, "errorstat_ERR" => [count]
     * @param array<string, float>|null           $rates        Per second since the previous refresh, null on the first one.
     *
     * @return array<string, mixed>
     */
    public function commandsData(array $stats, array $commandstats, array $errorstats, ?array $rates): array {
        $commands = [];

        foreach ($commandstats as $field => $command) {
            $calls = (int) ($command['calls'] ?? 0);
            $commands[] = [
                'name'     => str_replace('|', ' ', substr($field, strlen('cmdstat_'))),
                'calls'    => $calls,
                'rate'     => $rates[$field] ?? null,
                'average'  => $calls > 0 ? (float) ($command['usec'] ?? 0) / $calls : 0.0,
                'rejected' => (int) ($command['rejected_calls'] ?? 0),
                'failed'   => (int) ($command['failed_calls'] ?? 0),
            ];
        }

        // The busiest since the previous refresh first, then the most called.
        usort($commands, static fn (array $a, array $b): int => [$b['rate'] ?? 0, $b['calls']] <=> [$a['rate'] ?? 0, $a['calls']]);

        $top = max([0.0, ...array_map(static fn (array $command): float => (float) ($command['rate'] ?? 0), $commands)]);

        foreach ($commands as &$command) {
            $command['share'] = $top > 0 ? (float) ($command['rate'] ?? 0) / $top * 100 : 0;
        }

        unset($command);

        $errors = [];

        foreach ($errorstats as $field => $error) {
            $errors[substr($field, strlen('errorstat_'))] = (int) ($error['count'] ?? 0);
        }

        arsort($errors);

        $hits = (int) ($stats['keyspace_hits'] ?? 0);
        $misses = (int) ($stats['keyspace_misses'] ?? 0);
        $hit_rate = $rates['keyspace_hits'] ?? null;
        $miss_rate = $rates['keyspace_misses'] ?? null;

        return [
            'commands'  => $commands,
            'idle'      => $rates === null ? 0 : count(array_filter($commands, static fn (array $command): bool => $command['rate'] === 0.0)),
            'keyspace'  => [
                'hits'      => $hits,
                'misses'    => $misses,
                'ratio'     => $hits + $misses > 0 ? $hits / ($hits + $misses) * 100 : null,
                'hit_rate'  => $hit_rate,
                'miss_rate' => $miss_rate,
                'recent'    => $hit_rate !== null && $miss_rate !== null && $hit_rate + $miss_rate > 0 ? $hit_rate / ($hit_rate + $miss_rate) * 100 : null,
            ],
            'processed' => ['total' => (int) ($stats['total_commands_processed'] ?? 0), 'rate' => $rates['total_commands_processed'] ?? null],
            'errors'    => ['total' => (int) ($stats['total_error_replies'] ?? array_sum($errors)), 'rate' => $rates['total_error_replies'] ?? null, 'types' => $errors],
            'columns'   => [
                'rejected' => array_sum(array_column($commands, 'rejected')) > 0,
                'failed'   => array_sum(array_column($commands, 'failed')) > 0,
            ],
        ];
    }
}
