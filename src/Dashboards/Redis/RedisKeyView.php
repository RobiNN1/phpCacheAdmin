<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use JsonException;
use RobiNN\Pca\Config;
use RobiNN\Pca\Csrf;
use RobiNN\Pca\Dashboards\DashboardException;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\Paginator;
use RobiNN\Pca\Value;
use Throwable;

trait RedisKeyView {
    /**
     * Types the add form takes several items of at once.
     *
     * @var array<int, string>
     */
    private const MULTI_ITEM_TYPES = ['list', 'set', 'zset', 'hash', 'stream'];

    private int $string_preview_bytes = 1_048_576;

    /**
     * @throws Exception|Throwable
     */
    private function viewKey(): string {
        $key = Http::get('key', '', true);

        if (!$this->redis->exists($key)) {
            Http::redirect();
        }

        try {
            $type = $this->redis->getKeyType($key);
        } catch (DashboardException $e) {
            return htmlspecialchars($e->getMessage());
        }

        $this->deleteSubKeyAction($type, $key);
        $this->deleteKeyAction($key);
        $this->copyKeyAction($key);

        $ttl = $this->redis->ttl($key);

        $this->exportKeyAction($key, $ttl);

        $mode = Value::mode();

        $subsearch = (string) Http::get('subsearch', '', true);

        $view_data = match ($this->isTypeSupported($type) ? $type : null) {
            null => $this->unsupportedViewData($type),
            'list', 'zset', 'hash', 'set', 'stream', 'vectorset' => $this->collectionViewData($key, $type, $mode, $subsearch),
            'string' => $this->stringPreviewData($key, $mode),
            default => $this->stringViewData((string) $this->getAllKeyValues($type, $key), $mode),
        };

        return $this->template->render('partials/view_key', [
            'key'             => $key,
            'type'            => $type,
            'ttl'             => Format::seconds($ttl),
            'expires_at'      => $ttl > 0 ? Format::time(time() + $ttl) : '',
            'size'            => $this->isCommandSupported('MEMORY') ? Format::bytes($this->redis->size($key)) : '',
            'encoding'        => $this->redis->keyEncoding($key),
            'value_mode'      => $mode,
            'add_subkey_url'  => Http::queryString([], ['form' => 'new', 'key' => $key]),
            'edit_url'        => Http::queryString([], ['form' => 'edit', 'key' => $key]),
            'view_url'        => Http::queryString([], ['view' => 'key', 'key' => $key]),
            'copy_supported'  => $this->isCommandSupported('COPY'),
            'export_url'      => Http::queryString(['view', 'p', 'key'], ['export' => 'key']),
            'types'           => $this->typesTplOptions(),
            'subsearch_value' => $subsearch,
            'stream_groups'   => $type === 'stream' ? $this->streamGroupsInfo($key) : [],
            'vector_set'      => $type === 'vectorset' ? $this->vectorSetPanel($key) : [],
            ...$view_data,
        ]);
    }

    /**
     * @throws Exception
     */
    private function deleteSubKeyAction(string $type, string $key): void {
        if (!isset($_POST['deletesub'])) {
            return;
        }

        if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
            Helpers::alert('Invalid CSRF token.', 'error');

            return;
        }

        $subkey = (string) base64_decode(Http::post('item', ''));

        if (!$this->deleteSubKey($type, $key, $subkey, Http::post('checksum', ''))) {
            Helpers::formError('The list changed since you opened it, another item is at that index now. Nothing was removed.');

            return;
        }

        Http::redirect(['key', 'view', 'p', 'subsearch']);
    }

    /**
     * @throws Exception
     */
    private function deleteKeyAction(string $key): void {
        if (!isset($_POST['delete'])) {
            return;
        }

        if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
            Helpers::alert('Invalid CSRF token.', 'error');

            return;
        }

        $this->redis->del($key);
        Http::redirect();
    }

    private function copyKeyAction(string $key): void {
        if (!isset($_POST['copy_key'])) {
            return;
        }

        if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
            Helpers::alert('Invalid CSRF token.', 'error');

            return;
        }

        $target = (string) Http::post('copy_to', '');

        if ($this->copyKey($key, $target)) {
            Http::redirect([], ['view' => 'key', 'key' => $target]);
        }
    }

    /**
     * COPY with its TTL, never over an existing key.
     */
    public function copyKey(string $key, string $target): bool {
        if ($target === '' || $target === $key) {
            return Helpers::formError('Enter the name of the new key.');
        }

        try {
            if (!$this->redis->copyKey($key, $target)) {
                return Helpers::formError(Value::existsMessage($target));
            }
        } catch (Exception $e) {
            return Helpers::formError(str_contains($e->getMessage(), 'CROSSSLOT') ?
                'In a cluster both keys have to be in the same slot, give them the same hash tag, e.g. {user:1}:name.' : $e->getMessage());
        }

        return true;
    }

    /**
     * @throws Exception
     */
    private function exportKeyAction(string $key, int $ttl): void {
        if (!isset($_GET['export'])) {
            return;
        }

        Helpers::export(
            [['key' => $key, 'ttl' => $ttl]],
            $key,
            fn (string $key): ?string => isset(($dump = $this->redis->dumpKeys([$key]))[$key]) ? bin2hex($dump[$key]) : null
        );
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     * @throws Throwable
     */
    private function collectionViewData(string $key, string $type, string $mode, string $subsearch): array {
        ['offset' => $offset, 'per_page' => $per_page] = Paginator::current();
        $page = $this->collectionPage($type, $key, $offset, $per_page, $subsearch);
        $paginator = new Paginator($page['items'], [['view', 'key', 'pp', 'subsearch'], ['p' => '']], $page['matched']);

        return [
            'value'        => $this->formatViewItems($key, $page['items'], $type, $mode, $this->hashFieldTtls($key, $type, $page['items'])),
            'encode_fn'    => null,
            'formatted'    => null,
            'paginator'    => $paginator->render(),
            'total_items'  => $page['total'],
            'value_notice' => $page['complete'] ? '' : sprintf(
                'The search looked at the first %s of %s items, the rest were not searched.',
                Format::number($page['searched']),
                Format::number($page['total'])
            ),
        ];
    }

    /**
     * @param array<int, array{0: int|string, 1: mixed, 2: string}> $items
     *
     * @return array<string, int>
     *
     * @throws Exception
     */
    private function hashFieldTtls(string $key, string $type, array $items): array {
        if ($type !== 'hash' || $items === [] || !$this->supportsHashFieldTtl()) {
            return [];
        }

        return $this->redis->hashFieldTtl($key, array_map(static fn (array $item): string => (string) $item[0], $items));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function stringPreviewData(string $key, string $mode): array {
        $length = (int) $this->redis->strlen($key);

        if ($length <= $this->string_preview_bytes) {
            return $this->stringViewData((string) $this->redis->get($key), $mode);
        }

        $preview = (string) $this->redis->getRange($key, 0, $this->string_preview_bytes - 1);

        // Saving a preview would cut off the rest.
        return ['editable' => false, 'value_notice' => sprintf(
                'Only the first %s of %s are shown, Export has the whole value.',
                Format::bytes($this->string_preview_bytes),
                Format::bytes($length)
            )] + $this->stringViewData($preview, $mode);
    }

    /**
     * @return array<string, mixed>
     */
    private function unsupportedViewData(string $type): array {
        return [
                'unsupported'  => true,
                'value_notice' => sprintf('The value of the type "%s" cannot be shown or edited here. The key can be exported, copied or deleted.', $type),
            ] + $this->stringViewData('', Value::MODE_FORMATTED);
    }

    /**
     * The forms would replace a key of an unknown type with an empty string.
     */
    private function isTypeSupported(string $type): bool {
        return $type !== 'other' && in_array($type, $this->redis->data_types, true);
    }

    /**
     * @throws Exception
     */
    private function hasUnsupportedType(string $key): bool {
        try {
            return $key !== '' && $this->keyExists($key) && !$this->isTypeSupported($this->redis->getKeyType($key));
        } catch (DashboardException) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function stringViewData(string $value, string $mode): array {
        [$formatted_value, $encode_fn, $is_formatted] = Value::format($value, $mode);

        return [
            'value'       => $formatted_value,
            'encode_fn'   => $encode_fn,
            'formatted'   => $is_formatted,
            'editable'    => Value::isEditable($value, $encode_fn),
            'paginator'   => '',
            'total_items' => 0,
        ];
    }

    /**
     * Format view array items.
     *
     * @param array<int, array{0: int|string, 1: mixed, 2: string}> $value_items
     * @param array<string, int>                                    $field_ttls
     *
     * @return array<int, mixed>
     *
     * @throws Exception|Throwable
     */
    private function formatViewItems(string $key, array $value_items, string $type, string $mode = Value::MODE_FORMATTED, array $field_ttls = []): array {
        $items = [];

        foreach ($value_items as [$item_key, $item_value, $label]) {
            if ($type === 'vectorset') {
                $item_value = implode(', ', $this->redis->vectorEmbedding($key, (string) $item_key));
            }

            if (is_array($item_value)) {
                try {
                    $item_value = json_encode($item_value, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    $item_value = $e->getMessage();
                }
            }

            [$formatted_value, $encode_fn, $is_formatted] = Value::format($item_value, $mode);

            $items[] = [
                'key'       => $item_key,
                'value'     => $formatted_value,
                'encode_fn' => $encode_fn,
                'formatted' => $is_formatted,
                'editable'  => Value::isEditable((string) $item_value, $encode_fn),
                'size'      => strlen((string) $item_value),
                'ttl'       => $field_ttls[$item_key] ?? null,
                'sub_key'   => $label,
                // Detects a shifted list when deleting by index.
                'checksum'  => $type === 'list' ? sha1((string) $item_value) : '',
            ];
        }

        return $items;
    }

    /**
     * False when the key was not saved, the form then keeps what was typed.
     *
     * @throws Exception
     * @throws Throwable
     */
    public function saveKey(): bool {
        $old_key = (string) Http::get('key', '', true);
        $key = Value::postedName(Http::post('key', ''), $old_key);
        $type = Http::post('rtype', '');
        $checksum = Http::post('checksum', '');
        $stored = $checksum !== '' ? $this->storedValue($old_key) : '';

        if ($checksum !== '' && ($stored === null || $checksum !== Value::checksum($stored))) {
            return Helpers::formError(Value::changedMessage());
        }

        if ($key !== $old_key) {
            if ($this->keyExists($key)) {
                return Helpers::formError(Value::existsMessage($key));
            }

            $error = $old_key !== '' ? $this->renameError($old_key, $key) : null;

            if ($error !== null) {
                return Helpers::formError($error);
            }
        }

        $options = [
            'list_index' => Http::post('index', ''),
            'zset_score' => $this->zsetScore(Http::post('score', '0')),
            'hash_key'   => Value::postedName(Http::post('hash_key', ''), (string) Http::get('hash_key', '', true)),
            'hash_ttl'   => Http::post('hash_expire', ''),
            'stream_id'  => Http::post('stream_id', '*'),
            'element'    => Value::postedName(Http::post('element', ''), (string) Http::get('element', '', true)),
            'ttl'        => Http::post('expire', 0),
        ];

        $encoder = Http::post('encoder', '');
        $value = Value::posted(Http::post('value', ''), Value::converter((string) $stored, Http::get('encoder', 'none'), 'view'));
        $old_value = (string) Http::get($this->typesTplOptions()[$type]['param'] ?? '', '', true);
        $items = [[Value::converter($value, $encoder, 'save'), $old_value, $options]];

        foreach (in_array($type, self::MULTI_ITEM_TYPES, true) ? $this->moreItems() : [] as $item) {
            $items[] = [Value::converter($item['value'], $encoder, 'save'), '', [
                    // An explicit index is for the first item, the others are appended.
                    'list_index' => $options['list_index'] === '-1' ? '-1' : '',
                    'zset_score' => $this->zsetScore($item['score']),
                    'hash_key'   => $item['hash_key'],
                    'stream_id'  => $item['stream_id'] !== '' ? $item['stream_id'] : '*',
                ] + $options];
        }

        // Prepended one by one, the items would end up in reverse.
        if ($type === 'list' && $options['list_index'] === '-1') {
            $items = array_reverse($items);
        }

        try {
            foreach ($items as [$item_value, $item_old_value, $item_options]) {
                $this->store($type, $key, $item_value, $item_old_value, $item_options);
            }
        } catch (Exception $e) {
            // The form still edits the old key.
            if ($old_key !== '' && $key !== $old_key) {
                $this->redis->renameNx($key, $old_key);
            }

            return Helpers::formError('The key was not saved: '.$e->getMessage());
        }

        Http::redirect([], ['view' => 'key', 'key' => $key]);

        return true;
    }

    /**
     * Renames the key, null when it worked. RENAMENX also refuses a key created in the meantime, and in a cluster a name that
     * belongs to another slot.
     *
     * @throws Exception
     */
    private function renameError(string $old_key, string $key): ?string {
        try {
            $this->clearWriteError();

            // The phpredis cluster only warns about another slot, without an error to read.
            if (in_array(@$this->redis->renameNx($old_key, $key), [true, 1], true)) {
                return null;
            }

            $this->checkWrite();
        } catch (Exception $e) {
            return 'The key was not renamed: '.$e->getMessage();
        }

        return $this->keyExists($key) ? Value::existsMessage($key) : 'The key was not renamed, in a cluster both names must belong to the same slot.';
    }

    /**
     * The items added below the first one, see dashboards/redis/more_item.twig.
     *
     * @return array<int, array{value: string, score: string, hash_key: string, stream_id: string}>
     */
    private function moreItems(): array {
        $items = [];

        foreach (is_array($_POST['more'] ?? null) ? $_POST['more'] : [] as $item) {
            if (!is_array($item) || !is_string($item['value'] ?? null)) {
                continue;
            }

            $field = static fn (string $name, string $default): string => is_string($item[$name] ?? null) ? $item[$name] : $default;

            $items[] = [
                'value'     => Value::posted($item['value']),
                'score'     => $field('score', '0'),
                'hash_key'  => $field('hash_key', ''),
                'stream_id' => $field('stream_id', '*'),
            ];
        }

        return $items;
    }

    /**
     * @throws Exception
     */
    private function keyExists(string $key): bool {
        $exists = $this->redis->exists($key);

        return is_int($exists) ? $exists > 0 : $exists === true;
    }

    /**
     * As the edit form read it, null when the key is gone.
     *
     * @throws Exception|Throwable
     */
    private function storedValue(string $key): ?string {
        if ($key === '' || !$this->keyExists($key)) {
            return null;
        }

        return (string) $this->getKeyValue($this->redis->getKeyType($key), $key)[0];
    }

    /**
     * Add/edit a form.
     *
     * @throws Exception|Throwable
     */
    private function form(): string {
        $old_key = (string) Http::get('key', '', true);

        if ($this->hasUnsupportedType($old_key)) {
            return $this->template->render('components/alert', ['message' => 'A key of this type cannot be edited here.', 'alert_color' => 'error', 'inline' => true]);
        }

        $type = Http::post('rtype', 'string');
        $index = Http::post('index', '');
        $score = $this->zsetScore(Http::post('score', '0'));
        $hash_key = Http::post('hash_key', '');
        $expire = Http::post('expire', -1);
        $encoder = Http::get('encoder', 'none');
        $value = Http::post('value', '');
        $stream_id = Http::post('stream_id', '*');
        $checksum = '';

        // A refused save shows the form again with what was typed.
        $refused = false;

        if (isset($_POST['submit'])) {
            if (Csrf::validateToken(Http::post('csrf_token', ''))) {
                $refused = !$this->saveKey();
            } else {
                Helpers::alert('Invalid CSRF token.', 'error');
                $refused = true;
            }
        }

        $key = $refused || $old_key === '' ? Http::post('key', '') : $old_key;

        // edit|subkeys
        if ($old_key !== '' && $this->keyExists($old_key)) {
            try {
                $current_type = $this->redis->getKeyType($old_key);
            } catch (DashboardException $e) {
                Helpers::alert($e->getMessage(), 'error');
                $current_type = 'unknown';
            }

            if (!$refused) {
                $type = $current_type;
                $expire = $this->redis->ttl($old_key);
            }

            if (Http::get('form') === 'edit') {
                $current = $this->getKeyValue($current_type, $old_key);
                $checksum = Value::checksum($current[0]);

                if (!$refused) {
                    [$value, $index, $score, $hash_key, $stream_id] = $current;
                }
            }
        }

        $value = $refused ? $value : Value::converter((string) $value, $encoder, 'view'); // What was typed is decoded already.

        if (!Value::isEditable($value)) {
            return $this->template->render('components/alert', ['message' => Value::binaryMessage(), 'alert_color' => 'error', 'inline' => true]);
        }

        $hash_ttl_supported = $this->supportsHashFieldTtl();
        $hash_expire = $refused ? Http::post('hash_expire', -1) : -1;

        if (!$refused && $hash_ttl_supported && $hash_key !== '') {
            $hash_expire = $this->hashFieldTtl($key, (string) $hash_key);
        }

        return $this->template->render('dashboards/redis/form', [
            'key'                => $key,
            'old_key'            => $old_key,
            'value'              => $value,
            'checksum'           => $checksum,
            'types'              => $this->getAllTypes(),
            'type'               => $type,
            'index'              => $index,
            'score'              => $this->zsetScoreText($score),
            'hash_key'           => $hash_key,
            'hash_expire'        => $hash_expire,
            'hash_ttl_supported' => $hash_ttl_supported,
            'expire'             => $expire,
            'encoders'           => Config::getEncoders(),
            'encoder'            => $encoder,
            'stream_id'          => $stream_id,
            'element'            => (string) Http::get('element', Http::post('element', ''), true),
            'multi_item_types'   => Http::get('form') === 'edit' ? [] : self::MULTI_ITEM_TYPES,
            'more_items'         => $refused ? $this->moreItems() : [],
        ]);
    }

    /**
     * @throws Exception
     */
    private function hashFieldTtl(string $key, string $field): int {
        return $this->redis->hashFieldTtl($key, [$field])[$field] ?? -1;
    }
}
