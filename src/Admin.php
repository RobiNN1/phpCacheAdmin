<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use RobiNN\Pca\Dashboards\DashboardInterface;

class Admin {
    public const VERSION = '2.8.2';

    private readonly Template $template;

    /**
     * @var array<string, DashboardInterface>
     */
    private array $dashboards = [];

    public function __construct() {
        $this->template = new Template();

        foreach (Config::get('dashboards', []) as $class) {
            if (is_subclass_of($class, DashboardInterface::class) && $class::check()) {
                $dashboard = new $class($this->template);
                $info = $dashboard->dashboardInfo();
                $this->dashboards[$info['key']] = $dashboard;
            }
        }
    }

    private function getDashboard(string $dashboard): DashboardInterface {
        return $this->dashboards[$dashboard];
    }

    private function currentDashboard(): string {
        $current = Http::get('dashboard', '');

        return array_key_exists($current, $this->dashboards) ? $current : array_key_first($this->dashboards);
    }

    /**
     * The selected server of a dashboard with a server list, e.g. 'redis' or 'memcached'.
     *
     * @return array<string, mixed>|null
     */
    private function currentServer(string $dashboard): ?array {
        $servers = Config::get($dashboard, []);

        // The same choice as in the dashboards, the keys can have gaps (PCA_REDIS_2_HOST).
        $server = is_array($servers) ? $servers[Http::get('server', 0)] ?? $servers[0] ?? null : null;

        return is_array($server) ? $server : null;
    }

    public function render(): string {
        Http::securityHeaders();

        if ($this->dashboards === []) {
            return 'No dashboards are available. Enable at least one dashboard in the configuration ("dashboards" option).';
        }

        $nav = array_map(static fn (DashboardInterface $d_dashboard): array => $d_dashboard->dashboardInfo(), $this->dashboards);

        $current = $this->currentDashboard();
        $dashboard = $this->getDashboard($current);
        $info = $dashboard->dashboardInfo();

        $this->template->addGlobal('current', $current);

        $applies = (bool) ($info['readonly'] ?? true);
        $server = $this->currentServer($current);
        $this->template->addGlobal('readonly', ReadonlyMode::blocks($applies, $server));
        $this->template->addGlobal('server_readonly', $applies && ($server['readonly'] ?? false));
        $this->template->addGlobal('server_color', Helpers::serverColor($server['color'] ?? null) ?? '');
        $this->template->addGlobal('server_name', (string) ($server['name'] ?? $server['host'] ?? $info['title']));
        $this->template->addGlobal('title_server', (string) ($server['name'] ?? $server['host'] ?? ''));

        if (($blocked = ReadonlyMode::guard($applies, $server)) !== null) {
            return $blocked;
        }

        AuditLog::record($current, $server);

        if (isset($_GET['ajax'])) {
            if (isset($_GET['authsetup'])) { // Not a dashboard action, the notice is a part of the layout.
                return AuthSetup::handle();
            }

            if (isset($_GET['settings']) && Settings::isEnabled()) {
                return Settings::handle($this->dashboards);
            }

            return $dashboard->ajax();
        }

        $colors = '';

        if (isset($info['colors'])) {
            foreach ((array) $info['colors'] as $key => $color) {
                $colors .= '--color-primary-'.$key.':'.$color.';';
            }
        }

        return $this->template->render('layout', [
            'colors'       => $colors,
            'site_title'   => $info['title'],
            'nav'          => $nav,
            'logout_url'   => Auth::isEnabled() ? Http::queryString() : null,
            'logout_user'  => Auth::user(),
            'auth_warning' => Auth::showWarning(),
            'auth_setup'   => AuthSetup::isAllowed(),
            'settings'     => Settings::isEnabled() ? Settings::view($this->dashboards) : null,
            'version'      => self::VERSION,
            'repo'         => 'https://github.com/RobiNN1/phpCacheAdmin',
            'dashboard'    => $dashboard->dashboard(),
        ]);
    }
}
