<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests\Dashboards\OPCache;

use RobiNN\Pca\Config;
use RobiNN\Pca\Dashboards\OPCache\OPCacheDashboard;
use RobiNN\Pca\Template;
use Tests\TestCase;

final class OPCacheWarmupTest extends TestCase {
    private OPCacheDashboard $dashboard;

    protected function setUp(): void {
        $this->dashboard = new OPCacheDashboard(new Template());
    }

    public function testWarmupContinuesAfterAFatalError(): void {
        if (!extension_loaded('Zend OPcache') || @opcache_get_status(false) === false) {
            $this->markTestSkipped('OPcache is not enabled in CLI.');
        }

        $dir = sys_get_temp_dir().'/pu-warmup-'.uniqid('', true);
        mkdir($dir);
        $dir = (string) realpath($dir);
        $files = [
            'a-script.php' => "#!/usr/bin/env php\n<?php\n\ndeclare(strict_types=1);\n",
            'b-fatal.php'  => "<?php\n\necho 1;\ndeclare(strict_types=1);\n",
            'c-parse.php'  => "<?php\n\nfunction (;\n",
            'd-valid.php'  => "<?php\n\nreturn 1;\n",
        ];

        foreach ($files as $name => $content) {
            file_put_contents($dir.'/'.$name, $content);
            touch($dir.'/'.$name, time() - 60); // OPcache skips files changed in the last two seconds.
        }

        putenv('PCA_OPCACHE_WARMUPPATHS=["'.$dir.'"]');
        Config::reset();
        $log_errors = ini_set('log_errors', '0');

        try {
            $this->expectOutputString('');
            $result = $this->dashboard->warmupPath($dir, 'php');

            $this->assertSame([3, 1, 1, 2], [$result['total'], $result['skipped'], $result['compiled'], $result['failed']]);
            $this->assertSame($dir.'/b-fatal.php - strict_types declaration must be the very first statement in the script on line 4', $result['errors'][0]);
            $this->assertStringContainsString('syntax error', (string) $result['errors'][1]);
        } finally {
            ini_set('log_errors', (string) $log_errors);
            putenv('PCA_OPCACHE_WARMUPPATHS');
            Config::reset();
            array_map(unlink(...), array_map(static fn (string $name): string => $dir.'/'.$name, array_keys($files)));
            rmdir($dir);
        }
    }
}
