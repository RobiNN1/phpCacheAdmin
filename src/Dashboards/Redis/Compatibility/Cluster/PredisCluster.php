<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis\Compatibility\Cluster;

use Exception;
use InvalidArgumentException;
use Predis\Client as PredisClient;
use Predis\Cluster\RedisStrategy;
use Predis\Collection\Iterator\Keyspace;
use Predis\Command\CommandInterface;
use Predis\Command\RawCommand;
use Predis\Connection\ConnectionException;
use Predis\Connection\ConnectionInterface;
use Predis\NotSupportedException;
use Predis\Response\ServerException;
use Predis\Response\Status;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Dashboards\Redis\Compatibility\Predis;
use RobiNN\Pca\Dashboards\Redis\Compatibility\RedisCompatibilityInterface;
use RobiNN\Pca\Dashboards\Redis\Compatibility\RedisExtra;
use RuntimeException;
use Throwable;
use Traversable;

class PredisCluster extends PredisClient implements RedisCompatibilityInterface {
    use RedisExtra;

    /**
     * @var array<int, PredisClient>
     */
    private array $nodes;

    /**
     * Index of the first one that answers.
     */
    private int $first_node = 0;

    /**
     * @var array<int|string, string>
     */
    public array $data_types = [
        'none'      => 'other',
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
     *
     * @throws DashboardException
     */
    public function __construct(private readonly array $server) {
        $scheme = ($this->server['scheme'] ?? 'tcp') === 'tls' ? 'tls' : 'tcp';
        // The nodes from CLUSTER SLOTS have only an address, the rest comes from here.
        $cluster_options = ['cluster' => 'redis', 'parameters' => ['scheme' => $scheme]];

        if ($scheme === 'tls') {
            $cluster_options['parameters']['ssl'] = $this->server['ssl'] ?? [];
        }

        if (isset($this->server['password'])) {
            $cluster_options['parameters']['password'] = $this->server['password'];

            if (isset($this->server['username'])) {
                $cluster_options['parameters']['username'] = $this->server['username'];
            }
        }

        if ((int) ($this->server['database'] ?? 0) !== 0) {
            $cluster_options['parameters']['database'] = (int) $this->server['database'];
        }

        try {
            try {
                $this->connectNodes($cluster_options);
            } catch (Exception $e) {
                if (!str_contains($e->getMessage(), 'not allowed in cluster mode')) {
                    throw $e;
                }

                unset($cluster_options['parameters']['database']); // Everything is in the database 0.
                $this->connectNodes($cluster_options);
            }

            // It finds the other masters on its own, a node that is down would only get its commands.
            parent::__construct([$this->server['nodes'][$this->first_node]], $cluster_options);
        } catch (Exception $e) {
            throw new DashboardException($e->getMessage().' ['.implode(', ', $this->server['nodes']).']', $e->getCode(), $e);
        }
    }

    /**
     * One node that answers is enough, the others can be down.
     *
     * @param array{cluster: string, parameters: array<string, mixed>} $options
     *
     * @throws Exception
     */
    private function connectNodes(array $options): void {
        $this->nodes = [];
        $error = null;

        foreach ($this->server['nodes'] as $i => $node) {
            $this->nodes[$i] = new PredisClient($options['parameters']['scheme'].'://'.$node, $options);
        }

        foreach ($this->nodes as $i => $node) {
            try {
                $node->connect();
                $this->first_node = $i;

                return;
            } catch (Exception $e) {
                // The answer of a node says more than a refused connection.
                $error = $e instanceof ConnectionException ? $error ?? $e : $e;
            }
        }

        if ($error instanceof Exception) {
            throw $error;
        }
    }

    public function getType(string|int $type): string {
        return $this->data_types[$type] ?? (is_string($type) ? $type : 'unknown');
    }

    public function getKeyType(string $key): string {
        $type = $this->type($key);

        if ($type === 'none') {
            $type = $this->executeRaw(['TYPE', $key]);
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
                $node_info = $this->parseInfoOutput((string) $node->executeRaw(['INFO', 'all']));
            } catch (Exception) {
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
     * @return array<int, string>
     */
    public function keys(string $pattern): array {
        $keys = [];

        foreach ($this->nodes as $node) {
            foreach ($node->keys($pattern) as $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @return array<int, string>
     */
    public function scanKeys(string $pattern, int $count, ?int $limit = null): array {
        $limit ??= $count;
        $keys = [];

        foreach ($this->nodes as $node) {
            foreach (new Keyspace($node, $pattern, $count) as $item) {
                $keys[] = $item;

                if (count($keys) >= $limit) {
                    return $keys;
                }
            }
        }

        return $keys;
    }

    public function noTouch(): void {
        $command = ['CLIENT', 'NO-TOUCH', 'ON'];

        $cluster = $this->getConnection();

        if ($cluster instanceof Traversable) {
            foreach ($cluster as $connection) {
                try {
                    if ($connection instanceof ConnectionInterface) {
                        $connection->executeCommand(RawCommand::create(...$command));
                    }
                } catch (Throwable) {
                    // Older than 7.2.
                }
            }
        }

        foreach ($this->nodes as $node) {
            try {
                $node->executeRaw($command);
            } catch (Throwable) {
                // Older than 7.2.
            }
        }
    }

    /**
     * The type is not passed on, the keyspace iterator does not support it.
     *
     * @return iterable<string, array<int, string>>
     */
    public function scanBatches(string $pattern, int $count, ?string $type = null, string $cursor = '0'): iterable {
        $node_count = count($this->nodes);
        [$first, $node_cursor] = $this->splitClusterCursor($cursor);

        for ($index = $first; $index < $node_count; $index++) {
            $node_cursor = $index === $first ? $node_cursor : '0';

            do {
                [$node_cursor, $keys] = $this->nodes[$index]->scan($node_cursor, ['MATCH' => $pattern, 'COUNT' => $count]);
                $node_cursor = (string) $node_cursor;

                yield $this->clusterCursor($index, $node_cursor, $node_count) => array_map(strval(...), (array) $keys);
            } while ($node_cursor !== '0');
        }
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
        return $this->nodes[$this->first_node]->executeRaw(func_get_args());
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int|string, int>
     */
    public function memoryUsage(array $keys): array {
        return $this->existingSizes($this->pipelineKeys($keys));
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<string, mixed>
     */
    public function pipelineKeys(array $keys, bool $access = false): array {
        $script_sha = $this->keyInfoSha(function (string $script): mixed {
            $sha = null;

            foreach ($this->nodes as $node) {
                $sha = $node->script('load', $script);
            }

            return $sha;
        });

        if ($script_sha === null) {
            return [];
        }

        $results = $this->pipeline(static function ($pipe) use ($keys, $script_sha, $access): void {
            foreach ($keys as $key) {
                $pipe->evalsha($script_sha, 1, $key, $access ? 'access' : '');
            }
        });

        if (!is_array($results)) {
            return [];
        }

        $data = [];

        foreach (array_values($keys) as $i => $key) {
            $result = $results[$i] ?? null;

            if (is_array($result) && count($result) >= 3) {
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
        }

        return $data;
    }

    /**
     * @throws Throwable
     */
    public function size(string $key): int {
        $command = new RawCommand('MEMORY', ['USAGE', $key]);
        $command->setSlot((new RedisStrategy())->getSlotByKey($key));
        $size = $this->executeCommand($command);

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
        foreach ($this->nodes as $node) {
            $node->flushdb();
        }

        return true;
    }

    public function databaseSize(): int {
        $total = 0;

        foreach ($this->nodes as $node) {
            try {
                $total += $node->dbsize();
            } catch (Exception) {
                continue;
            }
        }

        return $total;
    }

    /**
     * @return array<string, mixed>|true
     *
     * @throws InvalidArgumentException
     */
    public function execConfig(string $operation, mixed ...$args): array|true {
        switch (strtoupper($operation)) {
            case 'GET':
                if ($args === []) {
                    throw new InvalidArgumentException('CONFIG GET requires a parameter name.');
                }

                $result = $this->nodes[$this->first_node]->executeRaw(['CONFIG', 'GET', $args[0]]);

                return isset($result[0], $result[1]) ? [$result[0] => $result[1]] : [];
            case 'SET':
                if (count($args) < 2) {
                    throw new InvalidArgumentException('CONFIG SET requires a parameter name and a value.');
                }

                foreach ($this->nodes as $node) {
                    $node->executeRaw(['CONFIG', 'SET', $args[0], $args[1]]);
                }

                return true;
            case 'REWRITE':
            case 'RESETSTAT':
                foreach ($this->nodes as $node) {
                    $node->executeRaw(['CONFIG', strtoupper($operation)]);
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
                $logs = $node->executeRaw(['SLOWLOG', 'GET', (string) $count]);
            } catch (Exception) {
                continue;
            }

            if (is_array($logs) && $logs !== []) {
                array_push($all_logs, ...$logs);
            }
        }

        usort($all_logs, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        return $all_logs;
    }

    public function resetSlowlog(): bool {
        foreach ($this->nodes as $node) {
            $node->slowlog('RESET');
        }

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function latencyLatest(): array {
        $events = [];

        foreach ($this->nodes as $i => $node) {
            try {
                $node_events = $this->parseLatencyLatest($node->executeRaw(['LATENCY', 'LATEST']), (string) $this->server['nodes'][$i]);
            } catch (Exception) {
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

        foreach ($this->nodes as $i => $node) {
            try {
                $node_samples = $this->parseLatencyHistory(
                    $node->executeRaw(['LATENCY', 'HISTORY', $event]),
                    (string) $this->server['nodes'][$i]
                );
            } catch (Exception) {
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
            $node->executeRaw(['LATENCY', 'RESET']);
        }

        return true;
    }

    public function latencyDoctor(): string {
        return $this->perNodeReply(['LATENCY', 'DOCTOR']);
    }

    public function memoryDoctor(): string {
        return $this->perNodeReply(['MEMORY', 'DOCTOR']);
    }

    /**
     * @param array<int, string> $command
     */
    private function perNodeReply(array $command): string {
        $replies = [];

        foreach ($this->nodes as $i => $node) {
            try {
                $replies[] = $this->server['nodes'][$i].': '.trim((string) $node->executeRaw($command));
            } catch (Exception) {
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
            $this->nodes[$this->first_node]->executeCommand(RawCommand::create(...$command));

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    public function commandExists(string $command): ?bool {
        $info = $this->nodes[$this->first_node]->executeRaw(['COMMAND', 'INFO', $command]);

        return $this->commandFound($info);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getClients(): array {
        $clients = [];

        foreach ($this->nodes as $i => $node) {
            try {
                $self_id = $node->executeRaw(['CLIENT', 'ID']);
                $node_clients = $this->parseClientList(
                    (string) $node->executeRaw(['CLIENT', 'LIST']),
                    is_numeric($self_id) ? (string) $self_id : null,
                    (string) $this->server['nodes'][$i] // the clients are built from this list, in this order
                );
            } catch (Exception) {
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
            $killed = (int) $node->executeRaw(['CLIENT', 'KILL', 'ID', $id]) > 0 || $killed;
        }

        return $killed;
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
        return (string) $this->keyCommand('jsonget', $key, [$key]);
    }

    /**
     * @throws Exception
     */
    public function jsonSet(string $key, mixed $path): bool {
        return (string) $this->keyCommand('jsonset', $key, [$key, '$', $path]) === 'OK';
    }

    /**
     * @throws Exception
     */
    public function copyKey(string $key, string $target): bool {
        return (int) $this->keyCommand('copy', $key, [$key, $target]) === 1;
    }

    /**
     * @throws Exception
     */
    public function renameNx(string $key, string $target): bool {
        return (int) $this->keyCommand('renamenx', $key, [$key, $target]) === 1;
    }

    /**
     * For the commands Predis cannot route (JSON.*, RENAMENX, COPY), the slot is set on the command from the key.
     *
     * @param array<int, mixed> $arguments
     *
     * @throws Exception
     */
    private function keyCommand(string $id, string $key, array $arguments): mixed {
        $command = $this->createCommand($id, $arguments);
        $command->setSlot((new RedisStrategy())->getSlotByKey($key));

        try {
            return $this->executeCommand($command);
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    protected function moduleList(): mixed {
        return $this->nodes[$this->first_node]->executeRaw(['MODULE', 'LIST']);
    }

    /**
     * @return array{channels: array<string, int>, patterns: int}
     */
    public function pubSubStats(string $pattern = '*'): array {
        $channels = [];
        $patterns = 0;

        foreach ($this->nodes as $node) {
            try {
                $node_channels = $node->executeRaw(['PUBSUB', 'CHANNELS', $pattern]);

                if (is_array($node_channels) && $node_channels !== []) {
                    $numsub = $node->executeRaw(array_merge(['PUBSUB', 'NUMSUB'], $node_channels));

                    foreach ($this->parseNumSubReply(is_array($numsub) ? $numsub : []) as $channel => $subscribers) {
                        $channels[$channel] = ($channels[$channel] ?? 0) + $subscribers;
                    }
                }

                $numpat = $node->executeRaw(['PUBSUB', 'NUMPAT']);
                $patterns += is_numeric($numpat) ? (int) $numpat : 0;
            } catch (Exception) {
                continue;
            }
        }

        return ['channels' => $channels, 'patterns' => $patterns];
    }

    public function publishMessage(string $channel, string $message): int {
        return (int) $this->nodes[$this->first_node]->executeRaw(['PUBLISH', $channel, $message]);
    }

    /**
     * Messages are broadcast to all cluster nodes, so subscribing to a single node is enough.
     *
     * @return array<int, array{channel: string, message: string, time: int}>
     */
    public function captureMessages(string $pattern, int $seconds, int $limit): array {
        [$host, $port] = explode(':', (string) $this->server['nodes'][$this->first_node]) + [1 => '6379'];

        $server = ['host' => $host, 'port' => (int) $port];

        foreach (['username', 'password', 'scheme', 'ssl'] as $key) {
            if (isset($this->server[$key])) {
                $server[$key] = $this->server[$key];
            }
        }

        return (new Predis($server))->captureMessages($pattern, $seconds, $limit);
    }

    /**
     * Predis does not know the key of every command, the server answers with its slot.
     *
     * @throws Throwable
     */
    private function firstNodeCommand(CommandInterface $command): mixed {
        try {
            return $this->nodes[$this->first_node]->executeCommand($command);
        } catch (ServerException $e) {
            if (preg_match('/^MOVED (\d+) /', $e->getMessage(), $moved) !== 1) {
                throw $e;
            }

            $command->setSlot((int) $moved[1]);

            return $this->executeCommand($command);
        }
    }

    /**
     * @param array<int, string> $args
     *
     * @throws Throwable
     */
    public function consoleCommand(array $args): mixed {
        $command = RawCommand::create(...$args);

        try {
            $reply = $this->executeCommand($command);
        } catch (NotSupportedException) {
            $reply = $this->firstNodeCommand($command);
        }

        return $reply instanceof Status ? $reply->getPayload() : $reply;
    }
}
