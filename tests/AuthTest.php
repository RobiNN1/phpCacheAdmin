<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionException;
use ReflectionMethod;
use RobiNN\Pca\Auth;
use RobiNN\Pca\Config;

final class AuthTest extends TestCase {
    /**
     * @var array<string, string>
     */
    private array $users = [
        'admin' => 'secret',
        'bob'   => 'p@ss w0rd',
    ];

    private ?string $config_file = null;

    protected function tearDown(): void {
        parent::tearDown();
        Config::reset();
        Request::get([]);
        Request::post([]);
        unset($_SESSION['pca_auth_user'], $_SESSION['pca_auth_key'], $_SESSION['csrf_token']);

        if ($this->config_file !== null && is_file($this->config_file)) {
            unlink($this->config_file);
            $this->config_file = null;
        }
    }

    private function setConfig(string $php_array): void {
        $this->config_file = tempnam(sys_get_temp_dir(), 'pca_auth_cfg');
        file_put_contents($this->config_file, '<?php return '.$php_array.';');
        Config::reset();
        Config::setConfigPath($this->config_file);
    }

    public function testValidCredentials(): void {
        $this->assertTrue(Auth::validate($this->users, 'admin', 'secret'));
        $this->assertTrue(Auth::validate($this->users, 'bob', 'p@ss w0rd'));
    }

    public function testWrongPassword(): void {
        $this->assertFalse(Auth::validate($this->users, 'admin', 'wrong'));
        $this->assertFalse(Auth::validate($this->users, 'admin', ''));
    }

    public function testUnknownUser(): void {
        $this->assertFalse(Auth::validate($this->users, 'nobody', 'secret'));
    }

    public function testHashedPassword(): void {
        $users = ['admin' => password_hash('secret', PASSWORD_DEFAULT)];

        $this->assertTrue(Auth::validate($users, 'admin', 'secret'));
        $this->assertFalse(Auth::validate($users, 'admin', 'wrong'));
        $this->assertFalse(Auth::validate($users, 'admin', $users['admin'])); // The hash itself is not the password.
    }

    public function testMissingCredentials(): void {
        $this->assertFalse(Auth::validate($this->users, null, null));
        $this->assertFalse(Auth::validate($this->users, 'admin', null));
        $this->assertFalse(Auth::validate($this->users, null, 'secret'));
    }

    public function testNoUsersConfigured(): void {
        $this->assertFalse(Auth::validate([], 'admin', 'secret'));
    }

    public function testIsEnabledWithUsers(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret']]");
        $this->assertTrue(Auth::isEnabled());
    }

    public function testIsDisabledWhenEmpty(): void {
        $this->setConfig("['authusers' => []]");
        $this->assertFalse(Auth::isEnabled());
    }

    public function testLoggedInUser(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret']]");

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $this->assertNull(Auth::user());

        Auth::openSession('admin', 'secret');
        $this->assertSame('admin', Auth::user());

        // A session naming a user that is no longer configured is not logged in.
        $_SESSION['pca_auth_user'] = 'removed';
        $this->assertNull(Auth::user());
    }

    public function testWarningWithoutUsers(): void {
        $this->setConfig("['authusers' => []]");
        $this->assertTrue(Auth::showWarning());
    }

    public function testNoWarningWithUsers(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret']]");
        $this->assertFalse(Auth::showWarning());
    }

    public function testWarningCanBeTurnedOff(): void {
        $this->setConfig("['authusers' => [], 'authwarning' => false]");
        $this->assertFalse(Auth::showWarning());
    }

    public function testIsDisabledWhenNotConfigured(): void {
        $this->setConfig('[]');
        $this->assertFalse(Auth::isEnabled());
    }

    #[DoesNotPerformAssertions]
    public function testDisabledAuthDoesNotBlock(): void {
        $this->setConfig('[]');
        Auth::check(); // Returns control instead of rendering the login page.
    }

    #[DoesNotPerformAssertions]
    public function testCronjobTokenBypassDoesNotBlock(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret'], 'authtoken' => 'tok-123']");
        Request::setGet('ajax', '');
        Request::setGet('metrics', '');
        Request::setGet('token', 'tok-123');

        Auth::check(); // Token grants the cronjob access without a login session.
    }

    public function testCronjobTokenLimitsRequestToMetrics(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret'], 'authtoken' => 'tok-123']");
        Request::setGet('ajax', '');
        Request::setGet('metrics', '');
        Request::setGet('token', 'tok-123');
        Request::setGet('panels', '');
        Request::setGet('view', 'key');
        Request::setGet('key', 'app:secret');

        Auth::check();

        // The token must not open other ajax actions that are routed by GET parameters.
        $this->assertArrayNotHasKey('panels', $_GET);
        $this->assertArrayNotHasKey('view', $_GET);
        $this->assertArrayNotHasKey('key', $_GET);
        $this->assertArrayHasKey('metrics', $_GET);
        $this->assertArrayHasKey('ajax', $_GET);
    }

    public function testCronjobPlaceholderTokenIsRejected(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret'], 'authtoken' => 'your-secret-token']");
        Request::setGet('ajax', '');
        Request::setGet('metrics', '');
        Request::setGet('token', 'your-secret-token');
        Request::setGet('panels', '');

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        Auth::openSession('admin', 'secret');

        Auth::check();

        $this->assertArrayHasKey('panels', $_GET);
    }

    #[DoesNotPerformAssertions]
    public function testLoggedInSessionDoesNotBlock(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret']]");

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        Auth::openSession('admin', 'secret');

        Auth::check(); // Active session passes through.
    }

    public function testChangedPasswordEndsTheSession(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret']]");
        Auth::openSession('admin', 'secret');
        $this->assertSame('admin', Auth::user());

        $this->setConfig("['authusers' => ['admin' => 'changed']]");
        $this->assertNull(Auth::user());
    }

    public function testUsersWithAWrongFormatStayClosed(): void {
        $this->setConfig("['authusers' => ['admin' => ['password' => 'secret']]]");
        $this->assertTrue(Auth::isEnabled());

        $this->setConfig("['authusers' => '']");
        $this->assertFalse(Auth::isEnabled());
    }

    public function testCronjobTokenDropsPostedData(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret'], 'authtoken' => 'tok-123']");
        Request::get(['ajax' => '', 'metrics' => '', 'token' => 'tok-123']);
        Request::post(['delete' => '1']);

        Auth::check();

        $this->assertSame([], $_POST);
    }

    /**
     * @throws RandomException
     * @throws ReflectionException
     */
    public function testFailedLoginsAreLimited(): void {
        $this->setConfig("['authusers' => ['admin' => 'secret']]");
        $_SERVER['REMOTE_ADDR'] = 'pu-'.bin2hex(random_bytes(8));
        $login = new ReflectionMethod(Auth::class, 'tryLogin');

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        // Another site cannot use up the attempts.
        for ($i = 0; $i < 6; $i++) {
            Request::post(['username' => 'admin', 'password' => 'wrong', 'csrf_token' => 'wrong']);
            $this->assertStringContainsString('expired', (string) $login->invoke(null, $this->users));
        }

        $_SESSION['csrf_token'] = 'pu-csrf';
        Request::post(['username' => 'admin', 'password' => 'wrong', 'csrf_token' => 'pu-csrf']);

        for ($i = 0; $i < 5; $i++) {
            $this->assertStringContainsString('Incorrect', (string) $login->invoke(null, $this->users));
        }

        $this->assertStringContainsString('Too many', (string) $login->invoke(null, $this->users));

        unset($_SERVER['REMOTE_ADDR']);
    }

    /**
     * @throws ReflectionException
     */
    public function testIpv6AddressesOfOneNetworkShareTheLimit(): void {
        $network = new ReflectionMethod(Auth::class, 'network');

        $this->assertSame($network->invoke(null, '2001:db8:1:2::1'), $network->invoke(null, '2001:db8:1:2:ffff::9'));
        $this->assertNotSame($network->invoke(null, '2001:db8:1:2::1'), $network->invoke(null, '2001:db8:1:3::1'));
        $this->assertSame('192.0.2.1', $network->invoke(null, '192.0.2.1'));
        $this->assertSame('::ffff:192.0.2.1', $network->invoke(null, '::ffff:192.0.2.1'));
    }
}
