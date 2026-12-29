<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Memcached;

use RobiNN\Pca\Config;
use RobiNN\Pca\Csrf;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use RobiNN\Pca\Http;
use RobiNN\Pca\Value;

trait MemcachedKeyView {
    /**
     * @throws MemcachedException
     */
    private function viewKey(): string {
        $key = Http::get('key', '', true);

        // Read once with all metadata, it does not bump the key in the LRU or mark it as fetched.
        $item = $this->memcached->getItem($key);

        if ($item === null) {
            Http::redirect();

            return '';
        }

        $ttl = $item['exp'] === 0 ? -1 : $item['exp'];

        if (isset($_GET['export'])) {
            Helpers::export(
                [['key' => rawurlencode($key), 'ttl' => $ttl]], // the import decodes it
                $key,
                fn (string $key): ?array => $this->exportValue(rawurldecode($key))
            );
        }

        if (isset($_POST['delete'])) {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::alert('Invalid CSRF token.', 'error');
            } else {
                $this->memcached->delete($key);
                Http::redirect();
            }
        }

        if (isset($_POST['change_ttl'])) {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::alert('Invalid CSRF token.', 'error');
            } else {
                $this->memcached->touch($key, max(0, Http::post('ttl', 0)));
                Http::redirect([], ['view' => 'key', 'key' => $key]);
                $item = $this->memcached->getItem($key) ?? $item;
                $ttl = $item['exp'] === 0 ? -1 : $item['exp'];
            }
        }

        $value = $item['value'];
        $flags = $this->usesExtension() ? 0 : $item['flags'];
        $decompressed = MemcachedFlags::decompress($value, $flags);

        $mode = Value::mode();

        // Raw and hex show the bytes as stored.
        [$formatted_value, $encode_fn, $is_formatted] = Value::format($mode === Value::MODE_FORMATTED ? ($decompressed ?? $value) : $value, $mode);
        $editable = Value::isEditable($decompressed ?? $value, $encode_fn);

        return $this->template->render('partials/view_key', [
            'key'        => $key,
            'value'      => $formatted_value,
            'ttl'        => match (true) {
                $ttl > 0 => Format::seconds($ttl),
                $ttl === -1 => -1, // the template shows "Doesn't expire"
                default => null,
            },
            'expires_at' => $ttl > 0 ? Format::time(time() + $ttl) : null,
            'size'       => Format::bytes($item['size']),
            'meta'       => $this->keyViewMeta($item, $flags),
            'ttl_form'   => true,
            'encode_fn'  => $encode_fn,
            'formatted'  => $is_formatted,
            'value_mode' => $mode,
            'editable'   => $editable,
            'edit_url'   => Http::queryString([], ['form' => 'edit', 'key' => $key]),
            'view_url'   => Http::queryString([], ['view' => 'key', 'key' => $key]),
            'export_url' => Http::queryString(['view', 'p', 'key'], ['export' => 'key']),
        ]);
    }

    /**
     * Badges shown next to the TTL and size.
     *
     * @param array<string, mixed> $item
     *
     * @return array<int, array{label: string, value: string, title?: string, color?: string}>
     */
    private function keyViewMeta(array $item, int $flags): array {
        $meta = [];

        if ($item['la'] !== null) {
            $meta[] = ['label' => 'Last used', 'value' => $item['la'] === 0 ? 'just now' : Format::seconds($item['la']).' ago'];
        }

        if ($item['fetch'] !== null) {
            $meta[] = [
                'label' => 'Fetched',
                'value' => $item['fetch'] ? 'Yes' : 'Never',
                'title' => $item['fetch'] ? 'The key was read since it was stored.' : 'Nobody has read the key since it was stored.',
                'color' => $item['fetch'] ? 'green' : 'orange',
            ];
        }

        if ($item['flags'] !== 0) {
            $notes = MemcachedFlags::describe($flags);
            $meta[] = [
                'label' => 'Flags',
                'value' => $notes !== [] ? $item['flags'].' · '.implode(', ', $notes) : (string) $item['flags'],
                'title' => $notes !== [] ? 'As the PHP memcached extension sets them.' : 'Client flags set by the client library.',
                'color' => 'purple',
            ];

            if (MemcachedFlags::isCompressed($flags) && MemcachedFlags::decompress($item['value'], $flags) === null) {
                $meta[] = ['label' => 'Compression', 'value' => 'cannot be decompressed', 'color' => 'red'];
            }
        }

        if ($item['cas'] !== null) {
            $meta[] = ['label' => 'CAS', 'value' => (string) $item['cas']];
        }

        return $meta;
    }

    /**
     * False when the key was not saved, the form then keeps what was typed.
     *
     * @throws MemcachedException
     */
    public function saveKey(): bool {
        $old_key = (string) Http::get('key', '', true);
        $key = Value::postedName(Http::post('key', ''), $old_key);
        $expire = Http::post('expire', 0);
        $checksum = Http::post('checksum', '');
        $flags = $this->usesExtension() ? 0 : max(0, min(Http::post('flags', 0), 4_294_967_295));

        if (($key === '' || $key !== $old_key) && (preg_match('/^[^\s\x00-\x1f]+$/D', $key) !== 1 || strlen($key) > PHPMem::MAX_KEY_LENGTH)) {
            return Helpers::formError(sprintf('The key can have at most %d bytes, without spaces and control characters.', PHPMem::MAX_KEY_LENGTH));
        }

        $old_item = $checksum !== '' ? $this->memcached->getItem($old_key) : null;

        if ($checksum !== '' && ($old_item === null || $checksum !== Value::checksum($old_item['value']))) {
            return Helpers::formError(Value::changedMessage());
        }

        // New and renamed keys.
        if ($key !== $old_key && $this->memcached->exists($key)) {
            return Helpers::formError(Value::existsMessage($key));
        }

        $old_value = $old_item !== null ? MemcachedFlags::decompress($old_item['value'], $old_item['flags']) ?? $old_item['value'] : '';
        $value = Value::posted(Http::post('value', ''), Value::converter($old_value, Http::get('encoder', 'none'), 'view'));
        $value = Value::converter($value, Http::post('encoder', ''), 'save');
        $stored = $this->memcached->getItem($key);

        if (!$this->memcached->set($key, $value, $expire, $flags)) {
            // The server drops the old value when the new one is too big.
            if ($stored !== null) {
                $this->memcached->set($key, $stored['value'], max(0, $stored['exp']), $stored['flags']);
            }

            return Helpers::formError('The key was not saved, the value is probably over the item size limit of the server.');
        }

        if ($old_key !== '' && $old_key !== $key) {
            $this->memcached->delete($old_key);
        }

        Http::redirect([], ['view' => 'key', 'key' => $key]);

        return true;
    }

    /**
     * Add/edit form.
     *
     * @throws MemcachedException
     */
    private function form(): string {
        $old_key = Http::get('key', '', true);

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
        $expire = $refused ? Http::post('expire', 0) : Http::get('ttl', 0);
        $expire = $expire === -1 ? 0 : $expire;
        $flags = $refused ? Http::post('flags', 0) : 0;
        $checksum = '';

        $encoder = Http::get('encoder', 'none');
        $value = Http::post('value', '');

        $item = $old_key !== '' ? $this->memcached->getItem($old_key) : null;

        if ($item !== null) {
            $checksum = Value::checksum($item['value']);
        }

        if (!$refused && $item !== null) {
            $value = $item['value'];
            $flags = $this->usesExtension() ? 0 : $item['flags'];

            // The value is edited decompressed and saved as is, so the compression bits are dropped, the client reads it either way.
            if (($decompressed = MemcachedFlags::decompress($value, $flags)) !== null) {
                $value = $decompressed;
                $flags &= ~MemcachedFlags::COMPRESSION_BITS;
            }

            // Without the remaining TTL, saving an edit would make an expiring key permanent.
            if (!isset($_GET['ttl'])) {
                $expire = max(0, $item['exp']);
            }
        }

        $value = $refused ? $value : Value::converter($value, $encoder, 'view'); // What was typed is decoded already.

        if (!Value::isEditable($value)) {
            return $this->template->render('components/alert', ['message' => Value::binaryMessage(), 'alert_color' => 'error', 'inline' => true]);
        }

        return $this->template->render('partials/form', [
            'exp_attr' => 'min="0"',
            'key'      => $key,
            'old_key'  => $old_key,
            'checksum' => $checksum,
            'value'    => $value,
            'expire'   => $expire,
            'encoders' => Config::getEncoders(),
            'encoder'  => $encoder,
            'flags'    => $this->usesExtension() ? null : $flags,
        ]);
    }
}
