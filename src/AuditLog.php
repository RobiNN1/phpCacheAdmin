<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use JsonException;

/**
 * One JSON line per requested change (the 'auditlog' option), who asked for it and what it was, never the values.
 */
class AuditLog {
    /**
     * Actions in the query string.
     *
     * @var array<int, string>
     */
    private const GET_ACTIONS = ['delete', 'deleteall', 'deletenamespace', 'settings', 'authsetup'];

    /**
     * Actions in the POST data.
     *
     * @var array<int, string>
     */
    private const POST_ACTIONS = [
        'submit', 'submit_import_key', 'delete', 'deletesub', 'delete_matching', 'change_ttl', 'copy_key', 'kill_client',
        'publish', 'command', 'warmup', 'save', 'resetlog', 'save_latency', 'reset_latency',
    ];

    /**
     * Request fields worth knowing, values and passwords are left out.
     *
     * @var array<int, string>
     */
    private const FIELDS = [
        'key', 'hash_key', 'stream_id', 'element', 'member', 'index', 'expire', 'ttl', 'namespace', 'channel',
        'kill_client', 'warmup_path', 'authuser', 'copy_to',
    ];

    /**
     * The value follows in CONFIG SET and SENTINEL SET.
     *
     * @var array<int, string>
     */
    private const PASSWORDS = [
        'REQUIREPASS', 'MASTERAUTH', 'PRIMARYAUTH', 'AUTH-PASS', 'SENTINEL-PASS', 'TLS-KEY-FILE-PASS', 'TLS-CLIENT-KEY-FILE-PASS',
    ];

    /**
     * @param array<string, mixed>|null $server
     */
    public static function record(string $dashboard, ?array $server): void {
        $file = (string) Config::get('auditlog', '');
        $action = self::action();

        if ($file === '' || $action === null) {
            return;
        }

        $entry = [
                'time'      => date(DATE_ATOM),
                'user'      => Auth::user(),
                'ip'        => Http::server('REMOTE_ADDR') ?: null,
                'dashboard' => $dashboard,
                'server'    => $server !== null ? Helpers::getServerTitle($server) : null,
                'db'        => isset($_GET['db']) ? Http::get('db', 0) : null,
            ] + $action;

        try {
            $line = json_encode(array_filter($entry, static fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $e) {
            error_log('phpCacheAdmin: an audit log entry could not be encoded, '.$e->getMessage());

            return;
        }

        if (@file_put_contents($file, $line."\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('phpCacheAdmin: the audit log '.$file.' is not writable.');
        }
    }

    /**
     * The change the request asks for, null when it changes nothing.
     *
     * @return array<string, mixed>|null
     */
    public static function action(): ?array {
        $names = [];

        foreach (self::GET_ACTIONS as $action) {
            $saves = !in_array($action, ['settings', 'authsetup'], true) || $_POST !== [];

            if (isset($_GET[$action]) && $saves) {
                $names[] = $action === 'settings' && isset($_GET['test']) ? 'settings_test' : $action;
            }
        }

        foreach (self::POST_ACTIONS as $action) {
            if (isset($_POST[$action])) {
                $names[] = $action;
            }
        }

        if ($names === [] && isset($_FILES['import'])) {
            $names[] = 'import';
        }

        if ($names === []) {
            return null;
        }

        // All of them, one must not hide another.
        $names = array_values(array_unique($names));
        $details = array_merge(...array_map(self::details(...), $names));

        return ['action' => implode(', ', $names)] + array_filter($details, static fn (mixed $value): bool => !in_array($value, [null, '', []], true));
    }

    /**
     * @return array<string, mixed>
     */
    private static function details(string $action): array {
        $details = array_map(strval(...), array_intersect_key(array_filter($_POST, is_scalar(...)), array_flip(self::FIELDS)));

        return $details + match ($action) {
                'submit' => ['old_key' => Http::get('key', '', true)],
                'deletesub' => ['item' => (string) base64_decode(Http::post('item', ''))],
                'delete' => ['keys' => self::deletedKeys()],
                'delete_matching' => ['filters' => array_filter(array_intersect_key($_GET, array_flip(['s', 'match', 'type', 'nf', 'noexp', 'expin', 'idle', 'minsize', 'maxsize'])), is_scalar(...))],
                'command' => ['command' => self::redact(Http::post('command', ''))],
                'settings_test' => ['address' => self::testedAddress()],
                'import' => ['file' => is_array($_FILES['import']) ? (string) ($_FILES['import']['name'] ?? '') : null],
                default => [],
            };
    }

    /**
     * The key list posts base64 keys as JSON, the key view an empty delete with the key in the URL.
     *
     * @return array<int, string>
     */
    private static function deletedKeys(): array {
        try {
            $keys = json_decode(Http::post('delete', ''), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $keys = null;
        }

        if (is_string($keys) || is_array($keys)) {
            return array_map(base64_decode(...), array_values(array_filter((array) $keys, is_string(...))));
        }

        $key = (string) Http::get('key', '', true);

        return $key !== '' ? [$key] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function testedAddress(): array {
        $server = Helpers::jsonArray(Http::post('settings', ''), 16)['server'] ?? [];
        $address = is_array($server) ? array_intersect_key($server, array_flip(['host', 'port', 'path', 'nodes', 'sentinels', 'url'])) : [];

        if (is_string($address['url'] ?? null)) {
            $address['url'] = preg_replace('~//[^/]*@~', '//', $address['url']);
        }

        return array_filter($address, static fn (mixed $value): bool => !in_array($value, [null, ''], true));
    }

    /**
     * Passwords in console commands, quoted the same way as the console reads them.
     */
    public static function redact(string $command): string {
        if (preg_match_all('/\s+|(?:"(?:\\\\[\\\\"]|[^"])*+"?|\'[^\']*+\'?|[^\s"\'])++/', $command, $matches) === false) {
            return '***';
        }

        $parts = $matches[0];
        $names = [];

        foreach ($parts as $i => $part) {
            if (ctype_space($part)) {
                continue;
            }

            $name = strtoupper(str_replace(['"', "'", '\\'], '', $part));
            $names[] = $name;

            if ($names[0] === 'AUTH' && count($names) > 1) {
                return implode('', array_slice($parts, 0, $i)).'***';
            }

            if (count($names) > 3 && $names[0] === 'ACL' && $names[1] === 'SETUSER' && strpbrk($name[0] ?? '', '<>#!') !== false) {
                $parts[$i] = $name[0].'***';
            } elseif (self::isPassword($names)) {
                $parts[$i] = '***';
            }
        }

        return implode('', $parts);
    }

    /**
     * @param array<int, string> $names The last one is checked.
     */
    private static function isPassword(array $names): bool {
        $count = count($names);
        $previous = $names[$count - 2] ?? '';
        $user = $names[$count - 3] ?? '';

        return in_array($previous, self::PASSWORDS, true) ||
            ($names[0] === 'MIGRATE' && ($previous === 'AUTH' || $user === 'AUTH2')) ||
            ($names[0] === 'HELLO' && $user === 'AUTH');
    }
}
