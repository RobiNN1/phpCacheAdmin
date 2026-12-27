<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\OPCache;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RobiNN\Pca\Config;
use RobiNN\Pca\Csrf;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use Throwable;

trait OPCacheWarmup {
    private const WARMUP_MAX_FILES = 25_000;

    /**
     * @return array<string, mixed>
     */
    private function warmupTab(): array {
        $status = $this->status();

        if ($status === false) {
            return ['tab_error' => self::NOT_AVAILABLE];
        }

        $path = Http::post('warmup_path', '');
        $extensions = Http::post('warmup_ext', 'php');
        $result = [];

        if (isset($_POST['warmup'])) {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::alert('Invalid CSRF token.', 'error');
            } else {
                $result = $this->warmupPath($path, $extensions);

                if (isset($result['error'])) {
                    Helpers::alert((string) $result['error'], 'error');
                    $result = [];
                }
            }
        }

        return [
            'path'   => $path !== '' ? $path : Http::server('DOCUMENT_ROOT'),
            'ext'    => $extensions,
            'result' => $result,
        ];
    }

    /**
     * Compile files into OPcache without executing them.
     *
     * @return array<string, mixed>
     */
    public function warmupPath(string $path, string $extensions): array {
        $path = trim($path);

        if ($path === '') {
            return ['error' => 'Enter a directory or file path.'];
        }

        $real_path = realpath($path);

        if ($real_path === false || !is_readable($real_path) || !$this->warmupPathAllowed($real_path)) {
            return ['error' => 'The path is not readable or is outside the directories allowed by the "opcache.warmuppaths" option.'];
        }

        $files = $this->findFiles($real_path, $this->parseExtensions($extensions));

        if ($files === []) {
            return ['error' => 'No matching files found in: '.$real_path];
        }

        $compiled = 0;
        $cached = 0;
        $skipped = 0;
        $errors = [];

        foreach ($files as $file) {
            if (opcache_is_script_cached($file)) {
                $cached++;
                continue;
            }

            if ($this->isCommandLineScript($file)) {
                $skipped++;
                continue;
            }

            $error = $this->compileFile($file);

            if ($error === null) {
                $compiled++;
            } else {
                $errors[] = $file.' - '.$error;
            }
        }

        return [
            'path'     => $real_path,
            'total'    => count($files) - $skipped,
            'skipped'  => $skipped,
            'compiled' => $compiled,
            'cached'   => $cached,
            'failed'   => count($errors),
            'errors'   => array_slice($errors, 0, 50),
        ];
    }

    /**
     * OPcache does not know the #! line, such a file would be cached with it as an output, or not compiled at all with strict types.
     */
    private function isCommandLineScript(string $file): bool {
        return @file_get_contents($file, false, null, 0, 2) === '#!';
    }

    /**
     * A fatal error does not stop PHP here and cannot be caught, it is only printed.
     *
     * @return string|null The error.
     */
    private function compileFile(string $file): ?string {
        $display_errors = ini_set('display_errors', '1');
        $html_errors = ini_set('html_errors', '0');
        ob_start();

        try {
            $compiled = @opcache_compile_file($file);
            $error = 'OPcache refused the file.';
        } catch (Throwable $e) {
            $compiled = false;
            $error = $e->getMessage().' on line '.$e->getLine();
        } finally {
            $output = (string) ob_get_clean();
            ini_set('display_errors', (string) $display_errors);
            ini_set('html_errors', (string) $html_errors);
        }

        if ($compiled) {
            return null;
        }

        return preg_match('/Fatal error: +(.+) in .+ on line (\d+)/', $output, $match) === 1 ? $match[1].' on line '.$match[2] : $error;
    }

    /**
     * @return array<int, string>
     */
    private function warmupRoots(): array {
        $configured = array_filter((array) Config::get('opcache.warmuppaths', []), is_string(...));

        if ($configured === []) {
            $configured = [Http::server('DOCUMENT_ROOT')];
        }

        return array_values(array_filter(array_map(realpath(...), array_diff($configured, [''])), is_string(...)));
    }

    private function warmupPathAllowed(string $path): bool {
        foreach ($this->warmupRoots() as $root) {
            if ($path === $root || str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function parseExtensions(string $extensions): array {
        $parsed = array_filter(array_map(
            static fn (string $extension): string => strtolower(ltrim(trim($extension), '.')),
            explode(',', $extensions)
        ));

        return $parsed !== [] ? array_values($parsed) : ['php'];
    }

    /**
     * @param array<int, string> $extensions
     *
     * @return array<int, string>
     */
    private function findFiles(string $path, array $extensions): array {
        if (is_file($path)) {
            return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $extensions, true) ? [$path] : [];
        }

        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                $files[] = $file->getPathname();

                if (count($files) >= self::WARMUP_MAX_FILES) {
                    break;
                }
            }
        }

        sort($files);

        return $files;
    }
}
