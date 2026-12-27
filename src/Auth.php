<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use JsonException;

class Auth {
    private const MAX_ATTEMPTS = 5;

    private const LOCKOUT = 300;

    private const ATTEMPT_WINDOW = 900;

    private const THROTTLE_ENTRIES = 1000;

    /**
     * The placeholder shipped in config.dist.php and .env.example. It is public knowledge, so it can never be a valid token.
     */
    private const TOKEN_PLACEHOLDER = 'your-secret-token';

    /**
     * Verified for unknown users, so a wrong name takes as long as a wrong password.
     */
    private const DUMMY_HASH = '$2y$12$q2ryraE6O/s5PROCABktIuO2TE5Dwk8SlYI3EY6xy6kha1uv0Od4K';

    /**
     * Renders the login page and exits when the user is not authenticated.
     */
    public static function check(): void {
        Http::securityHeaders();

        if (!self::isEnabled()) {
            return;
        }

        // Allow a cronjob to collect metrics without a login session.
        if (self::validToken()) {
            return;
        }

        self::login(self::users());
    }

    public static function isEnabled(): bool {
        // Users with a wrong format still close the dashboard.
        return !empty(Config::get('authusers', []));
    }

    public static function showWarning(): bool {
        return !self::isEnabled() && Config::get('authwarning', true);
    }

    /**
     * The username of the current session.
     */
    public static function user(): ?string {
        $user = $_SESSION['pca_auth_user'] ?? null;
        $password = is_string($user) ? self::users()[$user] ?? null : null;

        // A changed password ends the sessions.
        return $password !== null && ($_SESSION['pca_auth_key'] ?? null) === self::sessionKey($password) ? $user : null;
    }

    public static function openSession(string $user, bool|float|int|string $password): void {
        Http::startSession();
        unset($_SESSION['csrf_token']);
        session_regenerate_id(true);
        $_SESSION['pca_auth_user'] = $user;
        $_SESSION['pca_auth_key'] = self::sessionKey($password);
    }

    private static function sessionKey(bool|float|int|string $password): string {
        return hash('sha256', 'pca'.$password);
    }

    /**
     * Configured users as `username => password`, defined via the `authusers` config option.
     *
     * @return array<array-key, scalar>
     */
    private static function users(): array {
        return array_filter((array) Config::get('authusers', []), static fn (mixed $password): bool => is_scalar($password) && (string) $password !== '');
    }

    /**
     * @param array<array-key, scalar> $users
     */
    private static function login(array $users): void {
        Http::startSession();

        if (isset($_POST['pca_logout']) && Csrf::validateToken(Http::post('csrf_token', ''))) {
            unset($_SESSION['pca_auth_user'], $_SESSION['pca_auth_key'], $_SESSION['csrf_token']);
            session_regenerate_id(true);
            Http::redirect();
        }

        if (self::user() !== null) {
            return;
        }

        $error = null;

        if (isset($_POST['pca_login'])) {
            $error = self::tryLogin($users);
        }

        echo (new Template())->render('login', ['error' => $error]);
        exit;
    }

    /**
     * Failed attempts are counted per address in one file.
     */
    /**
     * @param array<array-key, scalar> $users
     */
    private static function tryLogin(array $users): string {
        // Not counted, another site could lock out the address.
        if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
            return 'The form has expired, try again.';
        }

        $wait = self::registerAttempt();

        if ($wait > 0) {
            return sprintf('Too many failed attempts. Try again in %d seconds.', $wait);
        }

        $username = (string) Http::post('username', '');

        if (self::validate($users, $username, (string) Http::post('password', ''))) {
            self::clearAttempts();
            self::openSession($username, $users[$username]);
            Http::redirect();
        }

        return 'Incorrect username or password.';
    }

    private static function throttleFile(): string {
        return Config::get('tmpdir', __DIR__.'/../tmp').'/auth_throttle.json';
    }

    private static function throttleKey(): string {
        // Hashed so the file does not become a list of addresses.
        return hash('xxh128', self::network(Http::server('REMOTE_ADDR', 'unknown')).Config::get('hash', 'pca'));
    }

    /**
     * One client has a whole /64 of IPv6 addresses.
     */
    private static function network(string $address): string {
        $bytes = (string) @inet_pton($address);

        return strlen($bytes) === 16 && !str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff") ? bin2hex(substr($bytes, 0, 8)) : $address;
    }

    /**
     * @return array<string, array{n: int, t: int}>
     */
    private static function decodeAttempts(string $json): array {
        return array_filter(Helpers::jsonArray($json) ?? [], static fn (mixed $entry): bool => is_array($entry) && isset($entry['n'], $entry['t']));
    }

    /**
     * Read, change, and write the counters back while holding one exclusive lock.
     *
     * @param callable(array<string, array{n: int, t: int}>): array<string, array{n: int, t: int}> $change
     */
    private static function updateAttempts(callable $change): void {
        $file = self::throttleFile();

        if (!Helpers::makeDir(dirname($file))) {
            return;
        }

        $handle = @fopen($file, 'cb+');

        if ($handle === false) {
            return;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return;
            }

            $attempts = self::trimAttempts($change(self::decodeAttempts((string) stream_get_contents($handle))));

            try {
                $json = json_encode($attempts, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return;
            }

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $json);
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<string, array{n: int, t: int}> $attempts
     *
     * @return array<string, array{n: int, t: int}>
     */
    private static function trimAttempts(array $attempts): array {
        // Drop what has expired first, only trim by age when that is still not enough.
        $attempts = array_filter($attempts, static fn (array $entry): bool => time() - (int) $entry['t'] < self::ATTEMPT_WINDOW);

        if (count($attempts) > self::THROTTLE_ENTRIES) {
            uasort($attempts, static fn (array $a, array $b): int => $b['t'] <=> $a['t']);
            $attempts = array_slice($attempts, 0, self::THROTTLE_ENTRIES, true);
        }

        return $attempts;
    }

    /**
     * Counted before the password is verified, parallel requests would get around the limit.
     *
     * @return int Seconds to wait, 0 when it may try now.
     */
    private static function registerAttempt(): int {
        $key = self::throttleKey();
        $wait = 0;

        self::updateAttempts(static function (array $attempts) use ($key, &$wait): array {
            $count = (int) ($attempts[$key]['n'] ?? 0);
            $elapsed = time() - (int) ($attempts[$key]['t'] ?? 0);

            if ($count >= self::MAX_ATTEMPTS && $elapsed < self::LOCKOUT) {
                $wait = self::LOCKOUT - $elapsed;

                return $attempts;
            }

            $attempts[$key] = ['n' => $elapsed > self::ATTEMPT_WINDOW ? 1 : $count + 1, 't' => time()];

            return $attempts;
        });

        return $wait;
    }

    private static function clearAttempts(): void {
        $key = self::throttleKey();

        self::updateAttempts(static function (array $attempts) use ($key): array {
            unset($attempts[$key]);

            return $attempts;
        });
    }

    /**
     * @param array<array-key, scalar> $users
     */
    public static function validate(array $users, ?string $user, ?string $password): bool {
        $stored = $user !== null && isset($users[$user]) ? (string) $users[$user] : null;

        // Passwords can be stored as password_hash() hashes instead of plaintext.
        $hashed = $stored !== null && password_get_info($stored)['algo'] !== null;

        // Always one password_verify(), so an unknown user or a plaintext password takes as long as a hashed one.
        $verified = password_verify((string) $password, $hashed ? $stored : self::DUMMY_HASH);

        if ($stored === null || $password === null) {
            return false;
        }

        return $hashed ? $verified : hash_equals($stored, $password);
    }

    /**
     * A token lets the metrics cronjob bypass the login while auth is enabled.
     */
    private static function validToken(): bool {
        $token = trim((string) Config::get('authtoken', ''));

        if ($token === '' || $token === self::TOKEN_PLACEHOLDER || !isset($_GET['ajax'], $_GET['metrics'])) {
            return false;
        }

        $request_token = Http::server('HTTP_X_PCA_TOKEN', (string) Http::get('token', '', true));

        if (!hash_equals($token, $request_token)) {
            return false;
        }

        $allowed = ['ajax', 'metrics', 'dashboard', 'server', 'db', 'token'];
        $_GET = array_intersect_key($_GET, array_fill_keys($allowed, true));
        $_POST = [];
        $_FILES = [];

        return true;
    }
}
