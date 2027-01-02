<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis\Compatibility\Cluster;

use InvalidArgumentException;
use Redis;
use RedisClusterException;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Dashboards\Redis\Compatibility\Redis as PhpRedis;
use RobiNN\Pca\Dashboards\Redis\Compatibility\RedisCompatibilityInterface;
use RobiNN\Pca\Dashboards\Redis\Compatibility\RedisExtra;

class RedisCluster extends \RedisCluster implements RedisCompatibilityInterface {
    use RedisExtra;

    /**
     * Commands with the key after a subcommand or a number of keys.
     */
    private const KEY_POSITIONS = [
        'XGROUP' => 2, 'XINFO' => 2, 'MEMORY' => 2, 'OBJECT' => 2, 'BITOP' => 2, 'DEBUG' => 2,
        'ZUNION' => 2, 'ZINTER' => 2, 'ZDIFF' => 2, 'ZINTERCARD' => 2, 'SINTERCARD' => 2, 'LMPOP' => 2, 'ZMPOP' => 2,
        'EVAL'   => 3, 'EVALSHA' => 3, 'EVAL_RO' => 3, 'EVALSHA_RO' => 3, 'FCALL' => 3, 'FCALL_RO' => 3, 'BLMPOP' => 3, 'BZMPOP' => 3,
    ];

    /**
     * @var array<int, mixed>
     */
    private array $nodes;

    private mixed $first_node = null;

    /**
     * @var array<int|string, string>
     */
    public array $data_types = [
        Redis::REDIS_NOT_FOUND => 'other',
        Redis::REDIS_STRING    => 'string',
        Redis::REDIS_SET       => 'set',
        Redis::REDIS_LIST      => 'list',
        Redis::REDIS_ZSET      => 'zset',
        Redis::REDIS_HASH      => 'hash',
        Redis::REDIS_STREAM    => 'stream',
        'ReJSON-RL'            => 'json',
    ];

    /**
     * @param array<string, mixed> $server
     *
     * @throws DashboardException
     */
    public function __construct(private readonly array $server) {
        $auth = null;

        if (isset($this->server['password'])) {
            $auth = isset($this->server['username']) ? [$this->server['username'], $this->server['password']] : $this->server['password'];
        }

        // Any context turns TLS on.
        $context = ($this->server['scheme'] ?? 'tcp') === 'tls' ? $this->server['ssl'] ?? [] : null;

        try {
            parent::__construct($this->server['name'] ?? 'default', $this->server['nodes'], 3, 0, false, $auth, $context);
        } catch (RedisClusterException $e) {
            throw new DashboardException($e->getMessage().' ['.implode(',', $this->server['nodes']).']', $e->getCode(), $e);
        }

        $this->nodes = $this->_masters();
        $this->selectDatabase((int) ($this->server['database'] ?? 0));

        if ($this->supportsVectorSets()) {
            $this->data_types[Redis::REDIS_VECTORSET] = 'vectorset';
        }
    }

    /**
     * phpredis has no select() for a cluster, but every node has one connection and that keeps the database.
     *
     * @throws DashboardException
     */
    private function selectDatabase(int $database): void {
        if ($database === 0) {
            return;
        }

        foreach ($this->nodes as $node) {
            try {
                $selected = $this->rawcommand($node, 'SELECT', (string) $database);
                $error = (string) $this->getLastError();
            } catch (RedisClusterException $e) {
                $selected = false;
                $error = $e->getMessage();
            }

            if ($selected !== true && str_contains($error, 'not allowed in cluster mode')) {
                $this->clearLastError(); // Everything is in the database 0.

                return;
            }

            if ($selected !== true) {
                throw new DashboardException(sprintf('Database %d cannot be selected in this cluster. %s', $database, $error));
            }
        }
    }

    private function supportsVectorSets(): bool {
        return defined('Redis::REDIS_VECTORSET');
    }

    public function getType(string|int $type): string {
        return $this->data_types[$type] ?? (is_string($type) ? $type : 'unknown');
    }

    /**
     * @throws RedisClusterException
     */
    public function getKeyType(string $key): string {
        $type = $this->type($key);

        if ($type === Redis::REDIS_NOT_FOUND) {
            $this->setOption(Redis::OPT_REPLY_LITERAL, true);
            $type = $this->rawcommand($key, 'TYPE', $key);
        }

        return $this->getType($type);
    }

    /**
     * @param list<string>|null $combine
     *
     * @return array<string, array<string, mixed>>
     */
    public function getInfo(?string $option = null, ?array $combine = null): array {
        if ($this->info_cache !== null) {
            $info = $this->aggregatedData($this->info_cache, $combine);

            return $option !== null ? ($info[strtolower($option)] ?? []) : $info;
        }

        $aggregated = [];

        foreach ($this->nodes as $node) {
            try {
                $node_info = $this->parseInfoOutput((string) $this->rawcommand($node, 'INFO', 'all'));
            } catch (RedisClusterException) {
                continue;
            }

            foreach ($node_info as $section => $section_data) {
                foreach ($section_data as $key => $value) {
                    $aggregated[$section][$key][] = $value;
                }
            }
        }

        $this->info_cache = $aggregated;
        $info = $this->aggregatedData($aggregated, $combine);

        return $option !== null ? ($info[strtolower($option)] ?? []) : $info;
    }

    /**
     * The first one that answers.
     */
    private function firstNode(): mixed {
        if ($this->first_node === null) {
            $this->first_node = $this->nodes[0];

            foreach ($this->nodes as $node) {
                try {
                    if ($this->ping($node) !== false) {
                        $this->first_node = $node;
                        break;
                    }
                } catch (RedisClusterException) {
                    continue;
                }
            }
        }

        return $this->first_node;
    }

    /**
     * The original one ends with a fatal error when a node is down.
     *
     * @return array<int, string>
     *
     * @throws RedisClusterException
     */
    public function keys(string $pattern): array {
        $keys = [];

        foreach ($this->nodes as $node) {
            $reply = $this->rawcommand($node, 'KEYS', $pattern);
            $keys[] = is_array($reply) ? $reply : [];
        }

        return array_merge(...$keys);
    }

    /**
     * @return array<int, string>
     *
     * @throws RedisClusterException
     */
    public function scanKeys(string $pattern, int $count, ?int $limit = null): array {
        $limit ??= $count;
        $keys = [];

        foreach ($this->nodes as $node) {
            $iterator = null;

            // Whole batches, cheaper than a count() per key.
            while (false !== ($scan = $this->scan($iterator, $node, $pattern, $count))) {
                array_push($keys, ...$scan);

                if (count($keys) >= $limit) {
                    return array_slice($keys, 0, $limit);
                }
            }
        }

        return $keys;
    }

    public function noTouch(): void {
        foreach ($this->nodes as $node) {
            try {
                $this->rawcommand($node, 'CLIENT', 'NO-TOUCH', 'ON');
            } catch (RedisClusterException) {
                // Older than 7.2.
            }
        }

        $this->clearLastError();
    }

    /**
     * The type is not passed on, phpredis does not support it for a cluster node.
     *
     * @return iterable<string, array<int, string>>
     *
     * @throws RedisClusterException
     */
    public function scanBatches(string $pattern, int $count, ?string $type = null, string $cursor = '0'): iterable {
        $nodes = array_values($this->nodes);
        $node_count = count($nodes);
        [$first, $node_cursor] = $this->splitClusterCursor($cursor);

        for ($index = $first; $index < $node_count; $index++) {
            // null starts a node, 0 means it is done.
            $iterator = $index === $first && $node_cursor !== '0' ? (int) $node_cursor : null;

            while (false !== ($scan = $this->scan($iterator, $nodes[$index], $pattern, $count))) {
                yield $this->clusterCursor($index, (string) $iterator, $node_count) => array_map(strval(...), $scan);
            }
        }
    }

    /**
     * @return iterable<int, array<int|string, string>>
     *
     * @throws RedisClusterException
     */
    public function collectionScan(string $type, string $key, int $count): iterable {
        $iterator = null;

        do {
            $batch = $type === 'hash' ? $this->hscan($key, $iterator, null, $count) : $this->sscan($key, $iterator, null, $count);

            if (is_array($batch) && $batch !== []) {
                yield $batch;
            }
        } while ($batch !== false && $iterator !== null && (string) $iterator !== '0');
    }

    /**
     * @throws RedisClusterException
     */
    public function listRemoveIndex(string $key, int $index, string $sha1 = ''): int {
        [$script, $args] = $this->listRemoveScript($index, $sha1);

        return (int) $this->eval($script, [$key, ...$args], 1);
    }

    /**
     * Raw, phpredis has copy() only since 6.0.
     *
     * @throws RedisClusterException
     */
    public function copyKey(string $key, string $target): bool {
        $this->clearLastError();
        $reply = $this->rawcommand($key, 'COPY', $key, $target);

        if ($reply === false && ($error = $this->getLastError()) !== null) {
            throw new RedisClusterException($error);
        }

        return (int) $reply === 1;
    }

    /**
     * @param array<string, string> $messages
     *
     * @throws RedisClusterException
     */
    public function streamAdd(string $key, string $id, array $messages): string|false {
        return $this->xadd($key, $id, $messages);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisClusterException
     */
    public function streamGroups(string $key): array {
        return $this->xinfo('GROUPS', $key) ?: [];
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisClusterException
     */
    public function streamConsumers(string $key, string $group): array {
        return $this->xinfo('CONSUMERS', $key, $group) ?: [];
    }

    /**
     * @return array<int, mixed>
     *
     * @throws RedisClusterException
     */
    public function streamPending(string $key, string $group): array {
        return $this->xpending($key, $group) ?: [];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RedisClusterException
     */
    public function streamReadGroup(string $key, string $group, string $consumer, int $count): array {
        return $this->xreadgroup($group, $consumer, [$key => '>'], $count) ?: [];
    }

    /**
     * @throws RedisClusterException
     */
    public function streamCreateGroup(string $key, string $group, string $id = '0'): bool {
        return (bool) $this->xgroup('CREATE', $key, $group, $id);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RedisClusterException
     */
    public function vectorInfo(string $key): array {
        $info = $this->supportsVectorSets() ? $this->vinfo($key) : false;

        return is_array($info) ? $info : [];
    }

    /**
     * @return array<int, string>
     *
     * @throws RedisClusterException
     */
    public function vectorMembers(string $key, int $count): array {
        $members = $this->supportsVectorSets() ? $this->vrandmember($key, $count) : false;

        return is_array($members) ? array_map(strval(...), $members) : [];
    }

    /**
     * @return array<int, float>
     *
     * @throws RedisClusterException
     */
    public function vectorEmbedding(string $key, string $element): array {
        return $this->supportsVectorSets() ? $this->parseVectorEmbedding($this->vemb($key, $element)) : [];
    }

    /**
     * @param array<int, float|string> $vector
     *
     * @throws RedisClusterException
     */
    public function vectorAdd(string $key, string $element, array $vector, string $attributes = ''): bool {
        return $this->supportsVectorSets() && $this->vadd($key, $vector, $element, $attributes !== '' ? ['SETATTR' => $attributes] : null);
    }

    /**
     * @throws RedisClusterException
     */
    public function vectorAttributes(string $key, string $element): string {
        // vgetattr() decodes the JSON.
        $attributes = $this->supportsVectorSets() ? $this->consoleCommand(['VGETATTR', $key, $element]) : '';

        return is_string($attributes) ? $attributes : '';
    }

    /**
     * @throws RedisClusterException
     */
    public function vectorRem(string $key, string $element): bool {
        return $this->supportsVectorSets() && $this->vrem($key, $element);
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     *
     * @throws RedisClusterException
     */
    public function memoryUsage(array $keys): array {
        return $this->existingSizes($this->pipelineKeys($keys));
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<string, mixed>
     *
     * @throws RedisClusterException
     */
    public function pipelineKeys(array $keys, bool $access = false): array {
        // Every master needs the script, the key can live on any of them.
        $script_sha = $this->keyInfoSha(function (string $script): ?string {
            $sha = null;

            foreach ($this->nodes as $master) {
                $sha = $this->script($master, 'load', $script) ?: $sha;
            }

            return $sha;
        });

        if ($script_sha === null) {
            return [];
        }

        $data = [];

        foreach ($keys as $key) {
            $results = $this->evalsha($script_sha, [$key, $access ? 'access' : ''], 1);

            if (is_array($results) && count($results) >= 3) {
                $data[$key] = [
                    'ttl'   => $results[0],
                    'type'  => $this->data_types[(string) $results[1]] ?? $results[1],
                    'size'  => $results[2] ?? 0,
                    'count' => isset($results[3]) && is_numeric($results[3]) ? (int) $results[3] : null,
                ];

                if ($access) {
                    $data[$key] += $this->keyAccessInfo($results);
                }
            }
        }

        return $data;
    }

    /**
     * @throws RedisClusterException
     */
    public function size(string $key): int {
        $size = $this->rawcommand($key, 'MEMORY', 'USAGE', $key);

        return is_int($size) ? $size : 0;
    }

    /**
     * @throws RedisClusterException
     */
    public function keyEncoding(string $key): string {
        try {
            $encoding = $this->object('encoding', $key);
        } catch (RedisClusterException) {
            return ''; // Refused by an ACL.
        }

        return is_string($encoding) ? $encoding : '';
    }

    /**
     * @param array<int, string> $fields
     *
     * @return array<string, int>
     *
     * @throws RedisClusterException
     */
    public function hashFieldTtl(string $key, array $fields): array {
        return $this->parseHashFieldTtl($this->httl($key, $fields), $fields);
    }

    /**
     * @throws RedisClusterException
     */
    public function hashFieldExpire(string $key, string $field, int $ttl): bool {
        $reply = $ttl > 0 ? $this->hexpire($key, $ttl, [$field]) : $this->hpersist($key, [$field]);

        return $this->hashFieldExpireApplied($reply);
    }

    /**
     * @throws RedisClusterException
     */
    public function flushDatabase(): bool {
        foreach ($this->nodes as $node) {
            $this->flushDB($node);
        }

        return true;
    }

    public function databaseSize(): int {
        $total = 0;

        foreach ($this->_masters() as $node) {
            try {
                $total += $this->dbSize($node);
            } catch (RedisClusterException) {
                continue;
            }
        }

        return $total;
    }

    /**
     * @return array<string, mixed>|true
     *
     * @throws RedisClusterException|InvalidArgumentException
     */
    public function execConfig(string $operation, mixed ...$args): array|true {
        switch (strtoupper($operation)) {
            case 'GET':
                if ($args === []) {
                    throw new InvalidArgumentException('CONFIG GET requires a parameter name.');
                }

                $result = $this->rawcommand($this->firstNode(), 'CONFIG', 'GET', $args[0]);

                return isset($result[0], $result[1]) ? [$result[0] => $result[1]] : [];
            case 'SET':
                if (count($args) < 2) {
                    throw new InvalidArgumentException('CONFIG SET requires a parameter name and a value.');
                }

                foreach ($this->nodes as $node) {
                    $this->rawcommand($node, 'CONFIG', 'SET', $args[0], $args[1]);
                }

                return true;
            case 'REWRITE':
            case 'RESETSTAT':
                foreach ($this->nodes as $node) {
                    $this->rawcommand($node, 'CONFIG', strtoupper($operation));
                }

                return true;
            default:
                throw new InvalidArgumentException('Unsupported CONFIG operation: '.$operation);
        }
    }

    /**
     * @return null|array<int, mixed>
     */
    public function getSlowlog(int $count): ?array {
        $all_logs = [];

        foreach ($this->nodes as $node) {
            try {
                $logs = $this->rawcommand($node, 'SLOWLOG', 'GET', $count);
            } catch (RedisClusterException) {
                continue;
            }

            if (is_array($logs) && $logs !== []) {
                array_push($all_logs, ...$logs);
            }
        }

        usort($all_logs, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        return $all_logs;
    }

    /**
     * @throws RedisClusterException
     */
    public function resetSlowlog(): bool {
        foreach ($this->nodes as $node) {
            $this->rawcommand($node, 'SLOWLOG', 'RESET');
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latencyLatest(): array {
        $events = [];

        foreach ($this->nodes as $node) {
            try {
                $node_events = $this->parseLatencyLatest($this->rawcommand($node, 'LATENCY', 'LATEST'), implode(':', (array) $node));
            } catch (RedisClusterException) {
                continue;
            }

            if ($node_events !== []) {
                array_push($events, ...$node_events);
            }
        }

        return $events;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latencyHistory(string $event): array {
        $samples = [];

        foreach ($this->nodes as $node) {
            try {
                $node_samples = $this->parseLatencyHistory(
                    $this->rawcommand($node, 'LATENCY', 'HISTORY', $event),
                    implode(':', (array) $node)
                );
            } catch (RedisClusterException) {
                continue;
            }

            if ($node_samples !== []) {
                array_push($samples, ...$node_samples);
            }
        }

        usort($samples, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);

        return $samples;
    }

    public function latencyReset(): bool {
        foreach ($this->nodes as $node) {
            try {
                $this->rawcommand($node, 'LATENCY', 'RESET');
            } catch (RedisClusterException) {
                continue;
            }
        }

        return true;
    }

    public function latencyDoctor(): string {
        return $this->perNodeReply('LATENCY', 'DOCTOR');
    }

    public function memoryDoctor(): string {
        return $this->perNodeReply('MEMORY', 'DOCTOR');
    }

    private function perNodeReply(string ...$command): string {
        $replies = [];

        foreach ($this->nodes as $node) {
            try {
                $replies[] = implode(':', (array) $node).': '.trim((string) $this->rawcommand($node, ...$command));
            } catch (RedisClusterException) {
                continue;
            }
        }

        return implode("\n\n", $replies);
    }

    /**
     * Error of a command, in a cluster from one node.
     *
     * @param array<int, string> $command
     */
    private function commandError(array $command): ?string {
        try {
            $this->clearLastError();

            return $this->rawcommand($this->firstNode(), ...$command) === false ? $this->getLastError() : null;
        } catch (RedisClusterException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @throws RedisClusterException
     */
    public function commandExists(string $command): bool {
        $info = $this->rawcommand($this->firstNode(), 'COMMAND', 'INFO', $command);

        return is_array($info[0] ?? null);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getClients(): array {
        $clients = [];

        foreach ($this->nodes as $node) {
            try {
                $self_id = $this->rawcommand($node, 'CLIENT', 'ID');
                $node_clients = $this->parseClientList(
                    (string) $this->rawcommand($node, 'CLIENT', 'LIST'),
                    is_numeric($self_id) ? (string) $self_id : null,
                    implode(':', (array) $node)
                );
            } catch (RedisClusterException) {
                continue;
            }

            if ($node_clients !== []) {
                array_push($clients, ...$node_clients);
            }
        }

        return $clients;
    }

    public function killClient(string $id): bool {
        $killed = false;

        foreach ($this->nodes as $node) {
            try {
                $killed = (int) $this->rawcommand($node, 'CLIENT', 'KILL', 'ID', $id) > 0 || $killed;
            } catch (RedisClusterException) {
                continue;
            }
        }

        return $killed;
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, string>
     */
    public function dumpKeys(array $keys): array {
        return $this->dumpResults($keys, array_map($this->dump(...), array_values($keys)));
    }

    /**
     * @throws RedisClusterException
     */
    public function restoreKeys(string $key, int $ttl, string $value): bool {
        return $this->restore($key, $ttl, $value);
    }

    /**
     * @throws RedisClusterException
     */
    public function jsonGet(string $key): string {
        return (string) $this->rawcommand($key, 'JSON.GET', $key);
    }

    /**
     * @throws RedisClusterException
     */
    public function jsonSet(string $key, mixed $path): bool {
        $raw = $this->rawcommand($key, 'JSON.SET', $key, '$', $path);

        return $raw === true || $raw === 'OK';
    }

    /**
     * @throws RedisClusterException
     */
    protected function moduleList(): mixed {
        return $this->rawcommand($this->firstNode(), 'MODULE', 'LIST');
    }

    /**
     * @return array{channels: array<string, int>, patterns: int}
     */
    public function pubSubStats(string $pattern = '*'): array {
        $channels = [];
        $patterns = 0;

        foreach ($this->nodes as $node) {
            try {
                $node_channels = $this->rawcommand($node, 'PUBSUB', 'CHANNELS', $pattern);

                if (is_array($node_channels) && $node_channels !== []) {
                    $numsub = $this->rawcommand($node, 'PUBSUB', 'NUMSUB', ...$node_channels);

                    foreach ($this->parseNumSubReply(is_array($numsub) ? $numsub : []) as $channel => $subscribers) {
                        $channels[$channel] = ($channels[$channel] ?? 0) + $subscribers;
                    }
                }

                $numpat = $this->rawcommand($node, 'PUBSUB', 'NUMPAT');
                $patterns += is_numeric($numpat) ? (int) $numpat : 0;
            } catch (RedisClusterException) {
                continue;
            }
        }

        return ['channels' => $channels, 'patterns' => $patterns];
    }

    /**
     * @throws RedisClusterException
     */
    public function publishMessage(string $channel, string $message): int {
        $receivers = $this->publish($channel, $message);

        return is_int($receivers) ? $receivers : 0;
    }

    /**
     * Messages are broadcast to all cluster nodes, so subscribing to a single node is enough.
     *
     * @return array<int, array{channel: string, message: string, time: int}>
     */
    public function captureMessages(string $pattern, int $seconds, int $limit): array {
        [$host, $port] = $this->firstNode();

        $server = ['host' => $host, 'port' => (int) $port];

        foreach (['username', 'password', 'scheme', 'ssl'] as $key) {
            if (isset($this->server[$key])) {
                $server[$key] = $this->server[$key];
            }
        }

        try {
            return (new PhpRedis($server))->captureMessages($pattern, $seconds, $limit);
        } catch (DashboardException) {
            return [];
        }
    }

    /**
     * @param array<int, string> $args
     *
     * @throws RedisClusterException
     */
    public function consoleCommand(array $args): mixed {
        $this->setOption(Redis::OPT_REPLY_LITERAL, true);
        $this->clearLastError();

        $command = strtoupper($args[0]);
        $position = self::KEY_POSITIONS[$command] ?? 1;

        if ($command === 'XREAD' || $command === 'XREADGROUP') {
            $position = (int) array_search('STREAMS', array_map(strtoupper(...), $args), true) + 1;
        }

        $target = $args[$position] ?? $args[1] ?? $this->firstNode();
        $reply = $this->rawcommand($target, ...$args);

        if ($reply === false && ($error = $this->getLastError()) !== null) {
            throw new RedisClusterException($error);
        }

        return $reply;
    }
}
