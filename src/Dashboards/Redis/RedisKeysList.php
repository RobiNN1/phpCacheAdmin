<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use RobiNN\Pca\Config;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\KeyFilters;
use RobiNN\Pca\KeyNamespaces;

trait RedisKeysList {
    private ?string $filter_error = null;

    /**
     * With SCAN, the list stops at the scan size, so it can show only the first matches.
     */
    private bool $scan_partial = false;

    /**
     * Keys per namespace view request, it also stops after ~0.5 s.
     */
    private int $namespace_batch = 100_000;

    /**
     * KEYS of Dragonfly silently leaves out the rest (--keys_output_limit).
     */
    private int $dragonfly_keys_limit = 8192;

    /**
     * COUNT of one SCAN call, small enough to block the server only for a few milliseconds.
     */
    private int $scan_count = 5000;

    /**
     * The search and filters from the URL.
     */
    public function keyFilters(): KeyFilters {
        $types = ['string', 'hash', 'list', 'set', 'zset', 'stream', 'json', 'vectorset'];

        return new KeyFilters(['type', 'noexp', 'expin', ...($this->isCommandSupported('MEMORY') ? ['minsize', 'maxsize'] : [])], array_combine($types, $types));
    }

    /**
     * @param bool $all Ignore the scan limit (export and deleting the matching keys must not be truncated).
     *
     * @return array<int, string>
     *
     * @throws Exception
     */
    public function getAllKeys(bool $all = false): array {
        $filters = $this->keyFilters();
        $search = $filters->values['s'];
        $this->template->addGlobal('search_value', $search);

        $pattern = $this->searchGlob($filters);
        $matcher = $filters->values['match'] === 'regex' ? $filters->matcher() : null;
        $this->filter_error = $filters->error;
        $this->scan_partial = false;

        if (!$this->usesScan()) {
            return $this->filterKeys($this->redis->keys($pattern), $matcher, $filters);
        }

        $scansize = (int) (Config::get('redisoptions.scansize') ?? 1000);
        $limit = $all || !$this->isScanLimited() ? PHP_INT_MAX : $scansize;
        $count = max(1, min($scansize, $this->scan_count));

        if ($matcher === null && !$filters->active()) {
            $keys = $this->redis->scanKeys($pattern, $count, $limit);
            $this->scan_partial = count($keys) >= $limit;

            return $keys;
        }

        // The filters are applied to each batch, so the limit counts matching keys, not scanned ones.
        $keys = [];
        $scan_type = $this->scanType($filters->values['type']);
        // SCAN TYPE already filtered, a cluster ignores TYPE, so its keys are still checked.
        $type_only = $scan_type !== null && !$this->is_cluster && $filters->onlyType();

        foreach ($this->redis->scanBatches($pattern, $count, $scan_type) as $batch) {
            if ($type_only) {
                array_push($keys, ...($matcher !== null ? array_filter($batch, $matcher) : $batch));
            } else {
                array_push($keys, ...$this->filterKeys($batch, $matcher, $filters));
            }

            if (count($keys) >= $limit) {
                $this->scan_partial = true;

                return array_slice($keys, 0, $limit);
            }
        }

        return $keys;
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int, string>
     *
     * @throws Exception
     */
    private function filterKeys(array $keys, ?callable $matcher, KeyFilters $filters): array {
        if ($matcher !== null) {
            $keys = array_values(array_filter($keys, $matcher));
        }

        if ($keys === [] || !$filters->active()) {
            return $keys;
        }

        // Key info in chunks, so only the matching keys stay in memory.
        $matching = [];

        foreach (array_chunk($keys, 1000) as $chunk) {
            $meta = $this->redis->pipelineKeys($chunk);

            foreach ($chunk as $key) {
                if ($this->metaMatches($meta[$key] ?? null, $filters)) {
                    $matching[] = $key;
                }
            }
        }

        return $matching;
    }

    /**
     * @param array<string, mixed>|null $info One key of pipeline(), null or TTL -2 when the key was removed since it was listed.
     */
    private function metaMatches(?array $info, KeyFilters $filters): bool {
        if ($info === null || (int) $info['ttl'] === -2) {
            return false;
        }

        return !$filters->active() || $filters->matches([
                'ttl'  => (int) $info['ttl'],
                'type' => (string) $info['type'],
                'size' => (int) $info['size'],
            ]);
    }

    /**
     * A regex is matched in PHP, Redis patterns are globs.
     */
    private function searchGlob(KeyFilters $filters): string {
        $search = $filters->values['s'];

        return match ($filters->values['match']) {
            'prefix' => $search === '' ? '*' : $this->escapeGlob($search).'*',
            'regex' => '*',
            default => $this->searchPattern($search),
        };
    }

    /**
     * Keys inside the prefix that match the search, the other filters are left to namespaceSizes().
     *
     * @return array{cursor: string, scanned: int, keys: array<int, string>}
     *
     * @throws Exception
     */
    private function namespaceKeys(string $prefix, string $cursor): array {
        $filters = $this->keyFilters();
        $separator = (string) ($this->servers[$this->current_server]['separator'] ?? ':');
        $glob = $this->searchGlob($filters);
        $matchers = $filters->values['match'] === 'regex' ? [$filters->matcher()] : [];

        if ($prefix === '') {
            $pattern = $glob;
        } else {
            $pattern = KeyNamespaces::glob($prefix, $separator);

            if ($glob !== '*') {
                $matchers[] = static fn (string $key): bool => fnmatch($glob, $key);
            }
        }

        if (!$this->usesScan()) {
            $keys = $this->redis->keys($pattern);
            $next = '0';
        } else {
            $deadline = hrtime(true) + 500_000_000;
            $keys = [];
            $next = '0';

            foreach ($this->redis->scanBatches($pattern, min($this->scan_count, $this->namespace_batch), $this->scanType($filters->values['type']), $cursor) as $batch_cursor => $batch) {
                $next = $batch_cursor; // where the next request continues
                array_push($keys, ...$batch);

                if (count($keys) >= $this->namespace_batch || hrtime(true) >= $deadline) {
                    break;
                }
            }
        }

        $scanned = count($keys);

        foreach (array_filter($matchers) as $matcher) {
            $keys = array_values(array_filter($keys, $matcher));
        }

        return ['cursor' => $next, 'scanned' => $scanned, 'keys' => $keys];
    }

    /**
     * Sizes of the keys that pass the filters, without filters MEMORY USAGE is enough.
     *
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     *
     * @throws Exception
     */
    private function namespaceSizes(array $keys, KeyFilters $filters): array {
        $sizes = [];

        if ($keys === []) {
            return [];
        }

        if (!$filters->active() && $this->isCommandSupported('MEMORY')) {
            foreach (array_chunk($keys, 1000) as $chunk) {
                $sizes += $this->redis->memoryUsage($chunk);
            }

            return $sizes;
        }

        foreach ($this->pipeline($keys) as $key => $info) {
            if ($this->metaMatches($info, $filters)) {
                $sizes[$key] = (int) $info['size'];
            }
        }

        return $sizes;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function namespaceStep(string $prefix, string $cursor, int $keys_limit): array {
        $result = $this->namespaceKeys($prefix, $cursor);
        $separator = (string) ($this->servers[$this->current_server]['separator'] ?? ':');
        $sizes = $this->namespaceSizes($result['keys'], $this->keyFilters());

        return ['cursor' => $result['cursor'], 'scanned' => $result['scanned']] + KeyNamespaces::group($sizes, $prefix, $separator, $keys_limit);
    }

    /**
     * One request of deleting a namespace, with the search and filters of the view.
     *
     * @return array{cursor: string, deleted: int}
     *
     * @throws Exception
     */
    private function deleteNamespaceStep(string $namespace, string $cursor): array {
        $result = $this->namespaceKeys($namespace, $cursor);
        $filters = $this->keyFilters();
        $keys = $filters->active() ? array_map(strval(...), array_keys($this->namespaceSizes($result['keys'], $filters))) : $result['keys'];
        $deleted = 0;

        // Cluster keys can live in different slots.
        foreach (array_chunk($keys, $this->is_cluster ? 1 : 500) as $chunk) {
            $deleted += (int) $this->redis->del(...$chunk);
        }

        return ['cursor' => $result['cursor'], 'deleted' => $deleted];
    }

    /**
     * @throws Exception
     */
    private function usesScan(): bool {
        return $this->isScanLimited() || !$this->isCommandSupported('KEYS') || ($this->isDragonfly() && $this->redis->databaseSize() > $this->dragonfly_keys_limit);
    }

    /**
     * Only a part of the keys is listed, a smaller database is always read whole.
     *
     * @throws Exception
     */
    private function isScanLimited(): bool {
        $scan_threshold = Config::get('redisoptions.scanthreshold', 100_000);

        return Config::get('redisoptions.scansize') !== null || $this->redis->databaseSize() > $scan_threshold;
    }

    /**
     * The type for SCAN TYPE (Redis >= 6.0), the filter checks it again, a cluster ignores it.
     */
    private function scanType(string $type): ?string {
        if ($type === '') {
            return null;
        }

        try {
            $version = $this->fieldValues($this->redis->getInfo('server'), 'redis_version')[0] ?? '0';
        } catch (Exception) {
            return null;
        }

        if (version_compare($version, '6.0.0', '<')) {
            return null;
        }

        return $type === 'json' ? 'ReJSON-RL' : $type;
    }

    private function escapeGlob(string $value): string {
        return preg_replace('/([*?\[\]\\\\])/', '\\\\$1', $value);
    }

    /**
     * Delete every key that matches the search and filters.
     *
     * @throws Exception
     */
    private function deleteMatchingKeys(): string {
        if (!$this->keyFilters()->narrowed()) {
            return Helpers::alert('Set a search or a filter first, use "Delete all" to remove every key.', 'error');
        }

        $keys = $this->getAllKeys(true);

        if ($this->filter_error !== null) {
            return Helpers::alert($this->filter_error, 'error');
        }

        // One key per call, several keys of a cluster can live in different slots.
        foreach ($keys as $key) {
            $this->redis->del($key);
        }

        $count = count($keys);

        return Helpers::alert(sprintf('%s matching %s been deleted.', Format::number($count), $count === 1 ? 'key has' : 'keys have'), 'success');
    }

    private function searchPattern(string $search): string {
        $search = trim($search);

        if ($search === '') {
            return '*';
        }

        // A backslash that escapes nothing is a part of the name, e.g. App\Models\User.
        $search = strtr($search, ['\\\\' => '\\\\', '\\*' => '\\*', '\\?' => '\\?', '\\[' => '\\[', '\\]' => '\\]', '\\' => '\\\\']);

        return preg_match('/[*?\[\]]/', $search) === 1 ? $search : '*'.$search.'*';
    }

    public function isCommandSupported(string $command): bool {
        static $supported = [];

        // Managed services or an ACL often refuse these.
        $restricted = [
            'CLIENT'     => ['CLIENT', 'LIST'],
            'CONFIG'     => ['CONFIG', 'GET', 'slowlog-max-len'],
            'KEYS'       => ['KEYS', '*'],
            'LATENCY'    => ['LATENCY', 'LATEST'],
            'MEMORY'     => ['MEMORY', 'USAGE', 'pca'],
            'MONITOR'    => ['MONITOR'],
            'OBJECT'     => ['OBJECT', 'IDLETIME', 'pca'],
            'PSUBSCRIBE' => ['PSUBSCRIBE', 'pca'],
            'SLOWLOG'    => ['SLOWLOG', 'LEN'],
        ];

        if (isset($supported[$command])) {
            return $supported[$command];
        }

        try {
            $exists = $this->redis->commandExists(strtolower($command));
        } catch (Exception) {
            $exists = null;
        }

        $refused = null;

        if ($exists === null || ($exists && isset($restricted[$command]))) {
            $refused = $this->redis->isRefused($restricted[$command] ?? [$command]);
        }

        return $supported[$command] = $refused === null ? $exists === true : !$refused;
    }

    /**
     * phpredis has it since 6.3.
     */
    private function supportsHashFieldTtl(): bool {
        return is_callable([$this->redis, 'httl']) && $this->isCommandSupported('HTTL');
    }

    /**
     * @param array<int|string, mixed> $keys
     * @param bool                     $access Also read the LFU counter and the idle time, see pipelineKeys().
     *
     * @return array<int|string, mixed>
     *
     * @throws Exception
     */
    private function pipeline(array $keys, bool $access = false): array {
        $data = [];

        foreach (array_chunk(array_values($keys), 1000) as $chunk) {
            $data += $this->redis->pipelineKeys($chunk, $access);
        }

        return $data;
    }

    /**
     * A key can disappear between the listing and the pipeline call, so fall back to safe defaults.
     *
     * @param array<int|string, mixed> $pipeline
     *
     * @return array<string, string|int>
     */
    private function keyInfo(array $pipeline, string $key): array {
        $data = $pipeline[$key] ?? [];
        $ttl = $data['ttl'] ?? -1;

        return [
            'bytes_size' => ($data['size'] ?? 0) ?: null, // unknown without MEMORY USAGE
            'type'       => $data['type'] ?? 'unknown',
            'ttl'        => $ttl === -1 ? 'Doesn\'t expire' : $ttl,
        ];
    }

    /**
     * @param array<int|string, mixed> $keys_array
     *
     * @return array<int, array<string, string|int>>
     *
     * @throws Exception
     */
    public function keysTableView(array $keys_array): array {
        $pipeline = $this->pipeline($keys_array);
        $formatted_keys = [];

        foreach ($keys_array as $key) {
            $formatted_keys[] = [
                'key'   => $key,
                'items' => $pipeline[$key]['count'] ?? null,
                'info'  => ['link_title' => $key] + $this->keyInfo($pipeline, $key),
            ];
        }

        return Helpers::sortKeys($formatted_keys);
    }

    /**
     * @param array<int|string, mixed> $keys_array
     *
     * @return array<int|string, mixed>
     *
     * @throws Exception
     */
    public function keysTreeView(array $keys_array): array {
        $pipeline = $this->pipeline($keys_array);
        $separator = $this->servers[$this->current_server]['separator'] ?? ':';
        $this->template->addGlobal('separator', $separator);

        $keys = [];

        foreach ($keys_array as $key) {
            $keys[] = [
                'key'   => $key,
                'items' => $pipeline[$key]['count'] ?? null,
                'info'  => $this->keyInfo($pipeline, $key),
            ];
        }

        return Helpers::keysTree($keys, $separator);
    }
}
