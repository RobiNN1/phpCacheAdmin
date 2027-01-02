<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis\Compatibility;

use Exception;
use RedisException;
use RobiNN\Pca\Dashboards\DashboardException;

class Redis extends \Redis implements RedisCompatibilityInterface {
    use RedisExtra;

    /**
     * @var array<int|string, string>
     */
    public array $data_types = [
        self::REDIS_NOT_FOUND => 'other',
        self::REDIS_STRING    => 'string',
        self::REDIS_SET       => 'set',
        self::REDIS_LIST      => 'list',
        self::REDIS_ZSET      => 'zset',
        self::REDIS_HASH      => 'hash',
        self::REDIS_STREAM    => 'stream',
        'ReJSON-RL'           => 'json',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $server;

    /**
     * @param array<string, mixed> $server
     *
     * @throws DashboardException
     */
    public function __construct(array $server) {
        parent::__construct();

        $server['port'] ??= 6379;
        $server['scheme'] ??= 'tcp';
        $this->server = $server;

        $this->connectToServer();

        if ($this->supportsVectorSets()) {
            $this->data_types[self::REDIS_VECTORSET] = 'vectorset';
        }
    }

    private function supportsVectorSets(): bool {
        return defined('Redis::REDIS_VECTORSET');
    }

    /**
     * @throws DashboardException
     */
    private function connectToServer(): void {
        $server = $this->server;

        try {
            if (isset($server['path'])) {
                $this->connect($server['path']);
            } else {
                $this->connect($server['scheme'].'://'.$server['host'], (int) $server['port'], 3, null, 0, 0, [
                    'stream' => $server['ssl'] ?? [],
                ]);
            }

            if (isset($server['password'])) {
                $credentials = isset($server['username']) ? [$server['username'], $server['password']] : $server['password'];

                $this->auth($credentials);
            }

            $database = (int) ($server['database'] ?? 0);

            // The connection would stay in the database 0.
            if ($database !== 0 && !$this->select($database)) {
                throw new RedisException($this->getLastError() ?? 'DB '.$database.' cannot be selected');
            }
        } catch (RedisException $e) {
            $connection = $server['path'] ?? $server['host'].':'.$server['port'];
            throw new DashboardException($e->getMessage().' ['.$connection.']', $e->getCode(), $e);
        }
    }

    public function noTouch(): void {
        try {
            $this->rawcommand('CLIENT', 'NO-TOUCH', 'ON');
        } catch (RedisException) {
            // Older than 7.2.
        }

        $this->clearLastError();
    }

    public function getType(string|int $type): string {
        return $this->data_types[$type] ?? (is_string($type) ? $type : 'unknown');
    }

    /**
     * @throws RedisException
     */
    public function getKeyType(string $key): string {
        $type = $this->type($key);

        if ($type === self::REDIS_NOT_FOUND) {
            $this->setOption(self::OPT_REPLY_LITERAL, true);
            $type = $this->rawcommand('TYPE', $key);
        }

        return $this->getType($type);
    }

    /**
     * @return array<int|string, mixed>
     *
     * @throws RedisException
     */
    public function getInfo(?string $option = null): array {
        if ($this->info_cache === null) {
            try {
                $this->info_cache = $this->parseInfoOutput((string) $this->rawcommand('INFO', 'all'));
            } catch (RedisException) {
                $this->info_cache = [];
            }
        }

        if ($option !== null) {
            return $this->info_cache[strtolower($option)] ?? [];
        }

        return $this->info_cache;
    }

    /**
     * @return array<int, string>
     *
     * @throws RedisException
     */
    public function scanKeys(string $pattern, int $count, ?int $limit = null): array {
        $limit ??= $count;
        $keys = [];

        $iterator = null;

        // Whole batches, cheaper than a count() per key.
        while (false !== ($scan = $this->scan($iterator, $pattern, $count))) {
            array_push($keys, ...$scan);

            if (count($keys) >= $limit) {
                return array_slice($keys, 0, $limit);
            }
        }

        return $keys;
    }

    /**
     * @return iterable<string, array<int, string>>
     *
     * @throws RedisException
     */
    public function scanBatches(string $pattern, int $count, ?string $type = null, string $cursor = '0'): iterable {
        do {
            $args = ['SCAN', $cursor, 'MATCH', $pattern, 'COUNT', (string) $count, ...($type !== null ? ['TYPE', $type] : [])];
            $reply = $this->rawcommand(...$args);

            if (!is_array($reply) || !isset($reply[0], $reply[1]) || !is_array($reply[1])) {
                return;
            }

            $cursor = (string) $reply[0];

            yield $cursor => $reply[1];
        } while ($cursor !== '0');
    }

    /**
     * @return iterable<int, array<int|string, string>>
     *
     * @throws RedisException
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
     * @throws RedisException
     */
    public function listRemoveIndex(string $key, int $index, string $sha1 = ''): int {
        [$script, $args] = $this->listRemoveScript($index, $sha1);

        return (int) $this->eval($script, [$key, ...$args], 1);
    }

    /**
     * Raw, phpredis has copy() only since 6.0.
     *
     * @throws RedisException
     */
    public function copyKey(string $key, string $target): bool {
        $this->clearLastError();
        $reply = $this->rawcommand('COPY', $key, $target);

        if ($reply === false && ($error = $this->getLastError()) !== null) {
            throw new RedisException($error);
        }

        return (int) $reply === 1;
    }

    /**
     * @param array<string, string> $messages
     *
     * @throws RedisException
     */
    public function streamAdd(string $key, string $id, array $messages): string|false {
        return $this->xadd($key, $id, $messages);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisException
     */
    public function streamGroups(string $key): array {
        return $this->xinfo('GROUPS', $key) ?: [];
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisException
     */
    public function streamConsumers(string $key, string $group): array {
        return $this->xinfo('CONSUMERS', $key, $group) ?: [];
    }

    /**
     * @return array<int, mixed>
     *
     * @throws RedisException
     */
    public function streamPending(string $key, string $group): array {
        return $this->xpending($key, $group) ?: [];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RedisException
     */
    public function streamReadGroup(string $key, string $group, string $consumer, int $count): array {
        return $this->xreadgroup($group, $consumer, [$key => '>'], $count) ?: [];
    }

    /**
     * @throws RedisException
     */
    public function streamCreateGroup(string $key, string $group, string $id = '0'): bool {
        return (bool) $this->xgroup('CREATE', $key, $group, $id);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RedisException
     */
    public function vectorInfo(string $key): array {
        $info = $this->supportsVectorSets() ? $this->vinfo($key) : false;

        return is_array($info) ? $info : [];
    }

    /**
     * @return array<int, string>
     *
     * @throws RedisException
     */
    public function vectorMembers(string $key, int $count): array {
        $members = $this->supportsVectorSets() ? $this->vrandmember($key, $count) : false;

        return is_array($members) ? array_map(strval(...), $members) : [];
    }

    /**
     * @return array<int, float>
     *
     * @throws RedisException
     */
    public function vectorEmbedding(string $key, string $element): array {
        return $this->supportsVectorSets() ? $this->parseVectorEmbedding($this->vemb($key, $element)) : [];
    }

    /**
     * @param array<int, float|string> $vector
     *
     * @throws RedisException
     */
    public function vectorAdd(string $key, string $element, array $vector, string $attributes = ''): bool {
        return $this->supportsVectorSets() && $this->vadd($key, $vector, $element, $attributes !== '' ? ['SETATTR' => $attributes] : null);
    }

    /**
     * @throws RedisException
     */
    public function vectorAttributes(string $key, string $element): string {
        // vgetattr() decodes the JSON.
        $attributes = $this->supportsVectorSets() ? $this->consoleCommand(['VGETATTR', $key, $element]) : '';

        return is_string($attributes) ? $attributes : '';
    }

    /**
     * @throws RedisException
     */
    public function vectorRem(string $key, string $element): bool {
        return $this->supportsVectorSets() && $this->vrem($key, $element);
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     *
     * @throws RedisException
     */
    public function memoryUsage(array $keys): array {
        return $this->usageResults($keys, $this->eval($this->memoryUsageScript(), $keys, count($keys)));
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<string, mixed>
     *
     * @throws RedisException
     */
    public function pipelineKeys(array $keys, bool $access = false): array {
        $script_sha = $this->keyInfoSha(fn (string $script): mixed => $this->script('load', $script));

        if ($script_sha === null) {
            return [];
        }

        $pipe = $this->pipeline();

        foreach ($keys as $key) {
            $pipe->evalsha($script_sha, [$key, $access ? 'access' : ''], 1);
        }

        $results = $pipe->exec();

        $data = [];

        foreach ($keys as $i => $key) {
            $result = $results[$i] ?? null;
            if (!is_array($result)) {
                continue;
            }

            if (count($result) < 3) {
                continue;
            }

            $data[$key] = [
                'ttl'   => $result[0],
                'type'  => $this->data_types[(string) $result[1]] ?? $result[1],
                'size'  => $result[2] ?? 0,
                'count' => isset($result[3]) && is_numeric($result[3]) ? (int) $result[3] : null,
            ];

            if ($access) {
                $data[$key] += $this->keyAccessInfo($result);
            }
        }

        return $data;
    }

    public function size(string $key): int {
        $size = $this->rawcommand('MEMORY', 'USAGE', $key);

        return is_int($size) ? $size : 0;
    }

    public function keyEncoding(string $key): string {
        try {
            $encoding = $this->object('encoding', $key);
        } catch (RedisException) {
            return ''; // Refused by an ACL.
        }

        return is_string($encoding) ? $encoding : '';
    }

    /**
     * @param array<int, string> $fields
     *
     * @return array<string, int>
     */
    public function hashFieldTtl(string $key, array $fields): array {
        return $this->parseHashFieldTtl($this->httl($key, $fields), $fields);
    }

    public function hashFieldExpire(string $key, string $field, int $ttl): bool {
        $reply = $ttl > 0 ? $this->hexpire($key, $ttl, [$field]) : $this->hpersist($key, [$field]);

        return $this->hashFieldExpireApplied($reply);
    }

    public function flushDatabase(): bool {
        return $this->flushDB();
    }

    public function databaseSize(): int {
        return $this->dbSize();
    }

    public function execConfig(string $operation, mixed ...$args): mixed {
        return $this->config($operation, ...$args);
    }

    /**
     * @return null|array<int, mixed>
     */
    public function getSlowlog(int $count): ?array {
        return $this->slowlog('GET', $count);
    }

    public function resetSlowlog(): bool {
        return $this->slowlog('RESET');
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisException
     */
    public function latencyLatest(): array {
        return $this->parseLatencyLatest($this->rawcommand('LATENCY', 'LATEST'));
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisException
     */
    public function latencyHistory(string $event): array {
        return $this->parseLatencyHistory($this->rawcommand('LATENCY', 'HISTORY', $event));
    }

    /**
     * @throws RedisException
     */
    public function latencyReset(): bool {
        return is_numeric($this->rawcommand('LATENCY', 'RESET'));
    }

    /**
     * @throws RedisException
     */
    public function latencyDoctor(): string {
        return (string) $this->rawcommand('LATENCY', 'DOCTOR');
    }

    /**
     * @throws RedisException
     */
    public function memoryDoctor(): string {
        return (string) $this->rawcommand('MEMORY', 'DOCTOR');
    }

    /**
     * Error of a command, in a cluster from one node.
     *
     * @param array<int, string> $command
     */
    private function commandError(array $command): ?string {
        try {
            $this->clearLastError();

            return $this->rawcommand(...$command) === false ? $this->getLastError() : null;
        } catch (RedisException $e) {
            return $e->getMessage();
        }
    }

    public function commandExists(string $command): ?bool {
        $info = $this->rawcommand('COMMAND', 'INFO', $command);

        return $this->commandFound($info);
    }

    /**
     * Dragonfly sends the names as status replies, phpredis turns those into true without the option.
     *
     * @throws RedisException
     */
    protected function moduleList(): mixed {
        $literal = $this->getOption(self::OPT_REPLY_LITERAL);
        $this->setOption(self::OPT_REPLY_LITERAL, true);

        try {
            return $this->rawcommand('MODULE', 'LIST');
        } finally {
            $this->setOption(self::OPT_REPLY_LITERAL, $literal);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws RedisException
     */
    public function getClients(): array {
        $self_id = $this->rawcommand('CLIENT', 'ID');

        return $this->parseClientList(
            (string) $this->rawcommand('CLIENT', 'LIST'),
            is_numeric($self_id) ? (string) $self_id : null
        );
    }

    /**
     * @throws RedisException
     */
    public function killClient(string $id): bool {
        return (int) $this->rawcommand('CLIENT', 'KILL', 'ID', $id) > 0;
    }

    public function restoreKeys(string $key, int $ttl, string $value): bool {
        return $this->restore($key, $ttl, $value);
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, string>
     *
     * @throws RedisException
     */
    public function dumpKeys(array $keys): array {
        $pipe = $this->pipeline();

        foreach ($keys as $key) {
            $pipe->dump($key);
        }

        return $this->dumpResults($keys, $pipe->exec());
    }

    /**
     * @throws RedisException
     */
    public function jsonGet(string $key): string {
        return (string) $this->rawcommand('JSON.GET', $key);
    }

    /**
     * @throws RedisException
     */
    public function jsonSet(string $key, mixed $path): bool {
        $raw = $this->rawcommand('JSON.SET', $key, '$', $path);

        return $raw === true || $raw === 'OK';
    }

    /**
     * @return array{channels: array<string, int>, patterns: int}
     *
     * @throws RedisException
     */
    public function pubSubStats(string $pattern = '*'): array {
        $channels = $this->rawcommand('PUBSUB', 'CHANNELS', $pattern);
        $numsub = is_array($channels) && $channels !== [] ? $this->rawcommand('PUBSUB', 'NUMSUB', ...$channels) : [];

        try {
            $numpat = $this->rawcommand('PUBSUB', 'NUMPAT');
        } catch (RedisException) {
            $numpat = 0; // Refused by an ACL.
        }

        return [
            'channels' => $this->parseNumSubReply(is_array($numsub) ? $numsub : []),
            'patterns' => is_numeric($numpat) ? (int) $numpat : 0,
        ];
    }

    /**
     * @throws RedisException
     */
    public function publishMessage(string $channel, string $message): int {
        $receivers = $this->publish($channel, $message);

        return is_int($receivers) ? $receivers : 0;
    }

    /**
     * @return array<int, array{channel: string, message: string, time: int}>
     */
    public function captureMessages(string $pattern, int $seconds, int $limit): array {
        $messages = [];
        $start = microtime(true);

        try {
            $this->setOption(self::OPT_READ_TIMEOUT, $seconds);
            $this->psubscribe([$pattern], static function ($redis, string $p, string $channel, string $message) use (&$messages, $start, $seconds, $limit): void {
                $messages[] = ['channel' => $channel, 'message' => $message, 'time' => time()];

                if (count($messages) >= $limit || (microtime(true) - $start) >= $seconds) {
                    $redis->punsubscribe([$p]);
                }
            });
        } catch (RedisException) {
        } finally {
            try {
                $this->close();
                $this->setOption(self::OPT_READ_TIMEOUT, 0);
                $this->connectToServer();
            } catch (Exception) {
            }
        }

        return array_slice($messages, 0, $limit);
    }

    /**
     * @param array<int, string> $args
     *
     * @throws RedisException
     */
    public function consoleCommand(array $args): mixed {
        $this->setOption(self::OPT_REPLY_LITERAL, true);
        $this->clearLastError();

        $command = array_shift($args);
        $reply = $this->rawcommand($command, ...$args);

        if ($reply === false && ($error = $this->getLastError()) !== null) {
            throw new RedisException($error);
        }

        return $reply;
    }
}
