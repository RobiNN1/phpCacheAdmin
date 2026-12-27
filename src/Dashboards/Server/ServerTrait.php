<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Server;

use RobiNN\Pca\Format;
use RobiNN\Pca\Http;

trait ServerTrait {
    use ServerResources;

    /**
     * @return array<string, mixed>
     */
    private function serverData(): array {
        $tiles = $this->resourceTiles();
        $memory_limit = Format::iniSizeToBytes((string) ini_get('memory_limit'));
        $memory_used = memory_get_usage(true);

        $tiles[] = $memory_limit > 0
            ? ['note' => 'of the '.Format::bytes($memory_limit, 0).' limit, PHP peak memory '.Format::bytes(memory_get_peak_usage(true))] + $this->usageTile('PHP memory usage', $memory_used, $memory_limit)
            : ['label' => 'PHP memory usage', 'value' => Format::bytes($memory_used), 'note' => 'no limit, PHP peak memory '.Format::bytes(memory_get_peak_usage(true)), 'percent' => null];

        $disabled = array_filter(array_map(trim(...), explode(',', (string) ini_get('disable_functions'))));

        return [
            'resources'  => $tiles,
            'php'        => [
                'PHP Version'         => PHP_VERSION,
                'Server API'          => PHP_SAPI,
                'Max execution time'  => ini_get('max_execution_time').'s',
                'Upload max filesize' => (string) ini_get('upload_max_filesize'),
                'Post max size'       => (string) ini_get('post_max_size'),
                'Default timezone'    => date_default_timezone_get(),
            ],
            'server'     => [
                'OS'         => PHP_OS.' ('.php_uname('m').')',
                'Host'       => php_uname('n'),
                'Web Server' => Http::server('SERVER_SOFTWARE', 'N/A'),
            ],
            'ini_file'   => php_ini_loaded_file() ?: 'None',
            'disabled'   => array_values($disabled),
            'extensions' => get_loaded_extensions(),
        ];
    }

    private function phpInfo(): string {
        ob_start();
        phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES);

        $phpinfo = preg_replace('%^.*<body>(.*)</body>.*$%ms', '$1', ob_get_clean());

        // Sections of mod_php with SetEnv passwords and the session cookie.
        $phpinfo = preg_replace('~<h2>(?:Apache Environment|HTTP Headers Information)</h2>\s*<table>.*?</table>~s', '', $phpinfo);

        return '<div id="phpinfo">'.$phpinfo.'</div>';
    }
}
