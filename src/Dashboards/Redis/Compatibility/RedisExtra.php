<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis\Compatibility;

use Exception;

trait RedisExtra {
    /**
     * @var array<int|string, mixed>|null
     */
    private ?array $info_cache = null;

    /**
     * @var array<int, array<string, int|string>>|null
     */
    private ?array $modules_cache = null;

    /**
     * SHA of get_key_info.lua, loaded once per connection.
     */
    private ?string $key_info_sha = null;

    /**
     * @param array<int, string> $command
     */
    public function isRefused(array $command): ?bool {
        if ($this->commandError(['MULTI']) !== null) {
            return null;
        }

        $error = $this->commandError($command);
        $this->commandError(['DISCARD']);

        // Some proxies refuse in a transaction commands that they otherwise allow, these can really be run.
        $harmless = in_array($command[0], ['CLIENT', 'CONFIG', 'LATENCY', 'MEMORY', 'OBJECT', 'SLOWLOG'], true);

        if ($error !== null && $harmless && !str_starts_with($error, 'NOPERM')) {
            $error = $this->commandError($command);
        }

        return $error !== null && preg_match('/^NOPERM|unknown (sub)?command|not available'.($harmless ? '|not (allowed|support)|unsupported command' : '').'/i', $error) === 1;
    }

    /**
     * Null when COMMAND INFO is refused or always empty, as in some managed services.
     */
    protected function commandFound(mixed $info): ?bool {
        return is_array($info) && $info !== [] ? is_array(reset($info)) : null;
    }

    /**
     * Sizes from pipelineKeys(), a removed key comes back with TTL -2.
     *
     * @param array<int|string, mixed> $info
     *
     * @return array<int|string, int>
     */
    protected function existingSizes(array $info): array {
        $sizes = [];

        foreach ($info as $key => $data) {
            if (is_array($data) && (int) $data['ttl'] !== -2) {
                $sizes[$key] = (int) $data['size'];
            }
        }

        return $sizes;
    }

    /**
     * Load get_key_info.lua once, $load returns its SHA.
     *
     * @param callable(string): mixed $load
     */
    protected function keyInfoSha(callable $load): ?string {
        if ($this->key_info_sha !== null) {
            return $this->key_info_sha;
        }

        static $script = null;
        $script ??= (string) file_get_contents(__DIR__.'/lua/get_key_info.lua');

        if ($script === '') {
            return null;
        }

        $sha = $load($script);

        return $this->key_info_sha = is_string($sha) && $sha !== '' ? $sha : null;
    }

    /**
     * The script and its arguments for listRemoveIndex().
     *
     * @return array{0: string, 1: array<int, string>}
     */
    protected function listRemoveScript(int $index, string $sha1): array {
        static $script = null;
        $script ??= (string) file_get_contents(__DIR__.'/lua/list_remove_index.lua');

        // Only has to differ from the items.
        return [$script, [(string) $index, $sha1, uniqid("\0pca-removed:", true)]];
    }

    /**
     * Key => payload, a removed key has no reply.
     *
     * @param array<int, string> $keys
     *
     * @return array<int|string, string>
     */
    protected function dumpResults(array $keys, mixed $replies): array {
        $dumps = [];

        foreach (array_values($keys) as $i => $key) {
            if (is_array($replies) && is_string($replies[$i] ?? null)) {
                $dumps[$key] = $replies[$i];
            }
        }

        return $dumps;
    }

    protected function memoryUsageScript(): string {
        static $script = null;

        return $script ??= (string) file_get_contents(__DIR__.'/lua/memory_usage.lua');
    }

    /**
     * Key => bytes from memory_usage.lua, without the removed keys.
     *
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     */
    protected function usageResults(array $keys, mixed $sizes): array {
        if (!is_array($sizes) || count($sizes) !== count($keys)) {
            return [];
        }

        $sizes = array_values($sizes);
        $usage = [];

        // A loop, not array_filter(), this runs for every key.
        foreach (array_values($keys) as $i => $key) {
            if (($sizes[$i] ?? -1) >= 0) {
                $usage[$key] = $sizes[$i];
            }
        }

        return $usage;
    }

    /**
     * A cluster cursor is "master index:cursor", '0' is the start and the end.
     *
     * @return array{0: int, 1: string}
     */
    protected function splitClusterCursor(string $cursor): array {
        if (!str_contains($cursor, ':')) {
            return [0, '0'];
        }

        [$index, $node_cursor] = explode(':', $cursor, 2);

        return [max(0, (int) $index), $node_cursor];
    }

    /**
     */
    protected function clusterCursor(int $index, string $node_cursor, int $nodes): string {
        if ($node_cursor !== '0' && $node_cursor !== '') {
            return $index.':'.$node_cursor;
        }

        return $index + 1 < $nodes ? ($index + 1).':0' : '0';
    }

    /**
     * The access fields that get_key_info.lua appends in "access" mode, -1 when the policy does not track them.
     *
     * @param array<int, mixed> $result
     *
     * @return array{freq: int|null, idle: int|null}
     */
    protected function keyAccessInfo(array $result): array {
        $freq = $result[4] ?? -1;
        $idle = $result[5] ?? -1;

        return [
            'freq' => is_numeric($freq) && (int) $freq >= 0 ? (int) $freq : null,
            'idle' => is_numeric($idle) && (int) $idle >= 0 ? (int) $idle : null,
        ];
    }

    /**
     * HEXPIRE and HPERSIST reply with one value per field; anything above zero means it was applied.
     */
    protected function hashFieldExpireApplied(mixed $reply): bool {
        return is_array($reply) && is_numeric($reply[0] ?? null) && (int) $reply[0] > 0;
    }

    /**
     * HTTL replies with one value per field, -1 when the field never expires and -2 when it is gone.
     *
     * @param array<int, string> $fields
     *
     * @return array<string, int>
     */
    protected function parseHashFieldTtl(mixed $reply, array $fields): array {
        if (!is_array($reply)) {
            return [];
        }

        $ttls = [];

        foreach (array_values($fields) as $index => $field) {
            $ttl = $reply[$index] ?? null;

            if (is_numeric($ttl) && (int) $ttl > 0) {
                $ttls[$field] = (int) $ttl;
            }
        }

        return $ttls;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parseClientList(string $raw, ?string $self_id = null, ?string $node = null): array {
        $clients = [];

        foreach (preg_split('/\r?\n/', trim($raw)) as $line) {
            $client = [];

            foreach (explode(' ', trim($line)) as $pair) {
                if (!str_contains($pair, '=')) {
                    continue;
                }

                [$field, $value] = explode('=', $pair, 2);
                $client[$field] = $value;
            }

            if (($client['id'] ?? '') === '') {
                continue;
            }

            $client['self'] = $self_id !== null && $client['id'] === $self_id;

            if ($node !== null) {
                $client['node'] = $node;
            }

            $clients[] = $client;
        }

        return $clients;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parseLatencyLatest(mixed $reply, ?string $node = null): array {
        if (!is_array($reply)) {
            return [];
        }

        $events = [];

        foreach ($reply as $event) {
            if (!is_array($event)) {
                continue;
            }

            if (count($event) < 4) {
                continue;
            }

            if ((string) $event[0] === '') {
                continue;
            }

            $events[] = [
                'event' => (string) $event[0],
                'time'  => (int) $event[1],
                'last'  => (int) $event[2],
                'max'   => (int) $event[3],
                'node'  => $node ?? '',
            ];
        }

        return $events;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function parseLatencyHistory(mixed $reply, ?string $node = null): array {
        if (!is_array($reply)) {
            return [];
        }

        $samples = [];

        foreach ($reply as $sample) {
            if (!is_array($sample)) {
                continue;
            }

            if (count($sample) < 2) {
                continue;
            }

            $samples[] = ['time' => (int) $sample[0], 'ms' => (int) $sample[1], 'node' => $node ?? ''];
        }

        return $samples;
    }

    /**
     * Parse the raw INFO output into sections, one 'INFO all' is faster than every section separately.
     *
     * @return array<string, array<string, string>>
     */
    public function parseInfoOutput(string $raw): array {
        $info = [];
        $section = 'server'; // INFO always starts with a section header, just in case

        foreach (preg_split('/\r?\n/', $raw) as $line) {
            if ($line === '') {
                continue;
            }

            if ($line[0] === '#') {
                $section = strtolower(trim(substr($line, 1)));
                continue;
            }

            $pos = strpos($line, ':');

            if ($pos !== false) {
                $info[$section][substr($line, 0, $pos)] = substr($line, $pos + 1);
            }
        }

        return $info;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function parseSectionData(string $section): array {
        /** @var array<string, string|array<int, string>> $info */
        $info = $this->getInfo($section);

        return array_map(static function (array|string $value): array {
            // Cluster mode
            if (is_array($value)) {
                $aggregated = [];
                foreach ($value as $node_string) {
                    parse_str(str_replace(',', '&', (string) $node_string), $parsed);
                    foreach ($parsed as $k => $v) {
                        $aggregated[$k] = ($aggregated[$k] ?? 0) + (is_numeric($v) ? $v : 0);
                    }
                }

                return $aggregated;
            }

            parse_str(str_replace(',', '&', $value), $parsed);

            return $parsed;
        }, $info);
    }

    /**
     * @return array<int, array<string, int|string>>
     *
     * @throws Exception
     */
    public function getModules(): array {
        if ($this->modules_cache !== null) {
            return $this->modules_cache;
        }

        try {
            $list = $this->moduleList(); // require Redis >= 4.0
        } catch (Exception) {
            return $this->modules_cache = [];
        }

        if (!is_array($list) || $list === []) {
            return $this->modules_cache = [];
        }

        $modules = [];

        foreach ($list as $module) {
            $modules[] = [
                $module[0] => $module[1], // name
                $module[2] => $module[3], // version
            ];
        }

        return $this->modules_cache = $modules;
    }

    /**
     * @throws Exception
     */
    protected function moduleList(): mixed {
        return $this->rawCommand('MODULE', 'LIST');
    }

    /**
     * @throws Exception
     */
    public function checkModule(string $module): bool {
        return in_array($module, array_column($this->getModules(), 'name'), true);
    }

    /**
     * Parse a PUBSUB NUMSUB reply (flat or associative) into channel => subscribers pairs.
     *
     * @param array<int|string, mixed> $reply
     *
     * @return array<string, int>
     */
    public function parseNumSubReply(array $reply): array {
        $channels = [];

        if (array_is_list($reply)) {
            $count = count($reply);

            for ($i = 0; $i + 1 < $count; $i += 2) {
                $channels[(string) $reply[$i]] = (int) $reply[$i + 1];
            }
        } else {
            foreach ($reply as $channel => $subscribers) {
                $channels[(string) $channel] = (int) $subscribers;
            }
        }

        return $channels;
    }

    /**
     * Helper function for cluster mode.
     *
     * @param array<string, array<string, mixed>> $aggregated
     * @param null|list<string>                   $combine
     *
     * @return array<string, array<string, mixed>>
     */
    public function aggregatedData(array $aggregated, ?array $combine = null): array {
        $combined_info = [];

        foreach ($aggregated as $section_name => $section_data) {
            foreach ($section_data as $key => $values) {
                if ($section_name === 'commandstats' || $section_name === 'keyspace') {
                    $combined_info[$section_name][$key] = $values;
                    continue;
                }

                if (is_array(reset($values))) {
                    foreach ($values as $sub_key => $sub_values) {
                        $combined_info[$section_name][$key][$sub_key] = $this->combineValues((string) $sub_key, $sub_values, $combine);
                    }
                } else {
                    $combined_info[$section_name][$key] = $this->combineValues($key, $values, $combine);
                }
            }
        }

        return $combined_info;
    }

    /**
     * Helper function for cluster mode.
     *
     * @param list<mixed>       $values
     * @param list<string>|null $combine
     */
    public function combineValues(string $key, array $values, ?array $combine): mixed {
        $numeric = array_filter($values, is_numeric(...));

        // Before the identical values collapse, e.g. every node has the same maxmemory.
        if ($combine && in_array($key, $combine, true) && count($numeric) === count($values)) {
            return array_sum($values);
        }

        $unique = array_unique($values);

        if (count($unique) === 1) {
            return $unique[0];
        }

        if ($key === 'mem_fragmentation_ratio' && count($numeric) === count($values)) {
            return round(array_sum($values) / count($values), 2);
        }

        if ($key === 'used_memory_peak' && count($numeric) === count($values)) {
            return max($values);
        }

        return $values;
    }

    /**
     * VEMB returns the numbers as a mix of strings and floats, depending on the client.
     *
     * @return array<int, float>
     */
    public function parseVectorEmbedding(mixed $reply): array {
        return is_array($reply) ? array_map(static fn (mixed $value): float => (float) $value, array_values($reply)) : [];
    }
}
