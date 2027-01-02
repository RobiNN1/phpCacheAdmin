<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis\Compatibility;

use RobiNN\Pca\Dashboards\DashboardException;

interface RedisCompatibilityInterface {
    /**
     * Get a key type from an array.
     */
    public function getType(string|int $type): string;

    /**
     * Get a key type.
     *
     * @throws DashboardException
     */
    public function getKeyType(string $key): string;

    /**
     * Get server info.
     *
     * @return array<int|string, mixed>
     */
    public function getInfo(?string $option = null): array;

    /**
     * Alias to a scan().
     *
     * @param int      $count SCAN COUNT hint.
     * @param int|null $limit Max number of returned keys, defaults to $count.
     *
     * @return array<int, string>
     */
    public function scanKeys(string $pattern, int $count, ?int $limit = null): array;

    /**
     * SCAN the whole keyspace, one batch of keys at a time, so that the caller can stop early.
     *
     * Each batch is keyed by the cursor that continues after it, so a scan can go on in another request.
     *
     * @param string|null $type Only keys of this type (SCAN TYPE, Redis >= 6.0). Clusters ignore it, so the caller checks the type too.
     *
     * @return iterable<string, array<int, string>>
     */
    public function scanBatches(string $pattern, int $count, ?string $type = null, string $cursor = '0'): iterable;

    /**
     * Keep the dashboard's own commands (e.g. HLEN in the key list) from changing the LRU/LFU data of the keys.
     */
    public function noTouch(): void;

    /**
     * Alias to a lRem().
     */
    /**
     * Remove the item at an index, if its SHA1 is $sha1 (when given).
     *
     * @return int 1 removed, 0 no such index, -1 another item is at the index now.
     */
    public function listRemoveIndex(string $key, int $index, string $sha1 = ''): int;

    /**
     * COPY (Redis 6.2), false when $target exists.
     */
    public function copyKey(string $key, string $target): bool;

    /**
     * HSCAN or SSCAN in batches, field => value for a hash, members for a set.
     *
     * @return iterable<int, array<int|string, string>>
     */
    public function collectionScan(string $type, string $key, int $count): iterable;

    /**
     * Alias to a xAdd().
     *
     * @param array<string, string> $messages
     */
    public function streamAdd(string $key, string $id, array $messages): string|false;

    /**
     * Alias to a xInfo('GROUPS').
     *
     * @return array<int, array<string, mixed>>
     */
    public function streamGroups(string $key): array;

    /**
     * Alias to a xInfo('CONSUMERS').
     *
     * @return array<int, array<string, mixed>>
     */
    public function streamConsumers(string $key, string $group): array;

    /**
     * Alias to a xPending().
     *
     * @return array<int, mixed>
     */
    public function streamPending(string $key, string $group): array;

    /**
     * Alias to a xReadGroup().
     *
     * @return array<string, mixed>
     */
    public function streamReadGroup(string $key, string $group, string $consumer, int $count): array;

    /**
     * Alias to a xGroup('CREATE').
     */
    public function streamCreateGroup(string $key, string $group, string $id = '0'): bool;

    /**
     * Alias to a vInfo().
     *
     * @return array<string, mixed>
     */
    public function vectorInfo(string $key): array;

    /**
     * Alias to a vRandMember().
     *
     * @return array<int, string>
     */
    public function vectorMembers(string $key, int $count): array;

    /**
     * Alias to a vEmb().
     *
     * @return array<int, float>
     */
    public function vectorEmbedding(string $key, string $element): array;

    /**
     * Alias to a vAdd().
     *
     * @param array<int, float|string> $vector
     */
    public function vectorAdd(string $key, string $element, array $vector, string $attributes = ''): bool;

    /**
     * Alias to a vGetAttr(), the JSON as it is stored.
     */
    public function vectorAttributes(string $key, string $element): string;

    /**
     * Alias to a vRem().
     */
    public function vectorRem(string $key, string $element): bool;

    /**
     * MEMORY USAGE of each key (Redis >= 4.0), a removed key is left out.
     *
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     */
    public function memoryUsage(array $keys): array;

    /**
     * Pipeline keys for better performance.
     *
     * With $access, each key also gets 'freq' (OBJECT FREQ, LFU policies) and 'idle' (OBJECT IDLETIME, LRU policies),
     * null when the maxmemory-policy does not track it.
     *
     * @param array<int, string> $keys
     *
     * @return array<string, mixed>
     */
    public function pipelineKeys(array $keys, bool $access = false): array;

    /**
     * Get key size, requires Redis >= 4.0.0.
     */
    public function size(string $key): int;

    /**
     * Internal representation of the value, e.g., listpack or hashtable.
     */
    public function keyEncoding(string $key): string;

    /**
     * Time to live of hash fields in seconds. Fields that never expire are not in the result.
     *
     * @param array<int, string> $fields
     *
     * @return array<string, int>
     */
    public function hashFieldTtl(string $key, array $fields): array;

    /**
     * Set the time to live of a single hash field; -1 removes it.
     */
    public function hashFieldExpire(string $key, string $field, int $ttl): bool;

    /**
     * Alias to a flushDB().
     */
    public function flushDatabase(): bool;

    /**
     * Alias to a dbSize().
     */
    public function databaseSize(): int;

    /**
     * Alias to a config().
     */
    public function execConfig(string $operation, mixed ...$args): mixed;

    /**
     * Get Slowlog entries.
     *
     * @return null|array<int, mixed>
     */
    public function getSlowlog(int $count): ?array;

    /**
     * Reset Slowlog.
     */
    public function resetSlowlog(): bool;

    /**
     * Get the latency events recorded by the latency monitor.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latencyLatest(): array;

    /**
     * Get the recorded samples of a single latency event, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latencyHistory(string $event): array;

    /**
     * Discard the recorded latency events. Diagnostics only, no stored data is touched.
     */
    public function latencyReset(): bool;

    /**
     * LATENCY DOCTOR advice, as plain text.
     */
    public function latencyDoctor(): string;

    /**
     * MEMORY DOCTOR advice, as plain text.
     */
    public function memoryDoctor(): string;

    /**
     * Check if the server supports a command, null when it does not tell.
     */
    public function commandExists(string $command): ?bool;

    /**
     * Whether an ACL or a managed service refuses the command. It is only queued in a transaction, so it does not run.
     *
     * @param array<int, string> $command
     */
    public function isRefused(array $command): ?bool;

    /**
     * Get the connected clients with the dashboard's own connection marked.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getClients(): array;

    /**
     * Close a client connection by its ID. Returns false when no client had that ID.
     */
    public function killClient(string $id): bool;

    /**
     * DUMP of more keys at once, without the removed ones.
     *
     * @param array<int, string> $keys
     *
     * @return array<int|string, string>
     */
    public function dumpKeys(array $keys): array;

    /**
     * Alias to a restore(), false when the payload is not valid for this server.
     */
    public function restoreKeys(string $key, int $ttl, string $value): bool;

    /**
     * Get the whole RedisJSON document as a JSON string.
     */
    public function jsonGet(string $key): string;

    /**
     * Replace the whole RedisJSON document with a JSON string.
     */
    public function jsonSet(string $key, mixed $path): bool;

    /**
     * Get active Pub/Sub channels with subscriber counts and the number of pattern subscriptions.
     *
     * @return array{channels: array<string, int>, patterns: int}
     */
    public function pubSubStats(string $pattern = '*'): array;

    /**
     * Publish a message to a channel and get the number of receivers.
     */
    public function publishMessage(string $channel, string $message): int;

    /**
     * Subscribe to a pattern and collect messages for a limited time window.
     *
     * @return array<int, array{channel: string, message: string, time: int}>
     */
    public function captureMessages(string $pattern, int $seconds, int $limit): array;

    /**
     * Run a raw command entered in the console and return its reply.
     *
     * @param array<int, string> $args Command name and its arguments, e.g. ['GET', 'mykey'].
     */
    public function consoleCommand(array $args): mixed;
}
