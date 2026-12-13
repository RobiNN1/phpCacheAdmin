<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\APCu;

use RobiNN\Pca\Csrf;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Dashboards\DashboardInterface;
use RobiNN\Pca\Dashboards\RemoteServersTrait;
use RobiNN\Pca\Dashboards\TabsTrait;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\KeyNamespaces;
use RobiNN\Pca\Template;

class APCuDashboard implements DashboardInterface {
    use APCuTrait;
    use TabsTrait;
    use RemoteServersTrait;

    public function __construct(private readonly Template $template) {
        $this->initServers(extension_loaded('apcu'));
    }

    public static function check(): bool {
        return extension_loaded('apcu') || self::remoteServers() !== [];
    }

    /**
     * @return array<string, array<int, string>|string>
     */
    public function dashboardInfo(): array {
        return [
            'key'    => 'apcu',
            'title'  => 'APCu',
            'colors' => [
                50  => '#eff6ff',
                100 => '#dbeafe',
                200 => '#bfdbfe',
                300 => '#93c5fd',
                400 => '#60a5fa',
                500 => '#3b82f6',
                600 => '#2563eb',
                700 => '#1d4ed8',
                800 => '#1e40af',
                900 => '#1e3a8a',
                950 => '#172554',
            ],
        ];
    }

    public function ajax(): string {
        // The namespaces go before the key view, ajax() also gets the view=namespaces of the page URL.
        return Helpers::ajaxRoute([
            'panels'          => function (): string {
                try {
                    $this->loadRemote('apcu');
                } catch (DashboardException $e) {
                    return Helpers::getPanelsJson(['error' => $e->getMessage()]);
                }

                return Helpers::getPanelsJson($this->getPanelsData());
            },
            'namespaces'      => function (): string {
                $prefix = (string) Http::get('namespaces', '', true);

                try {
                    $this->loadRemote('apcu', ['keys'], $this->namespaceRemoteParams($prefix));
                } catch (DashboardException $e) {
                    return KeyNamespaces::error($e->getMessage());
                }

                return KeyNamespaces::json($this->namespaceStep($prefix, KeyNamespaces::keysLimit()));
            },
            'deletenamespace' => fn (): string => $this->isRemote()
                ? KeyNamespaces::error('A remote server can only be monitored.')
                : KeyNamespaces::delete($this->deleteNamespaceStep(...)),
            // pca-remote.php never returns the values.
            'view,key'        => fn (): string => $this->localOnly($this->viewKey(...)),
            'deleteall'       => fn (): string => $this->localOnly(fn (): string => Csrf::protect(
                static fn (): string => apcu_clear_cache() ? Helpers::alert('Cache has been cleaned.', 'success') : ''
            )),
            'delete'          => fn (): string => $this->localOnly(fn (): string => Csrf::protect(
                static fn (): string => Helpers::deleteKey(static fn (string $key): bool => apcu_delete($key))
            )),
        ]);
    }

    public function dashboard(): string {
        $this->serversGlobals();

        try {
            $this->loadRemote('apcu', $this->keysFlag());
        } catch (DashboardException $e) {
            return $this->errorAlert($e);
        }

        $this->template->addGlobal('ajax_panels', true);
        $this->template->addGlobal('side', Helpers::panels($this->getPanelsData()));

        $tabs = $this->template->render('components/tabs', ['links' => $this->tabs, 'main' => true, 'active' => $this->currentTab()]);

        if ($this->isRemote()) {
            return $tabs.$this->mainDashboard(); // pca-remote.php never returns the values, so there is no key view or form.
        }

        if (isset($_GET['view'], $_GET['key'])) {
            return $tabs.$this->viewKey();
        }

        if (isset($_GET['form'])) {
            return $tabs.$this->form();
        }

        return $tabs.$this->mainDashboard();
    }
}
