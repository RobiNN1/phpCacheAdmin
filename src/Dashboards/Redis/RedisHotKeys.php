<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use RobiNN\Pca\Format;
use RobiNN\Pca\Http;

/**
 * The most used keys of a SCAN sample, like `redis-cli --hotkeys`, and the same per key pattern.
 *
 * Redis keeps one of two numbers per key, depending on the maxmemory-policy: an access counter under LFU (OBJECT FREQ)
 * and the time since the last access otherwise (OBJECT IDLETIME). The tab ranks by whichever the server has.
 */
trait RedisHotKeys {
    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function hotkeysTab(): array {
        if (!$this->isCommandSupported('OBJECT')) {
            return ['tab_error' => 'The OBJECT command is not available on your server, so it cannot tell how the keys are used.'];
        }

        try {
            $policy = $this->fieldValues($this->redis->getInfo('memory'), 'maxmemory_policy')[0] ?? '';
            $version = $this->fieldValues($this->redis->getInfo('server'), 'redis_version')[0] ?? '';
        } catch (Exception) {
            $policy = '';
            $version = '';
        }

        $lfu = str_contains($policy, 'lfu');
        $data = $this->sampleForm() + ['policy' => $policy, 'lfu' => $lfu, 'hot' => null];

        if (Http::get('hot') === null) {
            return $data;
        }

        $separator = (string) ($this->servers[$this->current_server]['separator'] ?? ':');
        $metric = $lfu ? 'freq' : 'idle';
        $patterns = [];
        $top = [];
        $tracked = 0;
        $sum = 0;
        $this->resetTopThresholds();

        $scan = $this->scanSample($data['pattern'], $data['sample_size'], true, function (string $key, array $info) use ($separator, $metric, $lfu, &$patterns, &$top, &$tracked, &$sum): void {
            $value = $info[$metric] ?? null;

            if (!is_int($value)) {
                return;
            }

            $tracked++;
            $sum += $value;
            $size = (int) ($info['size'] ?? 0);
            $pattern = $this->keyPattern($key, $separator);
            $pattern = isset($patterns[$pattern]) || count($patterns) < $this->max_patterns ? $pattern : $this->other_patterns;

            $group = $patterns[$pattern] ?? ['count' => 0, 'sum' => 0, 'best' => $value, 'memory' => 0];
            $group['count']++;
            $group['sum'] += $value;
            // The highest counter, or the shortest idle time, is the hottest key of the pattern.
            $group['best'] = $lfu ? max($group['best'], $value) : min($group['best'], $value);
            $group['memory'] += $size;
            $patterns[$pattern] = $group;

            // collectTop() keeps the highest values, so the idle time ranks by its negative.
            $this->collectTop($top, [
                'key'     => $key,
                'pattern' => $pattern,
                'type'    => (string) ($info['type'] ?? 'unknown'),
                'size'    => $size,
                'ttl'     => (int) ($info['ttl'] ?? -1),
                'value'   => $value,
                'rank'    => $lfu ? $value : -$value,
            ], 'rank');
        });

        if ($scan['scanned'] === 0) {
            return $data + ['tab_message' => 'No keys matched the pattern.'];
        }

        if ($tracked === 0) {
            return $data + ['tab_message' => 'The server reports neither OBJECT FREQ nor OBJECT IDLETIME for these keys.'];
        }

        $data['hot'] = [
            'metric'        => $metric,
            'top'           => $this->topRows($top, 'rank', $this->top_items),
            'patterns'      => $this->hotPatternRows($patterns, $lfu, $sum, $tracked),
            'pattern_count' => count($patterns),
            'tiles'         => $this->hotTiles($scan, $data['total_keys'], $policy, $lfu, $sum, $tracked, $version),
            // The counters start with traffic after the switch to LFU, and an unused key's counter decays to 0.
            'notice'        => $lfu && $sum === 0 ? 'Every access counter is 0. Redis counts the accesses only from the switch to an LFU policy on, and the counter of a key that is not used decays over time (lfu-decay-time), so the ranking fills in with traffic.' : null,
        ];

        return $data;
    }

    /**
     * LFU: patterns by their share of all the access counters. Idle time: the patterns used most recently on average.
     *
     * @param array<string, array<string, int>> $patterns
     *
     * @return array<int, array<string, mixed>>
     */
    private function hotPatternRows(array $patterns, bool $lfu, int $sum, int $tracked): array {
        $rows = [];

        foreach ($patterns as $name => $group) {
            $rows[] = [
                'name'    => $name,
                'count'   => $group['count'],
                'average' => round($group['sum'] / $group['count'], 1),
                'best'    => $group['best'],
                'memory'  => $group['memory'],
                'sum'     => $group['sum'],
                'percent' => $lfu ? $this->percent($group['sum'], $sum) : $this->percent($group['count'], $tracked),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $lfu ? $b['sum'] <=> $a['sum'] : $a['average'] <=> $b['average']);

        return array_slice($rows, 0, $this->top_items);
    }

    /**
     * @param array{scanned: int, complete: bool} $scan
     *
     * @return array<int, array<string, string>>
     */
    private function hotTiles(array $scan, int $total_keys, string $policy, bool $lfu, int $sum, int $tracked, string $version): array {
        // Without CLIENT NO-TOUCH the dashboard's own reads make keys look used.
        $touches = $version !== '' && version_compare($version, '7.2.0', '<');

        return [
            [
                'label' => 'Keys scanned',
                'value' => Format::number($scan['scanned']),
                'note'  => ($scan['complete'] ? 'every matching key, ' : '').Format::number($this->percent($scan['scanned'], $total_keys), 2).'% of '.Format::number($total_keys).' keys in the database',
            ],
            [
                'label' => 'Eviction policy',
                'value' => $policy !== '' ? $policy : 'unknown',
                'note'  => $lfu ? 'ranked by the LFU access counter (OBJECT FREQ)' : 'ranked by the idle time (OBJECT IDLETIME), an LFU policy would count the accesses',
            ],
            [
                'label' => $lfu ? 'Average counter' : 'Average idle time',
                'value' => $lfu ? Format::number($sum / $tracked, 1) : Format::seconds((int) round($sum / $tracked)),
                'note'  => 'over '.Format::number($tracked).' keys'.($touches ? ', Redis < 7.2 counts browsing them in this dashboard as use' : ''),
            ],
        ];
    }
}
