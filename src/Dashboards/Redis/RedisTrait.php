<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use PDO;
use RobiNN\Pca\Config;
use RobiNN\Pca\Csrf;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\KeyNamespaces;
use RobiNN\Pca\Paginator;

trait RedisTrait {
    use RedisTypes;
    use RedisPanels;
    use RedisHealth;
    use RedisAnalysis;
    use RedisHotKeys;
    use RedisCommands;
    use RedisLatency;
    use RedisClients;
    use RedisKeyView;
    use RedisCollections;
    use RedisKeysList;
    use RedisStreamGroups;
    use RedisVectorSet;
    use RedisProfiler;
    use RedisPubSub;
    use RedisConsole;

    /**
     * @var array<string, string>
     */
    private array $tabs = [
        'keys'     => 'Keys',
        'analysis' => 'Analysis',
        'hotkeys'  => 'Hot keys',
        'commands' => 'Commands',
        'slowlog'  => 'Slow Log',
        'latency'  => 'Latency',
        'metrics'  => 'Metrics',
        'clients'  => 'Clients',
        'pubsub'   => 'Pub/Sub',
        'profiler' => 'Profiler',
        'console'  => 'Console',
        'moreinfo' => 'More info',
    ];

    /**
     * @throws Exception
     */
    private function deleteAllKeys(): string {
        if ($this->redis->flushDatabase()) {
            return Helpers::alert('All keys from the current database have been removed.', 'success');
        }

        return Helpers::alert('An error occurred while deleting all keys.', 'error');
    }

    /**
     * @return array<string, mixed>
     */
    private function moreinfoTab(): array {
        try {
            $info = $this->redis->getInfo();

            foreach ($this->redis->getModules() as $module) {
                $info['modules'][$module['name']] = $module['ver'];
            }

            if (extension_loaded('redis')) {
                $info += Helpers::getExtIniInfo('redis');
            }

            return ['array' => Helpers::convertTypesToString($info)] + $this->detectedFeatures($info);
        } catch (Exception $e) {
            return ['tab_error' => $e->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $info
     *
     * @return array{version: string, features: array<int, array{label: string, available: bool, note: string}>}
     *
     * @throws Exception
     */
    private function detectedFeatures(array $info): array {
        $version = $this->fieldValues($info['server'] ?? [], 'redis_version')[0] ?? '';

        try {
            $threshold = $this->isCommandSupported('CONFIG') ? $this->latencyThreshold() : null;
        } catch (Exception) {
            $threshold = null; // e.g. no @admin permission
        }

        return [
            'version'  => $version,
            'features' => $this->serverFeatures([
                'version'           => $version,
                'policy'            => $this->fieldValues($info['memory'] ?? [], 'maxmemory_policy')[0] ?? '',
                'keys'              => $this->isCommandSupported('KEYS'),
                'memory'            => $this->isCommandSupported('MEMORY'),
                'hash_ttl'          => $this->supportsHashFieldTtl(),
                'latency_threshold' => $threshold,
                'json'              => $this->redis->checkModule('ReJSON'),
                'vectorset'         => $this->redis->checkModule('vectorset'),
                'dragonfly'         => $this->isDragonfly(),
            ]),
        ];
    }

    /**
     * What the dashboard can do with this server, like the detected features of the Go memcached-manager.
     *
     * @param array{version: string, policy: string, keys: bool, memory: bool, hash_ttl: bool, latency_threshold: int|null, json: bool, vectorset: bool, dragonfly?: bool} $server
     *
     * @return array<int, array{label: string, available: bool, note: string}>
     */
    public function serverFeatures(array $server): array {
        $since = static fn (string $minimum): bool => version_compare($server['version'], $minimum, '>=');
        $lfu = str_contains($server['policy'], 'lfu');
        $threshold = $server['latency_threshold'];
        $dragonfly = $server['dragonfly'] ?? false;
        $feature = static fn (string $label, bool $available, string $yes, string $no): array => ['label' => $label, 'available' => $available, 'note' => $available ? $yes : $no];

        return [
            $feature('Browsing without touching', $since('7.2') && !$dragonfly, 'CLIENT NO-TOUCH, viewing keys keeps their LRU/LFU and idle time', $dragonfly ? 'viewing a key counts as using it, Dragonfly has no CLIENT NO-TOUCH' : 'viewing a key counts as using it, needs 7.2'),
            $feature('KEYS', $server['keys'], 'small databases are listed at once', 'disabled, the key list always uses SCAN'),
            $feature('Type filter in SCAN', $since('6.0'), 'SCAN TYPE, Redis skips the other types', 'filtered after the scan, needs 6.0'),
            $feature('Key sizes', $server['memory'], 'MEMORY USAGE, in the key list, namespaces and Analysis', 'MEMORY is disabled or needs 4.0'),
            $feature('Hot keys by use', $lfu, 'OBJECT FREQ under '.$server['policy'], $dragonfly ? 'Dragonfly has no OBJECT' : 'ranked by idle time, an LFU maxmemory-policy counts the accesses'),
            $feature('Hash field TTL', $server['hash_ttl'], 'HTTL, per field in the key view', 'needs Redis 7.4, and Predis or phpredis 6.3'),
            $feature('Latency percentiles', $since('7.0') && !$dragonfly, 'INFO latencystats in the Latency tab', $dragonfly ? 'Dragonfly tracks only the averages' : 'needs 7.0'),
            $feature('Latency monitor', $threshold !== null && $threshold > 0, 'events over '.$threshold.' ms', match (true) {
                $dragonfly => 'Dragonfly has no latency monitor',
                $threshold === null => 'CONFIG is not allowed',
                default => 'off, set the threshold in the Latency tab',
            }),
            $feature('JSON', $server['json'], 'JSON keys, the RedisJSON module', 'the RedisJSON module is not loaded'),
            $feature('Vector sets', $server['vectorset'], 'vector set keys', 'needs 8.0'),
        ];
    }

    /**
     * @return array<int, string>
     *
     * @throws Exception
     */
    public function getDatabases(): array {
        $databases = [];

        if (isset($this->servers[$this->current_server]['databases'])) {
            $db_count = (int) $this->servers[$this->current_server]['databases'];
        } else {
            // Only Valkey 9 and newer can have more databases in a cluster.
            [$option, $default] = $this->is_cluster ? ['cluster-databases', 1] : ['databases', 16];
            $config = (array) $this->redis->execConfig('GET', $option);
            $db_count = (int) ($config[$option] ?? $default);
        }

        $keyspace = $this->redis->parseSectionData('keyspace');

        for ($d = 0; $d < $db_count; $d++) {
            $label = 'Database '.$d;

            if (isset($keyspace['db'.$d]['keys'])) {
                $count = (int) $keyspace['db'.$d]['keys'];
                $label .= ' ('.Format::number($count).' keys)';
            }

            $databases[$d] = $label;
        }

        return $databases;
    }

    private function dbSelect(): string {
        try {
            $options = $this->getDatabases();

            if ($this->is_cluster && count($options) < 2) {
                return '';
            }

            $databases = $this->template->render('components/select', [
                'id'         => 'db_select',
                'options'    => $options,
                'selected'   => Http::get('db', $this->servers[$this->current_server]['database'] ?? 0),
                'aria_label' => 'Database',
            ]);
        } catch (DashboardException|Exception) {
            $databases = '';
        }

        return $databases;
    }

    /**
     * "Delete all" flushes only the selected database.
     */
    private function deleteScope(): string {
        return 'database '.Http::get('db', (int) ($this->servers[$this->current_server]['database'] ?? 0));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function keysTab(): array {
        if (isset($_POST['submit_import_key'])) {
            if (Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::import(
                    function (string $key): bool {
                        $exists = $this->redis->exists($key);

                        return is_int($exists) && $exists > 0;
                    },
                    function (string $key, string $value, int $ttl): bool {
                        if ($value === '' || strlen($value) % 2 !== 0 || !ctype_xdigit($value)) {
                            return false;
                        }

                        // The export stores TTL in seconds, RESTORE expects milliseconds.
                        return $this->redis->restoreKeys($key, $ttl > 0 ? $ttl * 1000 : 0, (string) hex2bin($value));
                    }
                );
            } else {
                echo Helpers::alert('Invalid CSRF token.', 'error');
            }
        }

        Helpers::importResultAlert();

        if (isset($_POST['delete_matching'])) {
            if (Csrf::validateToken(Http::post('csrf_token', ''))) {
                $this->deleteMatchingKeys();
            } else {
                Helpers::alert('Invalid CSRF token.', 'error');
            }
        }

        if (KeyNamespaces::shown()) {
            $filters = $this->keyFilters();
            $all_keys = $this->redis->databaseSize();
            $this->template->addGlobal('search_value', $filters->values['s']);
            KeyNamespaces::alertInvalidSearch($filters);

            return [
                'keys'            => [],
                'all_keys'        => $all_keys,
                'delete_scope'    => $this->deleteScope(),
                'paginator'       => '',
                'key_filters'     => $filters->view(null, ['minsize' => 'Memory (bytes)']),
                'namespace_total' => $filters->narrowed() ? null : $all_keys, // the progress of reading the top level
            ];
        }

        $keys = Helpers::sortBeforePaginate($this->getAllKeys(isset($_GET['export_btn'])), ['link_title' => true]);

        if ($this->filter_error !== null) {
            Helpers::alert($this->filter_error, 'error');
        }

        if (isset($_GET['export_btn'])) {
            Helpers::export($this->keysToExport($keys), 'redis_backup', static fn (string $key, array $item): string => bin2hex($item['dump']));
        }

        $filters = $this->keyFilters();
        $paginator = new Paginator($keys, [['pp', 'view', ...$filters->params()], ['p' => '']]);
        $paginated_keys = $paginator->getPaginated();

        if (Http::get('view', Config::get('listview', 'table')) === 'tree') {
            $keys_to_display = $this->keysTreeView($paginated_keys);
        } else {
            $keys_to_display = $this->keysTableView($paginated_keys);
        }

        return [
            'keys'         => $keys_to_display,
            'all_keys'     => $this->redis->databaseSize(),
            'delete_scope' => $this->deleteScope(),
            'paginator'    => $paginator->render(),
            'view_key'     => Http::queryString(['s'], ['view' => 'key', 'key' => '__key__']),
            'key_filters'  => $filters->view(count($keys), ['minsize' => 'Memory (bytes)'], partial: $this->scan_partial),
        ];
    }

    /**
     * With their TTL and DUMP, read in batches.
     *
     * @param array<int, string> $keys
     *
     * @return iterable<int, array<string, mixed>>
     *
     * @throws Exception
     */
    private function keysToExport(array $keys): iterable {
        foreach (array_chunk($keys, 1000) as $chunk) {
            foreach (Helpers::exportBatches($this->keysTableView($chunk)) as $batch) {
                $dumps = $this->redis->dumpKeys(array_column($batch, 'key'));

                foreach ($batch as $item) {
                    if (isset($dumps[$item['key']])) {
                        yield ['dump' => $dumps[$item['key']]] + $item;
                    }
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function slowlogTab(): array {
        if (!$this->isCommandSupported('SLOWLOG')) {
            return ['tab_error' => 'The SLOWLOG command is not available on your server, or the user is not allowed to run it.'];
        }

        if (isset($_POST['resetlog'])) {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::alert('Invalid CSRF token.', 'error');
            } else {
                $this->redis->resetSlowlog();
                Http::redirect(['tab']);
            }
        }

        if (isset($_POST['save'])) {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::alert('Invalid CSRF token.', 'error');
            } else {
                $this->redis->execConfig('SET', 'slowlog-max-len', Http::post('slowlog_max_items', '50'));
                $this->redis->execConfig('SET', 'slowlog-log-slower-than', Http::post('slowlog_slower_than', '1000'));
                Http::redirect(['tab']);
            }
        }

        // The defaults of Redis when CONFIG is disabled.
        $slowlog_max_items = $this->configValue('slowlog-max-len') ?? 128;
        $slowlog_items = $this->redis->getSlowlog($slowlog_max_items);
        $slowlog_slower_than = $this->configValue('slowlog-log-slower-than') ?? 10000;

        return [
            'slowlog' => [
                'items'       => $slowlog_items ?? [],
                'max_items'   => $slowlog_max_items,
                'slower_than' => $slowlog_slower_than,
                'has_config'  => $this->configValue('slowlog-max-len') !== null,
            ],
        ];
    }

    /**
     * A numeric directive from CONFIG GET, null when the command is disabled, as it is on many managed servers.
     */
    private function configValue(string $directive): ?int {
        try {
            $config = $this->redis->execConfig('GET', $directive);
        } catch (Exception) {
            return null;
        }

        // Dragonfly returns the names with underscores.
        $value = is_array($config) ? $config[$directive] ?? $config[str_replace('-', '_', $directive)] ?? null : null;

        return is_numeric($value) ? (int) $value : null;
    }

    private function isDragonfly(): bool {
        try {
            return isset($this->redis->getInfo('server')['dragonfly_version']);
        } catch (Exception) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function metricsTab(): array {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            return ['tab_error' => 'Metrics are disabled because the PDO SQLite driver is not available. Install the sqlite3 extension for PHP.'];
        }

        try {
            // Counters are added up over the nodes of a cluster, the rest stays per node.
            $health = $this->getHealthChecks($this->redis->getInfo(null, [
                'keyspace_hits', 'keyspace_misses', 'evicted_keys', 'rejected_connections', 'blocked_clients',
            ]));
        } catch (Exception) {
            $health = [];
        }

        return ['health' => $health];
    }

    /**
     * @throws Exception
     */
    private function mainDashboard(): string {
        return Helpers::route([
            'view,key' => $this->viewKey(...),
            'form'     => $this->form(...),
        ], fn (): string => $this->renderTab(match ($this->currentTab()) {
            'keys' => $this->keysTab(),
            'analysis' => $this->analysisTab(),
            'hotkeys' => $this->hotkeysTab(),
            'commands' => $this->commandsTab(),
            'slowlog' => $this->slowlogTab(),
            'latency' => $this->latencyTab(),
            'metrics' => $this->metricsTab(),
            'clients' => $this->clientsTab(),
            'profiler' => $this->profilerTab(),
            'moreinfo' => $this->moreinfoTab(),
            default => [],
        }));
    }
}
