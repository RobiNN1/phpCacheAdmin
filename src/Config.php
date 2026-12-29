<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use Dotenv\Dotenv;
use JsonException;

class Config {
    /**
     * Config keys grouped per dashboard, addressable by ENV variables.
     *
     * @var array<int, string>
     */
    private const GROUPED = ['redis', 'memcached', 'apcu', 'opcache', 'remoteservers', 'defaulttabs'];

    /**
     * Options that are always strings, so a value like "123456", "1e5", "null" or "true" is not decoded as JSON.
     *
     * @var array<int, string>
     */
    private const STRING_KEYS = [
        'password', 'username', 'sentinelpassword', 'token', 'authtoken', 'hash', 'name', 'host', 'path', 'authfile',
        'sentinelmaster', 'scheme', 'url', 'separator', 'timeformat', 'timezone', 'decimalsep', 'thousandssep',
        'tmpdir', 'twigcache', 'metricsdir', 'pcapath', 'settingsfile',
    ];

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $config = null;

    /**
     * The config without the settings saved in the UI.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $base = null;

    private static ?string $config_path = null;

    public static function setConfigPath(string $path): void {
        self::$config_path = $path;
        self::$config = null;
        self::$base = null;
    }

    /**
     * This is intended for use in tests.
     */
    public static function reset(): void {
        self::$config = null;
        self::$base = null;
        self::$config_path = null;
    }

    /**
     * The config file with ENV variables, without the settings saved in the UI.
     *
     * @return array<string, mixed>
     */
    public static function base(): array {
        if (self::$base === null) {
            self::load();
        }

        return (array) self::$base;
    }

    /**
     * Load an .env file (requires vlucas/phpdotenv), real environment variables take precedence.
     */
    public static function loadDotenv(?string $path = null): void {
        if (!class_exists(Dotenv::class)) {
            return;
        }

        Dotenv::createUnsafeImmutable($path ?? __DIR__.'/..', '.env')->safeLoad();
    }

    /**
     * The file the configuration is written to, never the dist file that is only a fallback.
     */
    public static function file(): string {
        return self::$config_path ?? __DIR__.'/../config.php';
    }

    /**
     * Get a config value, grouped options use a dot, e.g. get('apcu.separator').
     *
     * @template Default
     *
     * @param Default $default
     *
     * @return mixed|Default
     */
    public static function get(string $key, $default = null): mixed {
        $config = self::$config ?? self::load();

        if (isset($config[$key])) {
            return $config[$key];
        }

        if (str_contains($key, '.')) {
            $value = $config;

            foreach (explode('.', $key) as $segment) {
                if (!is_array($value) || !isset($value[$segment])) {
                    return $default;
                }

                $value = $value[$segment];
            }

            return $value;
        }

        return $default;
    }

    /**
     * @return array<string, mixed>
     */
    private static function load(): array {
        // A missing custom path falls back to the defaults, not to another config.php.
        if (self::$config_path !== null && is_file(self::$config_path)) {
            $config = (array) require self::$config_path;
        } elseif (self::$config_path === null && is_file(__DIR__.'/../config.php')) {
            $config = (array) require __DIR__.'/../config.php';
        } elseif (is_file(__DIR__.'/../config.dist.php')) {
            $config = (array) require __DIR__.'/../config.dist.php';
        } else {
            exit('The configuration file is missing.');
        }

        $base = self::getEnvConfig($config);
        self::$base = $base;

        // Saved settings go over the config file, ENV variables are applied again so they still win.
        if (($base['settings'] ?? false) === true) {
            $saved = Settings::read(Settings::file($base));
            $base = $saved === [] ? $base : self::getEnvConfig(Settings::merge($config, $saved));
        }

        self::$config = $base;

        return $base;
    }

    /**
     * Get config from ENV variables with the PCA_ prefix, e.g. PCA_TIMEFORMAT or PCA_REDIS_1_HOST.
     *
     * @param array<string, mixed> $config The default config that will be merged with ENV.
     *
     * @return array<string, mixed>
     */
    private static function getEnvConfig(array $config): array {
        foreach (getenv() as $var => $value) {
            if (str_starts_with($var, 'PCA_')) {
                self::envVarToArray($config, $var, $value);
            }
        }

        // A variable without the server number (PCA_REDIS_HOST) is not a server.
        foreach (['redis', 'memcached'] as $list) {
            if (isset($config[$list])) {
                $config[$list] = array_filter((array) $config[$list], static fn (mixed $server, int|string $id): bool => is_int($id) && is_array($server), ARRAY_FILTER_USE_BOTH);
                ksort($config[$list]); // The variables come in any order.
            }
        }

        return $config;
    }

    private static function startsWithAny(string $name): bool {
        foreach (self::GROUPED as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Convert ENV variables to a config array.
     *
     * @param array<string, mixed> $array
     */
    private static function envVarToArray(array &$array, string $var, string $value): void {
        $lower_var = strtolower(substr($var, 4));
        $segments = explode('_', $lower_var);
        $last_key = end($segments);

        if (!in_array($last_key, self::STRING_KEYS, true) && json_validate($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                //
            }
        }

        // Grouped options, e.g. PCA_REDIS_1_HOST is $config['redis'][1]['host'], a name without a group stays at the top level.
        if (self::startsWithAny($lower_var)) {
            $keys = explode('_', $lower_var);
            $final_key = array_pop($keys);

            $current = &$array;

            foreach ($keys as $key) {
                if (!isset($current[$key]) || !is_array($current[$key])) {
                    $current[$key] = [];
                }

                $current = &$current[$key];
            }

            $current[$final_key] = $value;
        } else {
            // All other variables: PCA_AUTH_PASSWORD $config['auth_password']
            $array[$lower_var] = $value;
        }
    }

    /**
     * Get encoders.
     *
     * Used in forms.
     *
     * @return array<string, string>
     */
    public static function getEncoders(): array {
        $encoders = self::get('converters', []);

        if ($encoders === []) {
            return [];
        }

        $names = [...array_keys($encoders), 'none'];

        return array_combine($names, $names);
    }
}
