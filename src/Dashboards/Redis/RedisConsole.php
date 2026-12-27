<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use RobiNN\Pca\Csrf;
use RobiNN\Pca\Dashboards\ConsoleTrait;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use Throwable;

trait RedisConsole {
    use ConsoleTrait;

    /**
     * Commands that would block the request, take over the connection, crash the server or run code on it.
     *
     * @var array<int, string>
     */
    private array $console_blocked = [
        'MONITOR', 'SUBSCRIBE', 'PSUBSCRIBE', 'SSUBSCRIBE', 'UNSUBSCRIBE', 'PUNSUBSCRIBE', 'SUNSUBSCRIBE',
        'SYNC', 'PSYNC', 'WAIT', 'WAITAOF', 'DEBUG', 'SHUTDOWN', 'CLIENT REPLY',
        'BLPOP', 'BRPOP', 'BLMOVE', 'BLMPOP', 'BRPOPLPUSH', 'BZPOPMIN', 'BZPOPMAX', 'BZMPOP',
        'XREAD', 'XREADGROUP',
        'EVAL', 'EVALSHA', 'EVAL_RO', 'EVALSHA_RO', 'FCALL', 'FCALL_RO', 'SCRIPT LOAD', 'FUNCTION LOAD',
        'FUNCTION RESTORE', 'MODULE LOAD', 'MODULE LOADEX', 'MODULE UNLOAD',
        'REPLICAOF', 'SLAVEOF', 'ADDREPLICAOF',
        'KEYDB.CRON', 'TFUNCTION', 'TFCALL', 'TFCALLASYNC', 'RG.PYEXECUTE', 'RG.JEXECUTE',
    ];

    /**
     * They can write a file anywhere on the server.
     *
     * @var array<int, string>
     */
    private array $console_blocked_configs = ['DIR', 'DBFILENAME'];

    /**
     * Blocked commands covered by a tab, the error points there.
     *
     * @var array<string, string>
     */
    private array $console_command_tabs = [
        'MONITOR'    => 'profiler',
        'SUBSCRIBE'  => 'pubsub',
        'PSUBSCRIBE' => 'pubsub',
        'SSUBSCRIBE' => 'pubsub',
    ];

    /**
     * Allowed commands that also have a formatted tab, linked after the output.
     *
     * @var array<string, string>
     */
    private array $console_command_views = [
        'SLOWLOG' => 'slowlog',
        'INFO'    => 'moreinfo',
    ];

    private function consoleAjax(): string {
        header('Content-Type: application/json');

        if (!$this->consoleEnabled()) {
            return Helpers::ajaxJson(['error' => 'The console is disabled.']);
        }

        try {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                return Helpers::ajaxJson(['error' => 'Invalid CSRF token.']);
            }

            if (isset($_GET['history'])) {
                return Helpers::ajaxJson(['history' => $this->getConsoleHistory()]);
            }

            $line = Http::post('command', '');
            $args = $this->parseCommandLine($line);

            if ($args === []) {
                return Helpers::ajaxJson(['error' => 'Empty command.']);
            }

            $this->storeConsoleCommand(trim($line));

            $blocked = $this->refusedCommand($args);

            if ($blocked !== null) {
                return Helpers::ajaxJson([
                    'error' => 'Command "'.$blocked.'" is not allowed in the console.',
                    ...$this->consoleTabHint($this->console_command_tabs, $args, 'Open the %s tab'),
                ]);
            }

            $output = $this->formatReply($this->redis->consoleCommand($args));

            return Helpers::ajaxJson([
                'output' => $output,
                ...$this->consoleTabHint($this->console_command_views, $args, 'See it formatted on the %s tab'),
            ]);
        } catch (Throwable $e) {
            return Helpers::ajaxJson(['error' => $e->getMessage()]);
        }
    }

    /**
     * CONFIG SET can change several parameters at once.
     *
     * @param array<int, string> $args
     */
    private function refusedCommand(array $args): ?string {
        // Older Redis versions stop reading the name at a null byte.
        $args = array_map(static fn (string $arg): string => explode("\0", $arg, 2)[0], $args);
        $blocked = $this->blockedCommand([...$this->console_blocked, ...$this->configuredBlockedCommands('redisoptions')], $args);

        if ($blocked !== null || strtoupper($args[0].' '.($args[1] ?? '')) !== 'CONFIG SET') {
            return $blocked;
        }

        foreach (array_chunk(array_slice($args, 2), 2) as [$parameter]) {
            if (in_array(strtoupper($parameter), $this->console_blocked_configs, true)) {
                return 'CONFIG SET '.$parameter;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function parseCommandLine(string $line): array {
        $args = [];
        $current = '';
        $has_token = false;
        $in_single = false;
        $in_double = false;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if ($in_double) {
                if ($char === '\\' && $i + 1 < $length) {
                    $next = $line[++$i];
                    $current .= ['n' => "\n", 'r' => "\r", 't' => "\t", '"' => '"', '\\' => '\\'][$next] ?? $next;
                } elseif ($char === '"') {
                    $in_double = false;
                } else {
                    $current .= $char;
                }
            } elseif ($in_single) {
                if ($char === "'") {
                    $in_single = false;
                } else {
                    $current .= $char;
                }
            } elseif ($char === '"') {
                $in_double = true;
                $has_token = true;
            } elseif ($char === "'") {
                $in_single = true;
                $has_token = true;
            } elseif ($char === ' ' || $char === "\t") {
                if ($has_token) {
                    $args[] = $current;
                    $current = '';
                    $has_token = false;
                }
            } else {
                $current .= $char;
                $has_token = true;
            }
        }

        if ($has_token) {
            $args[] = $current;
        }

        return $args;
    }

    private function formatReply(mixed $reply, int $indent = 0, bool $quote = false): string {
        $pad = str_repeat(' ', $indent);

        if ($reply === null || $reply === false) {
            return $pad.'(nil)';
        }

        if ($reply === true) {
            return $pad.'OK';
        }

        if (is_int($reply)) {
            return $pad.'(integer) '.$reply;
        }

        if (is_float($reply)) {
            return $pad.'(double) '.$reply;
        }

        if (is_array($reply)) {
            if ($reply === []) {
                return $pad.'(empty array)';
            }

            $lines = [];
            $index = 1;
            $width = strlen((string) count($reply));

            foreach ($reply as $key => $item) {
                $prefix = is_string($key) ? $key.') ' : str_pad((string) $index++, $width, ' ', STR_PAD_LEFT).') ';
                $formatted = $this->formatReply($item, $indent + strlen($prefix), true);
                // Keep the prefix on the same line as the (already indented) value.
                $lines[] = $pad.$prefix.substr($formatted, $indent + strlen($prefix));
            }

            return implode("\n", $lines);
        }

        $string = (string) $reply;

        return $pad.($quote ? '"'.addcslashes($string, "\0..\37\"\\").'"' : $string);
    }
}
