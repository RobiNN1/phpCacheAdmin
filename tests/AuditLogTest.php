<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use JsonException;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RobiNN\Pca\AuditLog;
use RobiNN\Pca\Config;

final class AuditLogTest extends TestCase {
    private string $file = '';

    /**
     * @throws RandomException
     */
    protected function setUp(): void {
        $this->file = sys_get_temp_dir().'/pca_audit_'.bin2hex(random_bytes(4)).'.log';
    }

    protected function tearDown(): void {
        Request::get([]);
        Request::post([]);
        putenv('PCA_AUDITLOG');
        Config::reset();
        @unlink($this->file);
    }

    private function enable(): void {
        putenv('PCA_AUDITLOG='.$this->file);
        Config::reset();
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws JsonException
     */
    private function entries(): array {
        $lines = is_file($this->file) ? file($this->file, FILE_IGNORE_NEW_LINES) : [];

        return array_map(static fn (string $line): array => (array) json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines ?: []);
    }

    public function testOffByDefault(): void {
        Request::get(['deleteall' => '']);
        AuditLog::record('redis', ['host' => '127.0.0.1']);

        $this->assertFileDoesNotExist($this->file);
    }

    /**
     * @throws JsonException
     */
    public function testDeletedKeys(): void {
        $this->enable();
        Request::get(['db' => '2', 'delete' => '']);
        Request::post(['delete' => json_encode([base64_encode('user:1'), base64_encode('user:2')], JSON_THROW_ON_ERROR)]);

        AuditLog::record('redis', ['name' => 'Production', 'host' => '127.0.0.1', 'port' => 6379]);

        $entry = $this->entries()[0];
        $this->assertSame('delete', $entry['action']);
        $this->assertSame(['user:1', 'user:2'], $entry['keys']);
        $this->assertSame('redis', $entry['dashboard']);
        $this->assertSame(2, $entry['db']);
        $this->assertStringContainsString('Production', (string) $entry['server']);
    }

    public function testDeleteFromTheKeyView(): void {
        Request::get(['view' => 'key', 'key' => 'user:1']);
        Request::post(['delete' => '', 'csrf_token' => 'x']);

        $this->assertSame(['action' => 'delete', 'keys' => ['user:1']], AuditLog::action());
    }

    /**
     * @throws JsonException
     */
    public function testValuesAreNotLogged(): void {
        $this->enable();
        Request::post(['submit' => '1', 'key' => 'user:1', 'value' => 'pu-secret-value', 'password' => 'pu-secret']);

        AuditLog::record('redis', null);

        $this->assertSame(['action' => 'submit', 'key' => 'user:1'], array_intersect_key($this->entries()[0], ['action' => 1, 'key' => 1, 'value' => 1, 'password' => 1]));
        $this->assertStringNotContainsString('pu-secret', (string) file_get_contents($this->file));
    }

    public function testReadsAreNotLogged(): void {
        $this->enable();

        Request::get(['tab' => 'keys', 's' => 'user']);
        $this->assertNull(AuditLog::action());

        // The connection test of the settings and the next requests of a namespace delete.
        Request::get(['settings' => '']);
        $this->assertNull(AuditLog::action());
    }

    public function testEveryStepOfANamespaceDeleteIsLogged(): void {
        Request::get(['deletenamespace' => '']);
        Request::post(['namespace' => 'app', 'cursor' => '1:250']);

        $this->assertSame(['action' => 'deletenamespace', 'namespace' => 'app'], AuditLog::action());
    }

    public function testActionCannotBeHidden(): void {
        Request::get(['console' => '', 'test' => '']);
        Request::post(['command' => 'FLUSHALL']);
        $this->assertSame(['action' => 'command', 'command' => 'FLUSHALL'], AuditLog::action());

        Request::get(['console' => '', 'deletenamespace' => '']);
        Request::post(['command' => 'FLUSHALL', 'cursor' => '1']);
        $this->assertSame(['action' => 'deletenamespace, command', 'command' => 'FLUSHALL'], AuditLog::action());
    }

    public function testConnectionTestIsLoggedWithoutSecrets(): void {
        Request::get(['settings' => '', 'test' => '']);
        Request::post(['settings' => '{"list":"remoteservers","server":{"url":"https://user:pu-pass@web2.example/x.php","token":"pu-token"}}']);

        $this->assertSame(['action' => 'settings_test', 'address' => ['url' => 'https://web2.example/x.php']], AuditLog::action());
    }

    public function testDeleteMatchingKeepsTheFilters(): void {
        Request::get(['s' => 'user:', 'match' => 'prefix', 'tab' => 'keys']);
        Request::post(['delete_matching' => '1']);

        $this->assertSame(['action' => 'delete_matching', 'filters' => ['s' => 'user:', 'match' => 'prefix']], AuditLog::action());
    }

    public function testConsolePasswordsAreRedacted(): void {
        Request::get(['console' => '']);
        Request::post(['command' => 'CONFIG SET requirepass pu-secret']);

        $this->assertSame(['action' => 'command', 'command' => 'CONFIG SET requirepass ***'], AuditLog::action());

        $this->assertSame('AUTH ***', AuditLog::redact('AUTH user pu-secret'));
        $this->assertSame('HELLO 3 AUTH user *** SETNAME x', AuditLog::redact('HELLO 3 AUTH user pu-secret SETNAME x'));
        $this->assertSame('ACL SETUSER bob on >*** #*** ~* +@all', AuditLog::redact('ACL SETUSER bob on >pu-secret #abc ~* +@all'));
        $this->assertSame('SET key >value', AuditLog::redact('SET key >value'));
    }

    public function testQuotedPasswordsAreRedacted(): void {
        $commands = [
            '"AUTH" "pu secret"'                          => '"AUTH" ***',
            'CONFIG SET requirepass "pu \\" secret"'      => 'CONFIG SET requirepass ***',
            "CONFIG SET 'primaryauth' 'pu secret'"        => "CONFIG SET 'primaryauth' ***",
            'CONFIG SET maxmemory 1 tls-key-file-pass pu' => 'CONFIG SET maxmemory 1 tls-key-file-pass ***',
            'SENTINEL SET master auth-pass pu'            => 'SENTINEL SET master auth-pass ***',
            'MIGRATE h 1 k 0 1 AUTH2 user "pu secret"'    => 'MIGRATE h 1 k 0 1 AUTH2 user ***',
            'ACL SETUSER bob on ">pu secret" ~*'          => 'ACL SETUSER bob on >*** ~*',
            'SET key "it\'s  >x" EX 5'                    => 'SET key "it\'s  >x" EX 5',
        ];

        foreach ($commands as $command => $redacted) {
            $this->assertSame($redacted, AuditLog::redact($command));
        }
    }

    /**
     * @throws JsonException
     */
    public function testDeleteIgnoresOtherTypes(): void {
        Request::get(['delete' => '']);
        Request::post(['delete' => json_encode([['a'], 1, base64_encode('pu-key')], JSON_THROW_ON_ERROR)]);

        $this->assertSame(['action' => 'delete', 'keys' => ['pu-key']], AuditLog::action());
    }
}
