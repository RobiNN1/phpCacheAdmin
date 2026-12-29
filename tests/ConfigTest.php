<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use Dotenv\Dotenv;
use Iterator;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RobiNN\Pca\Config;
use RobiNN\Pca\Dashboards\Memcached\MemcachedDashboard;
use RobiNN\Pca\Dashboards\Redis\RedisDashboard;
use RobiNN\Pca\Template;

final class ConfigTest extends TestCase {
    /**
     * @var array<string, string|false>
     */
    private array $env_backup = [];

    private ?string $config_file = null;

    protected function tearDown(): void {
        parent::tearDown();

        foreach ($this->env_backup as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }

        $this->env_backup = [];

        if ($this->config_file !== null && is_file($this->config_file)) {
            unlink($this->config_file);
            $this->config_file = null;
        }

        Config::reset();
        Request::unsetGet('tab');
    }

    private function setEnv(string $name, string $value): void {
        if (!array_key_exists($name, $this->env_backup)) {
            $this->env_backup[$name] = getenv($name);
        }

        putenv($name.'='.$value);
    }

    private function setConfig(string $php_array): void {
        $this->config_file = tempnam(sys_get_temp_dir(), 'pca_cfg');
        file_put_contents($this->config_file, '<?php return '.$php_array.';');
        Config::reset();
        Config::setConfigPath($this->config_file);
    }

    public function testDefaultTabIsTheFirstOneWhenNotSet(): void {
        $this->setConfig('[]');

        $this->assertSame('keys', (new RedisDashboard(new Template()))->currentTab());
    }

    public function testDefaultTabFromConfig(): void {
        $this->setConfig("['defaulttabs' => ['redis' => 'analysis']]");

        $this->assertSame('analysis', (new RedisDashboard(new Template()))->currentTab());
    }

    public function testTabInUrlWinsOverDefaultTab(): void {
        $this->setConfig("['defaulttabs' => ['redis' => 'analysis']]");
        Request::setGet('tab', 'keys');

        $this->assertSame('keys', (new RedisDashboard(new Template()))->currentTab());
    }

    public function testUnavailableDefaultTabFallsBackToTheFirstOne(): void {
        $this->setConfig("['console' => false, 'defaulttabs' => ['redis' => 'console']]"); // The console tab is removed.

        $this->assertSame('keys', (new RedisDashboard(new Template()))->currentTab());
    }

    public function testDefaultTabFromEnv(): void {
        $this->setEnv('PCA_DEFAULTTABS_MEMCACHED', 'commands_stats');
        $this->setConfig('[]');

        $this->assertSame('commands_stats', (new MemcachedDashboard(new Template()))->currentTab());
    }

    public function testGetter(): void {
        $this->assertTrue(Config::get('true', true));
        $this->assertSame([], Config::get('array', []));
        $this->assertSame(88, Config::get('int', 88));
        $this->assertSame('d. m. Y H:i:s', Config::get('timeformat', ''));
    }

    public function testDotNotation(): void {
        $this->assertSame(':', Config::get('apcu.separator'));
        $this->assertSame(5, Config::get('redisoptions.pubsubwindow'));
    }

    public function testDotNotationDeeperThanOneLevel(): void {
        $this->assertSame('127.0.0.1', Config::get('redis.0.host'));
    }

    public function testDotNotationFallsBackToDefault(): void {
        $this->assertSame('fallback', Config::get('redisoptions.nonexistent', 'fallback')); // Missing option.
        $this->assertSame('fallback', Config::get('nonexistent.option', 'fallback')); // Missing group.
        $this->assertSame('fallback', Config::get('timeformat.option', 'fallback')); // The group is a scalar.
    }

    public function testKeyWithADotWinsOverTraversal(): void {
        $this->setConfig("['apcu.separator' => 'top-level', 'apcu' => ['separator' => '#']]");

        $this->assertSame('top-level', Config::get('apcu.separator'));
        $this->assertSame('#', Config::get('apcu', [])['separator'] ?? null); // The group itself is untouched.
    }

    public function testDotNotationReadsEnvValues(): void {
        $this->setEnv('PCA_APCU_SEPARATOR', '#');
        $this->setEnv('PCA_REDIS_0_PORT', '6380');

        $this->assertSame('#', Config::get('apcu.separator'));
        $this->assertSame(6380, Config::get('redis.0.port'));
    }

    /**
     * @throws JsonException
     */
    public function testEnvGetter(): void {
        $this->setEnv('PCA_TESTENV-ARRAY', json_encode(['item1' => 'value1', 'item2' => 'value2'], JSON_THROW_ON_ERROR));
        $this->assertSame('value1', Config::get('testenv-array', [])['item1']);
    }

    public function testEnvInt(): void {
        $this->setEnv('PCA_TESTENV-INT', '10');

        $this->assertSame(10, Config::get('testenv-int', 2));
    }

    public function testEnvArray(): void {
        $this->setEnv('PCA_TESTENV-JSON', '{"local_cert":"path/to/redis.crt","local_pk":"path/to/redis.key","cafile":"path/to/ca.crt","verify_peer_name":false}');
        $this->assertEqualsCanonicalizing([
            'local_cert'       => 'path/to/redis.crt',
            'local_pk'         => 'path/to/redis.key',
            'cafile'           => 'path/to/ca.crt',
            'verify_peer_name' => false,
        ], Config::get('testenv-json', []));
    }

    public function testEnvOverride(): void {
        // default in config
        $this->assertSame('d. m. Y H:i:s', Config::get('timeformat', ''));

        Config::reset();

        $this->setEnv('PCA_TIMEFORMAT', 'd. m. Y');

        $this->assertSame('d. m. Y', Config::get('timeformat', ''));
    }

    public function testEnvNested(): void {
        $this->setEnv('PCA_REDIS_0_HOST', '127.0.0.1');
        $this->setEnv('PCA_REDIS_0_PORT', '6379');
        $this->setEnv('PCA_REDIS_2_HOST', 'localhost');
        $this->setEnv('PCA_REDIS_2_PORT', '6380');

        $redis_config = Config::get('redis', []);

        $this->assertSame('127.0.0.1', $redis_config[0]['host'] ?? null);
        $this->assertSame(6379, $redis_config[0]['port'] ?? null);

        $this->assertSame('localhost', $redis_config[2]['host'] ?? null);
        $this->assertSame(6380, $redis_config[2]['port'] ?? null);
    }

    public function testEnvWithoutAServerNumberIsNotAServer(): void {
        $this->setConfig("['redis' => [['host' => '127.0.0.1']], 'memcached' => [['host' => '127.0.0.1']]]");
        $this->setEnv('PCA_REDIS_HOST', 'redis');
        $this->setEnv('PCA_REDIS_1_HOST', 'localhost');
        $this->setEnv('PCA_MEMCACHED_PORT', 'tcp://10.0.0.1:11211');
        $this->setEnv('PCA_MEMCACHED_PORT_11211_TCP_ADDR', '10.0.0.1');

        $this->assertSame([0, 1], array_keys(Config::get('redis', [])));
        $this->assertSame([0], array_keys(Config::get('memcached', [])));
    }

    public function testEnvServersAreSortedByTheirNumber(): void {
        $this->setConfig("['redis' => [['host' => '127.0.0.1']]]");
        $this->setEnv('PCA_REDIS_9_HOST', 'nine');
        $this->setEnv('PCA_REDIS_10_HOST', 'ten');
        $this->setEnv('PCA_REDIS_2_HOST', 'two');

        $this->assertSame([0, 2, 9, 10], array_keys(Config::get('redis', [])));
    }

    public function testEnvNestedForDashboardsWithoutServers(): void {
        $this->setEnv('PCA_APCU_SEPARATOR', '#');
        $this->setEnv('PCA_OPCACHE_WARMUPPATHS', '["/srv/app","/srv/lib"]');

        $this->assertSame('#', Config::get('apcu', [])['separator'] ?? null);
        $this->assertSame(['/srv/app', '/srv/lib'], Config::get('opcache', [])['warmuppaths'] ?? null);
    }

    public function testGroupNameWithoutUnderscoreStaysTopLevel(): void {
        // "redisoptions" starts with "redis" but must not end up in the server list.
        $this->setEnv('PCA_REDISOPTIONS', '{"client":"predis"}');

        $this->assertSame('predis', Config::get('redisoptions.client'));
        $this->assertArrayNotHasKey('client', Config::get('redis', []));
    }

    public function testEnvCollisionWithScalar(): void {
        $this->setEnv('PCA_TIMEFORMAT', 'd. m. Y H:i:s');
        $this->setEnv('PCA_TIMEFORMAT_EXTRA', 'test');

        $this->assertSame('d. m. Y H:i:s', Config::get('timeformat', ''));
        $this->assertSame('test', Config::get('timeformat_extra'));
    }

    public function testEnvSnakeCase(): void {
        $this->setEnv('PCA_SOME_SNAKE_CASE_KEY', 'value');

        $this->assertSame('value', Config::get('some_snake_case_key'));
    }

    public function testDotenvLoading(): void {
        if (!class_exists(Dotenv::class)) {
            $this->markTestSkipped('vlucas/phpdotenv is not installed.');
        }

        $dir = sys_get_temp_dir().'/pca_dotenv_'.uniqid('', true);
        mkdir($dir);
        file_put_contents($dir.'/.env', "PCA_DOTENV_TEST=from_env_file\n");

        Config::loadDotenv($dir);

        $env_value = getenv('PCA_DOTENV_TEST');
        $config_value = Config::get('dotenv_test');

        putenv('PCA_DOTENV_TEST');
        unlink($dir.'/.env');
        rmdir($dir);

        $this->assertSame('from_env_file', $env_value);
        $this->assertSame('from_env_file', $config_value);
    }

    public function testOnlyTheBaseDotenvFileIsRead(): void {
        if (!class_exists(Dotenv::class)) {
            $this->markTestSkipped('vlucas/phpdotenv is not installed.');
        }

        $dir = sys_get_temp_dir().'/pca_dotenv_'.uniqid('', true);
        mkdir($dir);
        file_put_contents($dir.'/.env', "PCA_DOTENV_LAYER=base\n");
        file_put_contents($dir.'/.env.local', "PCA_DOTENV_LAYER=local\n");

        Config::loadDotenv($dir);

        $env_value = getenv('PCA_DOTENV_LAYER');

        putenv('PCA_DOTENV_LAYER');
        unlink($dir.'/.env');
        unlink($dir.'/.env.local');
        rmdir($dir);

        $this->assertSame('base', $env_value); // .env.local and the rest are no longer read.
    }

    public function testRealEnvWinsOverDotenv(): void {
        if (!class_exists(Dotenv::class)) {
            $this->markTestSkipped('vlucas/phpdotenv is not installed.');
        }

        $dir = sys_get_temp_dir().'/pca_dotenv_'.uniqid('', true);
        mkdir($dir);
        file_put_contents($dir.'/.env', "PCA_DOTENV_PRECEDENCE=from_file\n");

        putenv('PCA_DOTENV_PRECEDENCE=from_real_env');
        Config::loadDotenv($dir);

        $env_value = getenv('PCA_DOTENV_PRECEDENCE');

        putenv('PCA_DOTENV_PRECEDENCE');
        unlink($dir.'/.env');
        rmdir($dir);

        $this->assertSame('from_real_env', $env_value);
    }

    /**
     * @return Iterator<string, array{0: string}>
     */
    public static function jsonLikeStringProvider(): Iterator {
        yield 'digits' => ['123456'];
        yield 'exponent' => ['1e5'];
        yield 'null' => ['null'];
        yield 'bool' => ['true'];
        yield 'json string' => ['"quoted"'];
        yield 'array' => ['[1,2]'];
    }

    #[DataProvider('jsonLikeStringProvider')]
    public function testEnvStringOptionsAreNotDecoded(string $value): void {
        $this->setEnv('PCA_REDIS_0_PASSWORD', $value);
        $this->setEnv('PCA_REDIS_0_USERNAME', $value);
        $this->setEnv('PCA_AUTHTOKEN', $value);

        $this->assertSame($value, Config::get('redis')[0]['password']);
        $this->assertSame($value, Config::get('redis')[0]['username']);
        $this->assertSame($value, Config::get('authtoken'));
    }

    public function testEnvOtherOptionsAreStillDecoded(): void {
        $this->setEnv('PCA_REDIS_0_PORT', '6380');
        $this->setEnv('PCA_REDIS_0_SENTINELS', '["127.0.0.1:26379"]');
        $this->setEnv('PCA_DEBUG', 'true');

        $this->assertSame(6380, Config::get('redis')[0]['port']);
        $this->assertSame(['127.0.0.1:26379'], Config::get('redis')[0]['sentinels']);
        $this->assertTrue(Config::get('debug'));
    }
}
