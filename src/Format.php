<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

class Format {
    public static function bytes(int $bytes, int $decimals = 2): string {
        if ($bytes >= 1_099_511_627_776) {
            return sprintf('%sTB', self::number($bytes / 1_099_511_627_776, $decimals));
        }

        if ($bytes >= 1_073_741_824) {
            return sprintf('%sGB', self::number($bytes / 1_073_741_824, $decimals));
        }

        if ($bytes >= 1_048_576) {
            return sprintf('%sMB', self::number($bytes / 1_048_576, $decimals));
        }

        if ($bytes >= 1024) {
            return sprintf('%sKB', self::number($bytes / 1024, $decimals));
        }

        return sprintf('%sB', self::number($bytes));
    }

    /**
     * @link https://www.php.net/manual/en/faq.using.php#faq.using.shorthandbytes
     */
    public static function iniSizeToBytes(string $ini_size): int {
        $unit = strtoupper(substr($ini_size, -1));

        // Values without a shorthand suffix are plain bytes.
        if (!in_array($unit, ['K', 'M', 'G'], true)) {
            return (int) $ini_size;
        }

        $size = (int) substr($ini_size, 0, -1);

        return match ($unit) {
            'K' => $size * 1024,
            'M' => $size * 1024 * 1024,
            'G' => $size * 1024 * 1024 * 1024,
        };
    }

    /**
     * @param int|null $units Only this many of the largest units, e.g. 2 gives "4 days 17 hours" instead of "4 days 17 hours 5 minutes 9 seconds".
     */
    public static function seconds(int $time, bool $show_seconds = true, ?int $units = null): string {
        if ($time === -1) {
            return (string) $time;
        }

        $seconds_in_minute = 60;
        $seconds_in_hour = 60 * $seconds_in_minute;
        $seconds_in_day = 24 * $seconds_in_hour;

        $days = floor($time / $seconds_in_day);

        $hour_seconds = $time % $seconds_in_day;
        $hours = floor($hour_seconds / $seconds_in_hour);

        $minute_seconds = $hour_seconds % $seconds_in_hour;
        $minutes = floor($minute_seconds / $seconds_in_minute);

        $remaining_seconds = $minute_seconds % $seconds_in_minute;
        $seconds = ceil($remaining_seconds);

        $sections = [
            'day'    => (int) $days,
            'hour'   => (int) $hours,
            'minute' => (int) $minutes,
            'second' => (int) $seconds,
        ];

        if (!$show_seconds) {
            unset($sections['second']);
        }

        $time_parts = [];

        foreach ($sections as $name => $value) {
            if ($value > 0) {
                $time_parts[] = $value.' '.$name.($value === 1 ? '' : 's');
            }
        }

        if ($time_parts !== []) {
            return implode(' ', $units !== null ? array_slice($time_parts, 0, max(1, $units)) : $time_parts);
        }

        return $show_seconds ? '0 seconds' : 'less than a minute';
    }

    public static function time(int $time): string {
        if ($time === 0) {
            return 'Never';
        }

        static $timezone = null;

        $format = Config::get('timeformat', 'd. m. Y H:i:s');

        try {
            $timezone ??= new DateTimeZone(Config::get('timezone', date_default_timezone_get()));

            return (new DateTimeImmutable('@'.$time))->setTimezone($timezone)->format($format);
        } catch (Exception) {
            return date($format, $time);
        }
    }

    public static function timeDiff(int $from, ?int $to = null): string {
        if ($from <= 0) {
            return 'Never';
        }

        $units = [
            'year'   => 365 * 24 * 60 * 60,
            'month'  => 30 * 24 * 60 * 60,
            'week'   => 7 * 24 * 60 * 60,
            'day'    => 24 * 60 * 60,
            'hour'   => 60 * 60,
            'minute' => 60,
            'second' => 1,
        ];

        $diff = ($to ?? time()) - $from;

        foreach ($units as $name => $seconds) {
            if ($diff >= $seconds) {
                $value = round($diff / $seconds);

                return sprintf('%d %s%s ago', $value, $name, $value > 1 ? 's' : '');
            }
        }

        return '1 second ago';
    }

    /**
     * All digits, a cast rounds to 14 of them. INF stays as a word.
     */
    public static function exact(float $number): string {
        $text = var_export($number, true);

        return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
    }

    public static function number(float $number, int $decimals = 0): string {
        return number_format(
            $number,
            $decimals,
            Config::get('decimalsep', ','),
            Config::get('thousandssep', ' ')
        );
    }
}
