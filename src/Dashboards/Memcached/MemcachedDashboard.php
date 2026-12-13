<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Memcached;

use RobiNN\Pca\Config;
use RobiNN\Pca\Csrf;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Dashboards\DashboardInterface;
use RobiNN\Pca\Dashboards\TabsTrait;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\KeyNamespaces;
use RobiNN\Pca\ReadonlyMode;
use RobiNN\Pca\Template;

class MemcachedDashboard implements DashboardInterface {
    use MemcachedTrait;
    use TabsTrait;

    /**
     * @var array<int, array<string, int|string>>
     */
    private array $servers;

    private int $current_server;

    public PHPMem $memcached;

    public function __construct(private readonly Template $template) {
        $this->servers = Config::get('memcached', []);

        $server = Http::get('server', 0);
        $this->current_server = array_key_exists($server, $this->servers) ? $server : 0;

        if (ReadonlyMode::enabled($this->servers[$this->current_server] ?? null) || !$this->consoleEnabled()) {
            unset($this->tabs['console']);
        }
    }

    public static function check(): bool {
        return class_exists(PHPMem::class);
    }

    /**
     * @return array<string, string|array<int, string>>
     */
    public function dashboardInfo(): array {
        return [
            'key'    => 'memcached',
            'title'  => 'Memcached',
            'colors' => [
                50  => '#f2fbf9',
                100 => '#d4f3ec',
                200 => '#a9e6db',
                300 => '#75d3c5',
                400 => '#49b8ab',
                500 => '#2b8e84',
                600 => '#247d76',
                700 => '#206560',
                800 => '#1e514e',
                900 => '#1d4441',
                950 => '#0b2827',
            ],
        ];
    }

    /**
     * Connect to the server.
     *
     * @param array<string, int|string> $server
     *
     * @throws DashboardException
     */
    public function connect(array $server): PHPMem {
        $server['port'] ??= 11211;

        if (class_exists(PHPMem::class)) {
            $memcached = new PHPMem($server);
        } else {
            throw new DashboardException('PHPMem client is not installed.');
        }

        if (!$memcached->isConnected()) {
            $connection = $server['path'] ?? $server['host'].':'.$server['port'];
            throw new DashboardException(sprintf('Failed to connect to Memcached server %s.', $connection));
        }

        return $memcached;
    }

    public function ajax(): string {
        try {
            $this->memcached = $this->connect($this->servers[$this->current_server]);

            if (isset($_GET['panels'])) {
                return Helpers::getPanelsJson($this->getPanelsData());
            }

            if (isset($_GET['metrics'])) {
                return (new MemcachedMetrics($this->memcached, $this->servers, $this->current_server))->collectAndRespond();
            }

            if (isset($_GET['commands'])) {
                return $this->template->render('dashboards/memcached/commands_table', $this->commandsStatsTab());
            }

            if (isset($_GET['watcher'])) {
                return $this->watcherAjax();
            }

            if (isset($_GET['console'])) {
                return $this->consoleAjax();
            }

            if (isset($_GET['view'], $_GET['key'])) {
                return $this->viewKey();
            }

            if (isset($_GET['namespaces'])) {
                $keys_limit = min(KeyNamespaces::KEYS_LIMIT, max(0, Http::get('nskeys', KeyNamespaces::KEYS_LIMIT)));

                return KeyNamespaces::json($this->namespaceStep((string) Http::get('namespaces', '', true), $keys_limit));
            }

            if (isset($_GET['deletenamespace'])) {
                return KeyNamespaces::delete(fn (string $namespace): array => $this->deleteNamespaceStep($namespace));
            }

            if (isset($_GET['deleteall'])) {
                if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                    return Helpers::alert('Invalid CSRF token.', 'error');
                }

                return $this->deleteAllKeys();
            }

            if (isset($_GET['delete'])) {
                if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                    return Helpers::alert('Invalid CSRF token.', 'error');
                }

                return Helpers::deleteKey(fn (string $key): bool => $this->memcached->delete($key));
            }
        } catch (DashboardException|MemcachedException $e) {
            if (isset($_GET['namespaces']) || isset($_GET['deletenamespace'])) {
                return KeyNamespaces::error($e->getMessage());
            }

            if (isset($_GET['panels']) || isset($_GET['metrics'])) {
                if (!headers_sent()) {
                    header('Content-Type: application/json');
                }

                return Helpers::ajaxJson(['error' => $e->getMessage()]);
            }

            return Helpers::alert($e->getMessage(), 'error');
        }

        return '';
    }

    public function dashboard(): string {
        if ($this->servers === []) {
            return 'No servers';
        }

        $this->template->addGlobal('servers', Helpers::serverSelector($this->servers, $this->current_server));

        try {
            $this->memcached = $this->connect($this->servers[$this->current_server]);
            $this->template->addGlobal('ajax_panels', true);
            $this->template->addGlobal('side', Helpers::panels($this->getPanelsData()));

            $tabs = $this->template->render('components/tabs', ['links' => $this->tabs, 'main' => true, 'active' => $this->currentTab()]);

            if (isset($_GET['view'], $_GET['key'])) {
                return $tabs.$this->viewKey();
            }

            if (isset($_GET['form'])) {
                return $tabs.$this->form();
            }

            return $tabs.$this->mainDashboard();
        } catch (DashboardException|MemcachedException $e) {
            return $this->template->render('components/alert', ['message' => htmlspecialchars($e->getMessage()), 'alert_color' => 'error', 'inline' => true]);
        }
    }
}
