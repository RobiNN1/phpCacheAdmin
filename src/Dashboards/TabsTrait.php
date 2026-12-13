<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards;

use RobiNN\Pca\Config;
use RobiNN\Pca\Http;

/**
 * Main tabs of a dashboard, the class defines them in $tabs.
 */
trait TabsTrait {
    /**
     * @return array<string, string>
     */
    public function getTabs(): array {
        return $this->tabs;
    }

    /**
     * The tab from the URL, else the one set in 'defaulttabs', else the first one.
     */
    public function currentTab(): string {
        $tab = Http::get('tab', '');

        if (array_key_exists($tab, $this->tabs)) {
            return $tab;
        }

        $default = Config::get('defaulttabs.'.$this->dashboardInfo()['key'], '');

        return is_string($default) && array_key_exists($default, $this->tabs) ? $default : (string) array_key_first($this->tabs);
    }

    private function renderTabs(): string {
        return $this->template->render('components/tabs', ['links' => $this->tabs, 'main' => true, 'active' => $this->currentTab()]);
    }

    /**
     * @param array<string, mixed> $tab_data Data for dashboards/{key}/{tab}.twig, or ['data' => ..., 'tpl' => ...] for another template.
     */
    public function renderTab(array $tab_data): string {
        $data = $tab_data['data'] ?? $tab_data;

        if (isset($data['tab_error'])) {
            return htmlspecialchars((string) $data['tab_error']);
        }

        return $this->template->render($tab_data['tpl'] ?? 'dashboards/'.$this->dashboardInfo()['key'].'/'.$this->currentTab(), $data);
    }
}
