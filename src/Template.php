<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use Exception;
use LogicException;
use RuntimeException;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Extension\DebugExtension;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

class Template {
    private static ?Template $instance = null;

    private ?Environment $twig = null;

    /**
     * All global names must be registered before the first render, Twig cannot add them later.
     *
     * @var array<string, bool|int|string>
     */
    private array $globals = [
        'modals'          => '',
        'current'         => '',
        'readonly'        => false,
        'server_readonly' => false,
        'server_color'    => '',
        'server_name'     => '',
        'title_server'    => '',
        'alerts'          => '',
        'side'            => '',
        'servers'         => '',
        'search_value'    => '',
        'separator'       => '',
        'sortdir'         => '',
        'sortcol'         => '',
        'page_sort_only'  => false,
    ];

    /**
     * @var array<string, string>
     */
    private array $paths = [];

    public function __construct() {
        self::$instance = $this;

        $app_version = Admin::VERSION;
        $cache_dir = Config::get('twigcache', __DIR__.'/../tmp/twig');
        $version_file = $cache_dir.'/app_version.txt';

        $saved_version = file_exists($version_file) ? file_get_contents($version_file) : '';

        if ($app_version !== $saved_version) {
            $this->clearTwigCache($cache_dir);

            if (!Helpers::makeDir($cache_dir)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $cache_dir));
            }

            file_put_contents($version_file, $app_version);
        }
    }

    public static function get(): self {
        return self::$instance ?? new self();
    }

    private function clearTwigCache(string $target_dir): void {
        if (!is_dir($target_dir)) {
            return;
        }

        $directory_files = array_diff(scandir($target_dir), ['.', '..']);

        foreach ($directory_files as $file_item) {
            $file_path = $target_dir.DIRECTORY_SEPARATOR.$file_item;
            is_dir($file_path) ? $this->clearTwigCache($file_path) : unlink($file_path);
        }

        rmdir($target_dir);
    }

    /**
     * Add a global Twig variable.
     */
    public function addGlobal(string $name, mixed $value): void {
        if ($name === 'modals') {
            $this->globals[$name] .= $value;
        } else {
            $this->globals[$name] = $value;
        }
    }

    /**
     * Add a path with templates.
     *
     * @link         https://twig.symfony.com/doc/3.x/api.html#built-in-loaders
     * @noinspection PhpUnused
     */
    public function addPath(string $namespace, string $path): void {
        $this->paths[$namespace] = $path;
        $this->twig = null;
    }

    private function initTwig(): Environment {
        $loader = new FilesystemLoader(__DIR__.'/../templates');
        $twig = new Environment($loader, [
            'cache' => Config::get('twigcache', __DIR__.'/../tmp/twig'),
            'debug' => Config::get('debug', false), // Also turns on auto_reload, so template edits are picked up.
        ]);

        foreach ($this->paths as $namespace => $path) {
            try {
                if ($path = realpath($path)) {
                    $loader->addPath($path, $namespace);
                }
            } catch (LoaderError $e) {
                echo $e->getMessage();
            }
        }

        if (Config::get('debug', false)) {
            $twig->addExtension(new DebugExtension());
        }

        $twig->addFunction(new TwigFunction('svg', Helpers::svg(...), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('add_global', $this->addGlobal(...), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('link', Http::queryString(...), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('get', Http::get(...)));
        $twig->addFunction(new TwigFunction('config', Config::get(...)));
        $twig->addFunction(new TwigFunction('is_numeric', is_numeric(...)));
        $twig->addFunction(new TwigFunction('cronjob_url', Helpers::cronjobUrl(...)));

        $twig->addFunction(new TwigFunction('asset', static function (string $file): string {
            $full_path = __DIR__.'/../'.$file;
            $version = is_file($full_path) ? substr((string) hash_file('xxh3', $full_path), 0, 8) : Admin::VERSION;

            return Config::get('pcapath', '').$file.'?v='.$version;
        }));

        $twig->addFilter(new TwigFilter('space', static function (?string $value, bool $right = false): string {
            $right_side = $right ? $value.' ' : ' '.$value;

            return $value !== null && $value !== '' ? $right_side : '';
        }, ['is_safe' => ['html']]));

        $twig->addFilter(new TwigFilter('number', Format::number(...)));
        $twig->addFilter(new TwigFilter('bytes', Format::bytes(...)));
        $twig->addFilter(new TwigFilter('time', Format::time(...)));
        $twig->addFilter(new TwigFilter('timediff', Format::timeDiff(...)));
        $twig->addFilter(new TwigFilter('seconds', Format::seconds(...)));
        $twig->addFilter(new TwigFilter('base64', static fn (string $string): string => base64_encode($string)));
        $twig->addFilter(new TwigFilter('snake_case', Helpers::snakeCase(...)));

        $twig->addGlobal('ajax_panels', false);
        $twig->addGlobal('csrf', Csrf::generateToken());
        $twig->addGlobal('nonce', Http::nonce());

        foreach ($this->globals as $name => $value) {
            $twig->addGlobal($name, $value);
        }

        return $twig;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $tpl, array $data = [], bool $string = false): string {
        $twig = $this->twig ??= $this->initTwig();

        try {
            foreach ($this->globals as $name => $value) {
                $twig->addGlobal($name, $value);
            }
        } catch (LogicException) {
            // A global name not known at init time appeared, rebuild the environment with it registered.
            $twig = $this->initTwig();
            $this->twig = $twig;
        }

        try {
            if ($string) {
                return $twig->createTemplate($tpl)->render($data);
            }

            return $twig->render($tpl.'.twig', $data);
        } catch (Exception $e) {
            $message = $e->getMessage().' in '.$e->getFile().' at line: '.$e->getLine();

            if (!Config::get('debug', false)) {
                error_log('phpCacheAdmin template error: '.$message);

                return 'Template error, see the PHP error log for details. Set "debug" to true in the configuration to show it here.';
            }

            return $message;
        }
    }
}
