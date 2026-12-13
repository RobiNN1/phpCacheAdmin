<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards;

use RobiNN\Pca\Http;

/**
 * Counters per second since the previous refresh of a page, e.g. the Commands tabs.
 */
trait CounterRates {
    /**
     * The previous sample is kept in the session, so every viewer gets the rate over their own refresh interval.
     *
     * @param array<string, int> $counts
     *
     * @return array<string, float>|null null on the first refresh
     */
    private function sessionRates(string $session_key, array $counts, int $uptime): ?array {
        $now = microtime(true);
        $previous = null;

        if (!headers_sent()) {
            Http::startSession();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $previous = is_array($_SESSION[$session_key] ?? null) ? $_SESSION[$session_key] : null;
        }

        [$rates, $baseline] = $this->ratesSince($counts, $uptime, $previous, $now);

        if ($baseline && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[$session_key] = ['time' => $now, 'uptime' => $uptime, 'counts' => $counts, 'rates' => $rates];
        }

        return $rates;
    }

    /**
     * Per second since the previous sample.
     *
     * @param array<string, int>        $counts
     * @param array<string, mixed>|null $previous The previous sample: time, uptime, counts and the rates computed then.
     *
     * @return array{0: array<string, float>|null, 1: bool} The rates (null without anything to compare with)
     *                                                       and whether this sample becomes the next baseline.
     */
    public function ratesSince(array $counts, int $uptime, ?array $previous, float $now): array {
        // A restart resets the counters, the difference would be wrong.
        if ($previous === null || $uptime < (int) ($previous['uptime'] ?? PHP_INT_MAX)) {
            return [null, true];
        }

        $elapsed = $now - (float) ($previous['time'] ?? 0);

        // E.g. a refresh right after the page has loaded, too soon to measure, the last rates still hold.
        if ($elapsed < 1) {
            $rates = $previous['rates'] ?? null;

            return [is_array($rates) ? array_map(floatval(...), $rates) : null, false];
        }

        $rates = [];

        foreach ($counts as $name => $count) {
            $rates[$name] = max(0, $count - (int) ($previous['counts'][$name] ?? $count)) / $elapsed;
        }

        return [$rates, true];
    }
}
