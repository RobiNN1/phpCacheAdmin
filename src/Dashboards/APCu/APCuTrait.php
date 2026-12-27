<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\APCu;

use APCUIterator;
use RobiNN\Pca\Config;
use RobiNN\Pca\Csrf;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\KeyNamespaces;
use RobiNN\Pca\Paginator;

trait APCuTrait {
    use APCuPanels;
    use APCuAnalysis;
    use APCuHealth;
    use APCuConfiguration;
    use APCuKeyView;
    use APCuKeysList;

    public function separator(): string {
        return (string) Config::get('apcu.separator', ':');
    }

    /**
     * @var array<string, string>
     */
    private array $tabs = [
        'keys'     => 'Keys',
        'analysis' => 'Analysis',
        'health'   => 'Health',
        'moreinfo' => 'More info',
    ];

    /**
     * Request the keys only for the tabs that show them.
     *
     * @return array<int, string>
     */
    private function keysFlag(): array {
        $tab = $this->currentTab();

        // The namespace view loads the keys by itself.
        if ($tab === 'keys' && KeyNamespaces::shown()) {
            return [];
        }

        return in_array($tab, ['keys', 'analysis'], true) ? ['keys'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function cacheInfo(): array {
        if ($this->remote === null) {
            return (array) apcu_cache_info(true);
        }

        return (array) ($this->remote->fetched('apcu')['cache_info'] ?? []);
    }

    /**
     * Including the block lists, for the fragmentation and the memory map. They are missing when they might not fit in the memory.
     *
     * @return array<string, mixed>
     */
    private function smaInfo(): array {
        if ($this->remote === null) {
            return apcu_sma_info(!$this->blocksFit((int) ($this->cacheInfo()['num_entries'] ?? 0), Format::iniSizeToBytes((string) ini_get('memory_limit'))));
        }

        return (array) ($this->remote->fetched('apcu')['sma_info'] ?? []);
    }

    /**
     * There can be a free block after every key, one takes about 470 bytes in PHP and the rest is needed to work with it.
     *
     * @param int $memory_limit In bytes, -1 is unlimited.
     */
    public function blocksFit(int $keys, int $memory_limit): bool {
        return $memory_limit <= 0 || $keys * 700 < $memory_limit - memory_get_usage();
    }

    /**
     * Null when the key expired in the meantime.
     */
    private function exportValue(string $key): ?string {
        $value = apcu_fetch($key, $exists);

        return $exists ? base64_encode(serialize($value)) : null;
    }

    /**
     * Entries with the fields of the key list, local or from the remote server.
     *
     * @param string|null $pattern A PCRE pattern the keys must match, matched by APCu itself on this server.
     *
     * @return APCUIterator|array<int, array<string, mixed>>
     */
    public function entries(?string $pattern = null): APCUIterator|array {
        if ($this->remote === null) {
            // Larger chunks than the default 100 lock the cache less often.
            return new APCUIterator($pattern, $this->entryFields(), 1000, APC_LIST_ACTIVE);
        }

        $entries = (array) ($this->remote->fetched('apcu')['keys'] ?? []);

        if ($pattern === null) {
            return $entries;
        }

        return array_values(array_filter($entries, static fn (array $item): bool => preg_match($pattern, (string) ($item['key'] ?? '')) === 1));
    }

    /**
     * Every field the key list and the filters read from an entry.
     */
    private function entryFields(): int {
        return APC_ITER_KEY | APC_ITER_TTL | APC_ITER_MEM_SIZE | APC_ITER_NUM_HITS | APC_ITER_ATIME | APC_ITER_CTIME;
    }

    public function apcuVersion(): string {
        return $this->remote !== null ? (string) ($this->remote->fetched('apcu')['version'] ?? '') : (string) phpversion('apcu');
    }

    /**
     * @return array<string, mixed>
     */
    private function moreinfoTab(): array {
        $info = $this->cacheInfo();

        foreach ($this->smaInfo() as $mem_name => $mem_value) {
            if (!is_array($mem_value)) {
                $info['memory'][$mem_name] = $mem_value;
            }
        }

        $info += $this->remote !== null ? ['ini_config' => (array) ($this->remote->fetched('apcu')['ini'] ?? [])] : Helpers::getExtIniInfo('apcu');

        return [
            'array'        => Helpers::convertTypesToString($info),
            'descriptions' => $this->configDescriptions(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function keysTab(): array {
        if (isset($_POST['submit_import_key']) && !$this->isRemote()) {
            if (Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::import(
                    static fn (string $key): bool => apcu_exists($key),
                    static function (string $key, string $value, int $ttl): bool {
                        $value = base64_decode($value);
                        $data = @unserialize($value, ['allowed_classes' => false]);

                        return ($data !== false || $value === serialize(false)) && apcu_store($key, $data, max(0, $ttl));
                    }
                );
            } else {
                echo Helpers::alert('Invalid CSRF token.', 'error');
            }
        }

        Helpers::importResultAlert();

        if (isset($_POST['delete_matching']) && !$this->isRemote()) {
            if (Csrf::validateToken(Http::post('csrf_token', ''))) {
                $this->deleteMatchingKeys();
            } else {
                Helpers::alert('Invalid CSRF token.', 'error');
            }
        }

        $filters = $this->keyFilters();

        if (KeyNamespaces::shown()) {
            $this->template->addGlobal('search_value', $filters->values['s']);
            KeyNamespaces::alertInvalidSearch($filters);

            return [
                'keys'        => [],
                'all_keys'    => (int) ($this->cacheInfo()['num_entries'] ?? 0),
                'paginator'   => '',
                'is_remote'   => $this->isRemote(),
                'key_filters' => $filters->view(null, ['nf' => 'Never hit'], null),
            ];
        }

        // The export needs every entry.
        if (!isset($_GET['export_btn']) && !$this->isRemote()) {
            $sort_column = (string) Http::get('sortcol', 'none');
            ['names' => $names, 'values' => $values] = $this->keyNames($sort_column);

            if ($this->filter_error !== null) {
                Helpers::alert($this->filter_error, 'error');
            }

            if ($sort_column === 'link_title') {
                $keys = Helpers::sortBeforePaginate($names, ['link_title' => true]);
            } elseif ($this->sortField($sort_column) !== null) {
                // Sorted positions turned back into names in place, to save memory.
                $keys = Helpers::sortBeforePaginate(array_keys($values), [$sort_column => static fn (int $i): int => $values[$i]]);
                unset($values);

                foreach ($keys as $position => $i) {
                    $keys[$position] = $names[$i];
                }
            } else {
                $keys = $names;
            }

            unset($names, $values);
            $matching = count($keys);
            $paginator = new Paginator($keys, [['pp', 'view', ...$filters->params()], ['p' => '']]);
            $paginated_keys = $this->entriesOf($paginator->getPaginated());
        } else {
            $keys = $this->getAllKeys();

            if ($this->filter_error !== null) {
                Helpers::alert($this->filter_error, 'error');
            }

            if (isset($_GET['export_btn']) && !$this->isRemote()) {
                $export_keys = array_map(static fn (array $item): array => [
                    'key'  => $item['key'],
                    'info' => ['ttl' => (int) ($item['ttl'] ?? 0) > 0 ? max(1, (int) $item['creation_time'] + (int) $item['ttl'] - time()) : 0],
                ], $keys);

                Helpers::export($export_keys, 'apcu_backup', $this->exportValue(...));
            }

            $keys = Helpers::sortBeforePaginate($keys, [
                'link_title'         => static fn (array $item): string => (string) ($item['key'] ?? ''),
                'bytes_size'         => static fn (array $item): int => (int) ($item['mem_size'] ?? 0),
                'number_hits'        => static fn (array $item): int => (int) ($item['num_hits'] ?? 0),
                'timediff_last_used' => static fn (array $item): int => (int) ($item['access_time'] ?? 0),
                'time_created'       => static fn (array $item): int => (int) ($item['creation_time'] ?? 0),
                'ttl'                => static fn (array $item): int => (int) ($item['ttl'] ?? 0),
            ]);

            $matching = count($keys);
            $paginator = new Paginator($keys, [['pp', 'view', ...$filters->params()], ['p' => '']]);
            $paginated_keys = $paginator->getPaginated();
        }

        if (Http::get('view', Config::get('listview', 'table')) === 'tree') {
            $keys_to_display = $this->keysTreeView($paginated_keys);
        } else {
            $keys_to_display = $this->keysTableView($paginated_keys);
        }

        unset($keys, $paginated_keys);

        $info = $this->cacheInfo();

        return [
            'keys'        => $keys_to_display,
            'all_keys'    => (int) $info['num_entries'],
            'paginator'   => $paginator->render(),
            'view_key'    => $this->isRemote() ? null : Http::queryString([], ['view' => 'key', 'key' => '__key__']),
            'is_remote'   => $this->isRemote(),
            'key_filters' => $filters->view($matching, ['nf' => 'Never hit'], $this->isRemote() ? null : 'Delete'),
        ];
    }

    private function mainDashboard(): string {
        // pca-remote.php never returns the values, so there is no key view or form.
        $routes = $this->isRemote() ? [] : [
            'view,key' => $this->viewKey(...),
            'form'     => $this->form(...),
        ];

        return Helpers::route($routes, fn (): string => $this->renderTab(match ($this->currentTab()) {
            'keys' => $this->keysTab(),
            'analysis' => $this->analysisTab(),
            'health' => ['data' => $this->healthTab(), 'tpl' => 'partials/health'],
            'moreinfo' => ['data' => $this->moreinfoTab(), 'tpl' => 'partials/info_table'],
            default => [],
        }));
    }
}
