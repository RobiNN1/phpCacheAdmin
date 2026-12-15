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
        'key', 'old_key', 'hash_key', 'stream_id', 'element', 'member', 'index', 'expire', 'ttl', 'namespace', 'channel',
        'kill_client', 'warmup_path', 'authuser', 'copy_to',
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
                'ip'        => $_SERVER['REMOTE_ADDR'] ?? null,
                'dashboard' => $dashboard,
                'server'    => $server !== null ? Helpers::getServerTitle($server) : null,
                'db'        => isset($_GET['db']) ? (int) $_GET['db'] : null,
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
        // The connection test sends the same request as saving, the next requests of a namespace delete continue it.
        if (isset($_GET['test']) || (isset($_GET['deletenamespace']) && (string) ($_POST['cursor'] ?? '0') !== '0')) {
            return null;
        }

        $name = null;

        foreach (self::GET_ACTIONS as $action) {
            // Opening the settings or the auth setup posts nothing, saving them does.
            $saves = !in_array($action, ['settings', 'authsetup'], true) || $_POST !== [];

            if (isset($_GET[$action]) && $saves) {
                $name = $action;
                break;
            }
        }

        foreach ($name === null ? self::POST_ACTIONS : [] as $action) {
            if (isset($_POST[$action])) {
                $name = $action;
                break;
            }
        }

        if ($name === null && isset($_FILES['import'])) {
            $name = 'import';
        }

        if ($name === null) {
            return null;
        }

        return ['action' => $name] + array_filter(self::details($name), static fn (mixed $value): bool => !in_array($value, [null, '', []], true));
    }

    /**
     * @return array<string, mixed>
     */
    private static function details(string $action): array {
        $details = array_map(strval(...), array_intersect_key(array_filter($_POST, is_scalar(...)), array_flip(self::FIELDS)));

        return $details + match ($action) {
                'delete' => ['keys' => self::deletedKeys()],
                'delete_matching' => ['filters' => array_filter(array_intersect_key($_GET, array_flip(['s', 'match', 'type', 'nf', 'noexp', 'expin', 'idle', 'minsize', 'maxsize'])), is_scalar(...))],
                'command' => ['command' => self::redact((string) ($_POST['command'] ?? ''))],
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
            $keys = json_decode((string) ($_POST['delete'] ?? ''), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $keys = null;
        }

        if (is_string($keys) || is_array($keys)) {
            return array_map(static fn (mixed $key): string => base64_decode((string) $key), (array) $keys);
        }

        return isset($_GET['key']) && is_string($_GET['key']) ? [$_GET['key']] : [];
    }

    /**
     * Passwords in console commands.
     */
    public static function redact(string $command): string {
        $command = preg_replace([
            '/^(\s*AUTH\s+).*$/is',                    // AUTH [user] pass
            '/(\bHELLO\b.*?\bAUTH\s+\S+\s+)\S+/is',    // HELLO 3 AUTH user pass
            '/(\bMIGRATE\b.*?\bAUTH\s+)\S+/is',        // MIGRATE ... AUTH pass
            '/(\bMIGRATE\b.*?\bAUTH2\s+\S+\s+)\S+/is', // MIGRATE ... AUTH2 user pass
            '/\b((?:requirepass|masterauth)\s+)\S+/i', // CONFIG SET requirepass pass
        ], '$1***', $command);

        // ACL SETUSER user on >pass #hash
        if (preg_match('/^\s*ACL\s+SETUSER\b/i', $command) === 1) {
            $command = preg_replace('/(?<=\s)([<>#!])\S+/', '$1***', $command);
        }

        return $command;
    }
}
