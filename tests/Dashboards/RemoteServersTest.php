<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests\Dashboards;

use Iterator;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RobiNN\Pca\Config;
use RobiNN\Pca\Dashboards\APCu\APCuDashboard;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Dashboards\OPCache\OPCacheDashboard;
use RobiNN\Pca\Dashboards\Realpath\RealpathDashboard;
use RobiNN\Pca\Dashboards\RemoteClient;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Template;
use RobiNN\PcaRemote;
use Tests\Request;

/**
 * The remote server is this PHP (InProcessRemoteClient), it must show what the local one does.
 */
final class RemoteServersTest extends TestCase {
    private string|false $env_backup = false;

    private ?InProcessRemoteClient $client = null;

    protected function setUp(): void {
        $this->env_backup = getenv('PCA_REMOTESERVERS');
        putenv('PCA_REMOTESERVERS=[{"name":"Remote","url":"http://remote.test/pca-remote.php","token":"pu-test"}]');
        Config::reset();
    }

    protected function tearDown(): void {
        putenv($this->env_backup === false ? 'PCA_REMOTESERVERS' : 'PCA_REMOTESERVERS='.$this->env_backup);
        Config::reset();

        Request::get([]);
        Request::post([]);

        if (function_exists('apcu_clear_cache')) {
            apcu_clear_cache();
        }
    }

    private function skipWithoutApcu(): void {
        if (!extension_loaded('apcu') || ini_get('apc.enable_cli') !== '1') {
            $this->markTestSkipped('APC CLI is not enabled.');
        }
    }

    private function skipWithoutOpcache(): void {
        if (!extension_loaded('Zend OPcache') || @opcache_get_status(false) === false) {
            $this->markTestSkipped('OPcache is not enabled in CLI.');
        }
    }

    /**
     * Server 0 is this PHP, server 1 is the remote one from the environment variable.
     */
    private function selectServer(bool $remote): void {
        Request::setGet('server', $remote ? '1' : '0');
    }

    private function apcu(bool $remote): APCuDashboard {
        $this->selectServer($remote);

        return new class(new Template(), $this) extends APCuDashboard {
            public function __construct(Template $template, private readonly RemoteServersTest $test) {
                parent::__construct($template);
                Request::unsetGet('server');
            }

            protected function remoteClient(array $server): InProcessRemoteClient {
                return $this->test->client($server);
            }
        };
    }

    private function opcache(bool $remote): OPCacheDashboard {
        $this->selectServer($remote);

        return new class(new Template(), $this) extends OPCacheDashboard {
            public function __construct(Template $template, private readonly RemoteServersTest $test) {
                parent::__construct($template);
                Request::unsetGet('server');
            }

            protected function remoteClient(array $server): InProcessRemoteClient {
                return $this->test->client($server);
            }
        };
    }

    private function realpath(bool $remote): RealpathDashboard {
        $this->selectServer($remote);

        return new class(new Template(), $this) extends RealpathDashboard {
            public function __construct(Template $template, private readonly RemoteServersTest $test) {
                parent::__construct($template);
                Request::unsetGet('server');
            }

            protected function remoteClient(array $server): InProcessRemoteClient {
                return $this->test->client($server);
            }
        };
    }

    /**
     * @param array<string, mixed> $server
     */
    public function client(array $server): InProcessRemoteClient {
        return $this->client = new InProcessRemoteClient($server);
    }

    private function lastClient(): InProcessRemoteClient {
        if (!$this->client instanceof InProcessRemoteClient) {
            $this->fail('The remote server was not selected.');
        }

        return $this->client;
    }

    private function panels(APCuDashboard|OPCacheDashboard|RealpathDashboard $dashboard): string {
        Request::setGet('panels', '');

        // Uptime is counted in seconds, both have to be computed in the same one.
        return preg_replace('~"uptime":\[[^]]*]~', '', $dashboard->ajax()) ?? '';
    }

    public function testLocalServerIsTheDefault(): void {
        $this->realpath(false)->dashboard();

        $this->assertNull($this->client);
    }

    public function testRemoteServerIsSelected(): void {
        $this->realpath(true)->dashboard();

        $this->assertSame('Remote', $this->lastClient()->name());
    }

    public function testServerSelectorListsTheRemoteServer(): void {
        $selector = Helpers::serverSelector([0 => ['name' => 'This server'], 1 => ['name' => 'Remote', 'host' => 'remote.test']], 1);

        $this->assertStringContainsString('<option value="1" selected>Remote - remote.test</option>', $selector);
    }

    public function testEnvVariablesPerServer(): void {
        putenv('PCA_REMOTESERVERS');
        putenv('PCA_REMOTESERVERS_0_URL=http://remote.test/pca-remote.php');
        putenv('PCA_REMOTESERVERS_0_TOKEN=pu-test');
        Config::reset();

        try {
            $this->assertSame([['url' => 'http://remote.test/pca-remote.php', 'token' => 'pu-test']], Config::get('remoteservers'));
        } finally {
            putenv('PCA_REMOTESERVERS_0_URL');
            putenv('PCA_REMOTESERVERS_0_TOKEN');
        }
    }

    /**
     * @throws DashboardException
     */
    public function testOneRequestPerSection(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);

        $client->fetch('realpath');
        $client->fetch('realpath');

        $this->assertSame(1, $client->requests);
    }

    /**
     * @throws DashboardException
     */
    public function testResponseWithMoreFlagsAnswersFewer(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => RemoteClient::PROTOCOL, 'loaded' => true]; // Only the cache is tested, no extension needed.

        $client->fetch('opcache', ['scripts']);
        $client->fetch('opcache');

        $this->assertSame(1, $client->requests);
    }

    /**
     * @throws DashboardException
     */
    public function testResponseWithFewerFlagsDoesNotAnswerMore(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => RemoteClient::PROTOCOL, 'loaded' => true]; // Only the cache is tested, no extension needed.

        $client->fetch('opcache');
        $client->fetch('opcache', ['scripts']);

        $this->assertSame(2, $client->requests);
    }

    /**
     * @throws DashboardException
     */
    public function testNewerMajorProtocol(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => '999.0', 'loaded' => true];

        $this->expectExceptionObject(new DashboardException('pca-remote.php on Remote is newer (protocol 999.0) than this phpCacheAdmin, update phpCacheAdmin.'));

        $client->fetch('realpath');
    }

    /**
     * @throws DashboardException
     */
    public function testOlderMajorProtocol(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => '0.9', 'loaded' => true];

        $this->expectExceptionObject(new DashboardException('pca-remote.php on Remote is too old (protocol 0.9), update it there.'));

        $client->fetch('realpath');
    }

    /**
     * @throws DashboardException
     */
    public function testMissingProtocol(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => 'one', 'loaded' => true];

        $this->expectExceptionObject(new DashboardException('The response from Remote has no protocol version, update pca-remote.php there.'));

        $client->fetch('realpath');
    }

    /**
     * Another minor of the same major works, so does the integer 1 of pca-remote.php before minor versions.
     *
     * @throws DashboardException
     */
    #[DataProvider('sameMajorProtocols')]
    public function testSameMajorProtocol(int|string $protocol): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => $protocol, 'loaded' => true];

        $this->assertSame($protocol, $client->fetch('realpath')['protocol']);
    }

    /**
     * @return Iterator<string, array{int|string}>
     */
    public static function sameMajorProtocols(): Iterator {
        yield 'integer 1' => [1];
        yield '1.0' => ['1.0'];
        yield 'newer minor' => ['1.99'];
    }

    /**
     * @throws DashboardException
     */
    public function testExtensionNotLoaded(): void {
        $client = $this->client(['name' => 'Remote', 'url' => 'http://remote.test/pca-remote.php']);
        $client->response = ['protocol' => RemoteClient::PROTOCOL, 'loaded' => false];

        $this->expectExceptionObject(new DashboardException('The APCu extension is not loaded on Remote.'));

        $client->fetch('apcu');
    }

    public function testErrorIsShownInsteadOfTheDashboard(): void {
        $dashboard = $this->realpath(true);
        $this->lastClient()->response = ['error' => 'Invalid token.'];

        $this->assertStringContainsString('Remote: Invalid token.', $dashboard->dashboard());
    }

    public function testErrorIsShownInThePanels(): void {
        $this->skipWithoutApcu();

        $dashboard = $this->apcu(true);
        $this->lastClient()->response = ['error' => 'Invalid token.'];

        $this->assertSame('{"error":"Remote: Invalid token."}', $this->panels($dashboard));
    }

    public function testApcuPanels(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-remote-key', 'value');

        $this->assertSame($this->panels($this->apcu(false)), $this->panels($this->apcu(true)));
    }

    public function testApcuKeysAreListed(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-remote-key', 'value');

        $this->assertStringContainsString('pu-remote-key', $this->apcu(true)->dashboard());
    }

    public function testApcuKeysHaveNoActions(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-remote-key', 'value');
        $html = $this->apcu(true)->dashboard();

        $this->assertStringNotContainsString('delete-key', $html);
        $this->assertStringNotContainsString('view=key', $html);
        $this->assertStringNotContainsString('export_btn', $html);
    }

    /**
     * @throws JsonException
     */
    public function testApcuKeyIsNotDeleted(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-remote-key', 'value');
        Request::setGet('delete', '');
        Request::setPost('delete', json_encode(base64_encode('pu-remote-key'), JSON_THROW_ON_ERROR));

        $this->assertStringContainsString('A remote server can only be monitored.', $this->apcu(true)->ajax());
        $this->assertTrue(apcu_exists('pu-remote-key'));
    }

    public function testApcuNamespaceView(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-ns:user:1', 'x');
        apcu_store('pu-ns:user:2', 'x');
        apcu_store('pu-ns:config', 'x');

        // The remote server answers like this one, from the keys of pca-remote.php.
        Request::get(['tab' => 'keys', 'view' => 'namespaces', 'namespaces' => 'pu-ns']);
        $local = $this->apcu(false)->ajax();
        Request::get(['tab' => 'keys', 'view' => 'namespaces', 'namespaces' => 'pu-ns']);
        $remote = $this->apcu(true)->ajax();

        $this->assertStringContainsString('"name":"user","count":2', $remote);
        $this->assertSame($local, $remote);
    }

    public function testApcuNamespaceViewAsksOnlyForSizes(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-ns:user:1', 'x');
        apcu_store('pu-other', 'x');

        Request::get(['tab' => 'keys', 'view' => 'namespaces', 'namespaces' => 'pu-ns']);
        $this->apcu(true)->ajax();
        $response = $this->lastClient()->fetched('apcu');

        $this->assertSame(['pu-ns:user:1'], array_keys($response['key_sizes']));
        $this->assertArrayNotHasKey('keys', $response);

        // A filter needs the full entries.
        Request::get(['tab' => 'keys', 'view' => 'namespaces', 'namespaces' => 'pu-ns', 'minsize' => '1']);
        $this->apcu(true)->ajax();
        $this->assertArrayHasKey('keys', $this->lastClient()->fetched('apcu'));
    }

    public function testApcuNamespaceViewWithAnOlderRemote(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-ns:user:1', 'x');
        apcu_store('pu-ns:user:2', 'x');
        apcu_store('pu-other', 'x');

        Request::get(['tab' => 'keys', 'view' => 'namespaces', 'namespaces' => 'pu-ns']);
        $dashboard = $this->apcu(true);

        // pca-remote.php before 'fields' and 'prefix' sends every full entry.
        $old = PcaRemote\section('apcu', ['keys' => '1']);
        $this->lastClient()->response = ['protocol' => PcaRemote\PROTOCOL, 'php' => PHP_VERSION] + $old;

        $this->assertStringContainsString('"namespaces":[{"name":"user","count":2', $dashboard->ajax());
    }

    public function testApcuNamespaceViewPage(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-remote-key', 'value');
        Request::get(['tab' => 'keys', 'view' => 'namespaces']);
        $html = $this->apcu(true)->dashboard();

        // No key view and no delete on a remote server, and the page leaves the keys to the namespace requests.
        $this->assertStringContainsString('data-key-url=""', $html);
        $this->assertStringNotContainsString('ns-delete', $html);
        $this->assertArrayNotHasKey('keys', $this->lastClient()->fetched('apcu'));
    }

    public function testApcuNamespaceIsNotDeleted(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-ns:user:1', 'x');
        Request::get(['deletenamespace' => '']);
        Request::post(['namespace' => 'pu-ns:user']);

        $this->assertStringContainsString('A remote server can only be monitored.', $this->apcu(true)->ajax());
        $this->assertTrue(apcu_exists('pu-ns:user:1'));
    }

    public function testApcuKeyValueIsNotShown(): void {
        $this->skipWithoutApcu();

        apcu_store('pu-remote-key', 'pu-secret-value');
        Request::setGet('view', 'key');
        Request::setGet('key', 'pu-remote-key');

        $this->assertStringNotContainsString('pu-secret-value', $this->apcu(true)->dashboard());
    }

    public function testApcuHealth(): void {
        $this->skipWithoutApcu();

        Request::setGet('tab', 'health');
        $local = $this->apcu(false);
        $remote = $this->apcu(true);
        $remote->dashboard(); // Requests the remote server, the checks only read the response.

        $this->assertSame($local->getHealthChecks(), $remote->getHealthChecks());
    }

    public function testOpcachePanels(): void {
        $this->skipWithoutOpcache();

        $local = $this->panels($this->opcache(false));

        $this->assertSame($local, $this->panels($this->opcache(true)));
    }

    public function testOpcacheScriptsAreListed(): void {
        $this->skipWithoutOpcache();

        // Not this file, OPcache skips files changed in the last two seconds (opcache.file_update_protection).
        Request::setGet('tab', 'scripts');
        Request::setGet('s', 'src/Template.php');

        $this->assertStringContainsString('src/Template.php', $this->opcache(true)->dashboard());
    }

    public function testOpcacheScriptsTabMakesOneRequest(): void {
        $this->skipWithoutOpcache();

        Request::setGet('tab', 'scripts');
        $this->opcache(true)->dashboard();

        $this->assertSame(1, $this->lastClient()->requests);
    }

    public function testApcuKeysTabMakesOneRequest(): void {
        $this->skipWithoutApcu();

        Request::setGet('tab', 'keys');
        $this->apcu(true)->dashboard();

        $this->assertSame(1, $this->lastClient()->requests);
    }

    public function testOpcacheHasNoWarmupTab(): void {
        $this->skipWithoutOpcache();

        $this->assertStringNotContainsString('tab=warmup', $this->opcache(true)->dashboard());
    }

    public function testOpcacheIsNotReset(): void {
        $this->skipWithoutOpcache();

        Request::setGet('deleteall', '');

        $this->assertStringContainsString('A remote server can only be monitored.', $this->opcache(true)->ajax());
    }

    public function testOpcacheMoreInfoHasNoScripts(): void {
        $this->skipWithoutOpcache();

        Request::setGet('tab', 'scripts');
        $dashboard = $this->opcache(true);
        $dashboard->dashboard(); // Fetches the scripts first.

        Request::setGet('tab', 'moreinfo');

        $this->assertStringNotContainsString('src/Template.php', $dashboard->dashboard());
    }

    public function testRealpathHealth(): void {
        Request::setGet('tab', 'health');
        $local = $this->realpath(false);
        $remote = $this->realpath(true);
        $remote->dashboard(); // Requests the remote server, the checks only read the response.

        $checks = static fn (array $checks): array => array_map(static fn (array $check): array => [$check['name'], $check['status']], $checks);

        $this->assertSame($checks($local->getHealthChecks()), $checks($remote->getHealthChecks()));
    }

    public function testRealpathEntriesAreListed(): void {
        $this->assertNotFalse(realpath(__FILE__)); // Puts it in the cache.
        Request::setGet('s', 'RemoteServersTest');

        $this->assertStringContainsString(basename(__FILE__), $this->realpath(true)->dashboard());
    }

    public function testRealpathIsNotCleared(): void {
        Request::setGet('deleteall', '');

        $this->assertStringContainsString('A remote server can only be monitored.', $this->realpath(true)->ajax());
    }
}
