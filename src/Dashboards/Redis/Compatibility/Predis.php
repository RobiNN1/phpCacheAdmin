<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis\Compatibility;

use Exception;
use Predis\Client;
use Predis\Collection\Iterator\Keyspace;
use Predis\Command\RawCommand;
use Predis\Response\ServerException;
use Predis\Response\Status;
use RuntimeException;
use Throwable;

class Predis extends Client implements RedisCompatibilityInterface {
    use RedisExtra;

    /**
     * @var array<string, string>
     */
    public array $data_types = [
        'none'      => 'none',
        'other'     => 'other',
        'string'    => 'string',
        'set'       => 'set',
        'list'      => 'list',
        'zset'      => 'zset',
        'hash'      => 'hash',
        'stream'    => 'stream',
        'vectorset' => 'vectorset',
        'ReJSON-RL' => 'json',
    ];

    /**
     * @param array<string, mixed> $server
     */
    public function __construct(private array $server) {
        if (isset($this->server['path'])) {
            $connect = [
                'scheme' => 'unix',
                'path'   => $this->server['path'],
            ];
        } else {
            $connect = [
                'scheme' => $this->server['scheme'] ?? 'tcp',
                'host'   => $this->server['host'],
                'port'   => $this->server['port'] ??= 6379,
                'ssl'    => $this->server['ssl'] ?? null,
            ];
        }

        if (isset($this->server['read_write_timeout'])) {
            $connect['read_write_timeout'] = $this->server['read_write_timeout'];
        }

        parent::__construct($connect + [
                'database' => $this->server['database'] ?? 0,
                'username' => $this->server['username'] ?? null,
                'password' => $this->server['password'] ?? null,
            ]);
    }

    public function noTouch(): void {
        try {
            $this->executeRaw(['CLIENT', 'NO-TOUCH', 'ON']);
        } catch (Throwable) {
            // Older than 7.2.
        }
    }

    public function getType(string|int $type): string {
        return $this->data_types[$type] ?? (is_string($type) ? $type : 'unknown');
    }

    public function getKeyType(string $key): string {
        $type = (string) $this->type($key);

        return $this->getType($type);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getInfo(?string $option = null): array {
        if ($this->info_cache === null) {
            try {
                $this->info_cache = $this->parseInfoOutput((string) $this->executeRaw(['INFO', 'all']));
            } catch (Exception) {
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
     */
    public function scanKeys(string $pattern, int $count, ?int $limit = null): array {
        $limit ??= $count;
        $keys = [];

        foreach (new Keyspace($this, $pattern, $count) as $item) {
            $keys[] = $item;

            if (count($keys) >= $limit) {
                break;
            }
        }

        return $keys;
    }

    /**
     * @return iterable<string, array<int, string>>
     *
     * @throws Exception
     */
    public function scanBatches(string $pattern, int $count, ?string $type = null, string $cursor = '0'): iterable {
        do {
            $args = ['SCAN', $cursor, 'MATCH', $pattern, 'COUNT', (string) $count, ...($type !== null ? ['TYPE', $type] : [])];
            $reply = $this->executeRaw($args);

            if (!is_array($reply) || !isset($reply[0], $reply[1]) || !is_array($reply[1])) {
                return;
            }

            $cursor = (string) $reply[0];

            yield $cursor => $reply[1];
        } while ($cursor !== '0');
    }

    /**
     * @return iterable<int, array<int|string, string>>
     */
    public function collectionScan(string $type, string $key, int $count): iterable {
        $cursor = '0';

        do {
            [$cursor, $batch] = $type === 'hash' ? $this->hscan($key, $cursor, ['COUNT' => $count]) : $this->sscan($key, $cursor, ['COUNT' => $count]);

            if (is_array($batch) && $batch !== []) {
                yield $batch;
            }
        } while ((string) $cursor !== '0');
    }

    public function listRemoveIndex(string $key, int $index, string $sha1 = ''): int {
        [$script, $args] = $this->listRemoveScript($index, $sha1);

        return (int) $this->eval($script, 1, $key, ...$args);
    }

    public function copyKey(string $key, string $target): bool {
        return $this->copy($key, $target) === 1;
    }

    /**
     * @param array<string, string> $messages
     */
    public function streamAdd(string $key, string $id, array $messages): string {
        return $this->xadd($key, $messages, $id);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Throwable
     */
    public function streamGroups(string $key): array {
        return $this->xinfo->groups($key) ?: [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function streamConsumers(string $key, string $group): array {
        return $this->xinfo->consumers($key, $group) ?: [];
    }

    /**
     * @return array<int, mixed>
     */
    public function streamPending(string $key, string $group): array {
        return $this->xpending($key, $group) ?: [];
    }

    /**
     * @return array<string, mixed>
     */
    public function streamReadGroup(string $key, string $group, string $consumer, int $count): array {
        return $this->xreadgroup_claim($group, $consumer, [$key => '>'], $count) ?: [];
    }

    public function streamCreateGroup(string $key, string $group, string $id = '0'): bool {
        return (string) $this->xgroup->create($key, $group, $id) === 'OK';
    }

    /**
     * @return array<string, mixed>
     */
    public function vectorInfo(string $key): array {
        $info = $this->vinfo($key);

        return is_array($info) ? $info : [];
    }

    /**
     * @return array<int, string>
     */
    public function vectorMembers(string $key, int $count): array {
        $members = $this->vrandmember($key, $count);

        return is_array($members) ? array_map(strval(...), $members) : [];
    }

    /**
     * @return array<int, float>
     * @throws Throwable
     */
    public function vectorEmbedding(string $key, string $element): array {
        // vemb() of Predis fails on the empty reply for a missing element.
        return $this->parseVectorEmbedding($this->executeCommand(new RawCommand('VEMB', [$key, $element])));
    }

    /**
     * @param array<int, float|string> $vector
     */
    public function vectorAdd(string $key, string $element, array $vector, string $attributes = ''): bool {
        // By position, the names of the arguments would be lost.
        return (bool) $this->__call('vadd', [$key, $vector, $element, null, false, null, null, $attributes !== '' ? $attributes : null]);
    }

    public function vectorAttributes(string $key, string $element): string {
        return (string) $this->vgetattr($key, $element, true);
    }

    public function vectorRem(string $key, string $element): bool {
        return $this->vrem($key, $element);
    }

    public function rawcommand(string $command, mixed ...$arguments): mixed {
        return $this->executeRaw(func_get_args());
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     */
    public function memoryUsage(array $keys): array {
        return $this->usageResults($keys, $this->eval($this->memoryUsageScript(), count($keys), ...$keys));
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<string, mixed>
     */
    public function pipelineKeys(array $keys, bool $access = false): array {
        $script_sha = $this->keyInfoSha(fn (string $script): mixed => $this->script('load', $script));

        if ($script_sha === null) {
            return [];
        }

        $results = $this->pipeline(function ($pipe) use ($keys, $script_sha, $access): void {
            foreach ($keys as $key) {
                $pipe->evalsha($script_sha, 1, $key, $access ? 'access' : '');
            }
        });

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
        $size = $this->executeRaw(['MEMORY', 'USAGE', $key]);

        return is_int($size) ? $size : 0;
    }

    /** @noinspection PhpRedundantCatchClauseInspection */
    public function keyEncoding(string $key): string {
        try {
            $encoding = $this->object('encoding', $key);
        } catch (ServerException) {
            return ''; // Dragonfly has no OBJECT.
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

    /** @noinspection PhpRedundantCatchClauseInspection */
    public function hashFieldExpire(string $key, string $field, int $ttl): bool {
        try {
            $reply = $ttl > 0 ? $this->hexpire($key, $ttl, [$field]) : $this->hpersist($key, [$field]);
        } catch (ServerException) {
            return false; // Dragonfly has no HPERSIST, phpredis returns false as well.
        }

        return $this->hashFieldExpireApplied($reply);
    }

    public function flushDatabase(): bool {
        return (string) $this->flushdb() === 'OK';
    }

    public function databaseSize(): int {
        return $this->dbsize();
    }

    public function execConfig(string $operation, mixed ...$args): mixed {
        return $this->config($operation, ...array_values($args));
    }

    /**
     * @return null|array<int, mixed>
     */
    public function getSlowlog(int $count): ?array {
        return $this->rawcommand('SLOWLOG', 'GET', (string) $count);
    }

    public function resetSlowlog(): bool {
        return (string) $this->slowlog('RESET') === 'OK';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latencyLatest(): array {
        return $this->parseLatencyLatest($this->rawcommand('LATENCY', 'LATEST'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latencyHistory(string $event): array {
        return $this->parseLatencyHistory($this->rawcommand('LATENCY', 'HISTORY', $event));
    }

    public function latencyReset(): bool {
        return is_numeric($this->rawcommand('LATENCY', 'RESET'));
    }

    public function latencyDoctor(): string {
        return (string) $this->rawcommand('LATENCY', 'DOCTOR');
    }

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
            $this->executeCommand(RawCommand::create(...$command));

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    public function commandExists(string $command): ?bool {
        $info = $this->rawcommand('COMMAND', 'INFO', $command);

        return $this->commandFound($info);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getClients(): array {
        $self_id = $this->rawcommand('CLIENT', 'ID');

        return $this->parseClientList(
            (string) $this->rawcommand('CLIENT', 'LIST'),
            is_numeric($self_id) ? (string) $self_id : null
        );
    }

    public function killClient(string $id): bool {
        return (int) $this->rawcommand('CLIENT', 'KILL', 'ID', $id) > 0;
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, string>
     */
    public function dumpKeys(array $keys): array {
        return $this->dumpResults($keys, $this->pipeline(static function ($pipe) use ($keys): void {
            foreach ($keys as $key) {
                $pipe->dump($key);
            }
        }));
    }

    /** @noinspection PhpRedundantCatchClauseInspection */
    public function restoreKeys(string $key, int $ttl, string $value): bool {
        try {
            return (string) $this->restore($key, $ttl, $value) === 'OK';
        } catch (ServerException) {
            return false; // Not a valid dump, phpredis returns false as well.
        }
    }

    /**
     * @throws Exception
     */
    public function jsonGet(string $key): string {
        return (string) $this->json('jsonget', [$key]);
    }

    /**
     * @throws Exception
     */
    public function jsonSet(string $key, mixed $path): bool {
        return (string) $this->json('jsonset', [$key, '$', $path]) === 'OK';
    }

    /**
     * Run a native JSON command.
     *
     * @param array<int, mixed> $arguments
     *
     * @throws Exception
     */
    private function json(string $id, array $arguments): mixed {
        try {
            return $this->executeCommand($this->createCommand($id, $arguments));
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @return array{channels: array<string, int>, patterns: int}
     */
    public function pubSubStats(string $pattern = '*'): array {
        $channels = $this->executeRaw(['PUBSUB', 'CHANNELS', $pattern]);
        $numsub = is_array($channels) && $channels !== [] ? $this->executeRaw(array_merge(['PUBSUB', 'NUMSUB'], $channels)) : [];
        $numpat = $this->executeRaw(['PUBSUB', 'NUMPAT']);

        return [
            'channels' => $this->parseNumSubReply(is_array($numsub) ? $numsub : []),
            'patterns' => is_numeric($numpat) ? (int) $numpat : 0,
        ];
    }

    public function publishMessage(string $channel, string $message): int {
        return $this->publish($channel, $message);
    }

    /**
     * @return array<int, array{channel: string, message: string, time: int}>
     */
    public function captureMessages(string $pattern, int $seconds, int $limit): array {
        $messages = [];
        $start = microtime(true);

        // A separate connection with a read timeout, so the blocking subscription can end.
        $client = new self(['read_write_timeout' => $seconds] + $this->server);

        try {
            $pubsub = $client->pubSubLoop();
            $pubsub->psubscribe($pattern);

            foreach ($pubsub as $message) {
                if ($message->kind === 'pmessage') {
                    $messages[] = ['channel' => (string) $message->channel, 'message' => (string) $message->payload, 'time' => time()];
                }

                if (count($messages) >= $limit || (microtime(true) - $start) >= $seconds) {
                    break;
                }
            }
        } catch (Exception) {
        }

        $client->disconnect();

        return $messages;
    }

    /**
     * @param array<int, string> $args
     *
     * @throws Throwable
     */
    public function consoleCommand(array $args): mixed {
        $reply = $this->executeCommand(RawCommand::create(...$args));

        return $reply instanceof Status ? $reply->getPayload() : $reply;
    }
}
