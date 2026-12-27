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
use RobiNN\Pca\Auth;
use RobiNN\Pca\AuthSetup;
use RobiNN\Pca\Config;

final class AuthSetupTest extends TestCase {
    private string $dir;

    private string $file;

    /**
     * @throws RandomException
     */
    protected function setUp(): void {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/pca_setup_'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->file = $this->dir.'/config.php';

        Config::reset();
        Config::setConfigPath($this->file);

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $_SESSION['csrf_token'] = 'pu-test-csrf';
        Request::post(['csrf_token' => 'pu-test-csrf']);
    }

    protected function tearDown(): void {
        parent::tearDown();

        Config::reset();
        Request::post([]);
        unset($_SESSION['csrf_token'], $_SESSION['pca_auth_user'], $_SESSION['pca_auth_key']);

        foreach ((array) glob($this->dir.'/*') as $file) {
            unlink((string) $file);
        }

        rmdir($this->dir);
    }

    private function config(string $authusers): void {
        file_put_contents($this->file, "<?php return [\n    'console' => true,\n    'authusers' => [".$authusers."],\n    'listview' => 'table',\n];\n");
    }

    /**
     * @return array<string, string>
     *
     * @throws JsonException
     */
    private function save(string $user = 'admin', string $password = 'test-pass-123', ?string $repeat = null): array {
        Request::setPost('authuser', $user);
        Request::setPost('authpassword', $password);
        Request::setPost('authpassword2', $repeat ?? $password);

        return (array) json_decode(AuthSetup::handle(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function written(): array {
        return (array) include $this->file;
    }

    /**
     * @throws JsonException
     */
    public function testWritesTheUserIntoTheConfig(): void {
        $this->config('');

        $this->assertArrayHasKey('message', $this->save());

        $users = $this->written()['authusers'];

        $this->assertTrue(Auth::validate($users, 'admin', 'test-pass-123'));
    }

    /**
     * @throws JsonException
     */
    public function testPasswordIsStoredAsHash(): void {
        $this->config('');
        $this->save();

        $stored = (string) $this->written()['authusers']['admin'];

        $this->assertNotSame('test-pass-123', $stored);
        $this->assertNotNull(password_get_info($stored)['algo']);
    }

    /**
     * @throws JsonException
     */
    public function testRestOfTheConfigIsUntouched(): void {
        $this->config("\n        //'admin' => 'your-password',\n    ");
        $this->save();

        $config = $this->written();

        $this->assertTrue($config['console']);
        $this->assertSame('table', $config['listview']);
    }

    /**
     * @throws JsonException
     */
    public function testConfigIsCreatedFromTheDistFile(): void {
        $this->assertFileDoesNotExist($this->file);
        $this->assertArrayHasKey('message', $this->save());
        $this->assertFileExists($this->file);

        $this->assertTrue(Auth::validate($this->written()['authusers'], 'admin', 'test-pass-123'));
    }

    /**
     * @throws JsonException
     */
    public function testSessionIsLoggedInAsTheNewUser(): void {
        $this->config('');
        $this->save();

        $this->assertSame('admin', $_SESSION['pca_auth_user'] ?? null);
    }

    /**
     * @throws JsonException
     */
    public function testShortPasswordIsRejected(): void {
        $this->config('');

        $this->assertSame('The password has to be at least 8 characters long.', $this->save('admin', 'short')['error']);
        $this->assertSame([], $this->written()['authusers']);
    }

    /**
     * @throws JsonException
     */
    public function testMismatchedPasswordsAreRejected(): void {
        $this->config('');

        $this->assertSame('The passwords do not match.', $this->save('admin', 'test-pass-123', 'test-pass-456')['error']);
    }

    /**
     * @throws JsonException
     */
    public function testPasswordLongerThanBcryptHashesIsRejected(): void {
        $this->config('');

        $this->assertArrayHasKey('error', $this->save('admin', str_repeat('a', 73)));
    }

    /**
     * @throws JsonException
     */
    public function testInvalidUsernameIsRejected(): void {
        $this->config('');

        $this->assertArrayHasKey('error', $this->save("admin' => 'x"));
        $this->assertSame([], $this->written()['authusers']);
    }

    /**
     * @throws JsonException
     */
    public function testInvalidCsrfTokenIsRejected(): void {
        $this->config('');
        Request::setPost('csrf_token', 'wrong');

        $this->assertSame('Invalid CSRF token.', $this->save()['error']);
    }

    /**
     * @throws JsonException
     */
    public function testRefusedWhenUsersAlreadyExist(): void {
        $this->config("'admin' => 'secret'");

        $this->assertSame('Authentication is already enabled.', $this->save()['error']);
        $this->assertFalse(AuthSetup::isAllowed());
    }

    /**
     * @throws JsonException
     */
    public function testRefusedWhenTheNoticeIsTurnedOff(): void {
        file_put_contents($this->file, "<?php return ['authusers' => [], 'authwarning' => false];\n");

        $this->assertArrayHasKey('error', $this->save());
        $this->assertFalse(AuthSetup::isAllowed());
    }

    /**
     * @throws JsonException
     */
    public function testConfigWithoutTheOptionGetsASnippet(): void {
        file_put_contents($this->file, "<?php return ['console' => true];\n");

        $result = $this->save();

        $this->assertArrayHasKey('error', $result);
        $this->assertStringContainsString("'authusers' => [", $result['snippet']);
        $this->assertStringContainsString("'admin' =>", $result['snippet']);
    }

    /**
     * @throws JsonException
     */
    public function testNothingIsWrittenBesidesTheConfig(): void {
        $this->config('');
        $this->save();

        $this->assertSame(['config.php'], array_map(basename(...), (array) glob($this->dir.'/*')));
    }
}
