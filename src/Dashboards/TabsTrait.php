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
    private function currentTab(): string {
        $tab = Http::get('tab', '');

        if (array_key_exists($tab, $this->tabs)) {
            return $tab;
        }

        $default = Config::get('defaulttabs.'.$this->dashboardInfo()['key'], '');

        return is_string($default) && array_key_exists($default, $this->tabs) ? $default : (string) array_key_first($this->tabs);
    }
}
