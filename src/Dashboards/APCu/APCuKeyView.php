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
use RobiNN\Pca\Value;

trait APCuKeyView {
    private function getKeySize(string $key): int {
        // An array matches the exact key, faster than a regex.
        $iterator = new APCUIterator([$key], APC_ITER_MEM_SIZE, 1, APC_LIST_ACTIVE);

        return $iterator->valid() ? $iterator->current()['mem_size'] : 0;
    }

    private function viewKey(): string {
        $key = Http::get('key', '', true);

        if (apcu_exists($key) === false) {
            Http::redirect();
        }

        $value = Helpers::mixedToString(apcu_fetch($key));
        $key_data = apcu_key_info($key);
        $ttl = $key_data['ttl'] === 0 ? -1 : $key_data['creation_time'] + $key_data['ttl'] - time();

        if (isset($_GET['export'])) {
            Helpers::export(
                [['key' => $key, 'ttl' => $ttl]],
                $key,
                $this->exportValue(...)
            );
        }

        if (isset($_POST['delete'])) {
            if (!Csrf::validateToken(Http::post('csrf_token', ''))) {
                Helpers::alert('Invalid CSRF token.', 'error');
            } else {
                apcu_delete($key);
                Http::redirect();
            }
        }

        $mode = Value::mode();

        [$formatted_value, $encode_fn, $is_formatted] = Value::format($value, $mode);

        return $this->template->render('partials/view_key', [
            'key'        => $key,
            'value'      => $formatted_value,
            'ttl'        => Format::seconds($ttl),
            'size'       => Format::bytes($this->getKeySize($key)),
            'encode_fn'  => $encode_fn,
            'formatted'  => $is_formatted,
            'value_mode' => $mode,
            'editable'   => Value::isEditable($value, $encode_fn),
            'edit_url'   => Http::queryString(['ttl'], ['form' => 'edit', 'key' => $key]),
            'view_url'   => Http::queryString(['ttl'], ['view' => 'key', 'key' => $key]),
            'export_url' => Http::queryString(['ttl', 'view', 'p', 'key'], ['export' => 'key']),
        ]);
    }

    /**
     * False when the key was not saved, the form then keeps what was typed.
     */
    public function saveKey(): bool {
        $old_key = (string) Http::get('key', '', true);
        $key = Value::postedName(Http::post('key', ''), $old_key);
        $expire = Http::post('expire', 0);
        $checksum = Http::post('checksum', '');
        $old_exists = $old_key !== '' && apcu_exists($old_key);
        $stored = $old_exists ? apcu_fetch($old_key) : '';

        if ($checksum !== '' && (!$old_exists || $checksum !== Value::checksum($stored))) {
            return Helpers::formError(Value::changedMessage());
        }

        $value = Value::posted(Http::post('value', ''), Value::converter(Helpers::mixedToString($stored), Http::get('encoder', 'none'), 'view'));
        $value = Value::converter($value, Http::post('encoder', ''), 'save');

        if ($old_exists) {
            $value = $this->restoreType($value, $stored);

            if ($value === null && $stored !== null) {
                return Helpers::formError('The value is not valid serialized data, it was not saved.');
            }
        }

        if ($key !== $old_key && apcu_exists($key)) {
            return Helpers::formError(Value::existsMessage($key));
        }

        if (!($key === $old_key ? @apcu_store($key, $value, $expire) : @apcu_add($key, $value, $expire))) {
            return Helpers::formError('The key was not saved, the value probably does not fit in the APCu memory.');
        }

        if ($old_key !== '' && $key !== $old_key) {
            apcu_delete($old_key);
        }

        Http::redirect([], ['view' => 'key', 'key' => $key]);

        return true;
    }

    /**
     * The form edits everything as text, so the edited value gets the type of the stored one back. The application would otherwise
     * read a string instead of e.g. an array. Null when an array or an object cannot be read.
     */
    private function restoreType(string $value, mixed $stored): mixed {
        if (is_array($stored) || is_object($stored)) {
            $data = @unserialize($value, ['allowed_classes' => false]);

            return is_array($data) || is_object($data) ? $data : null;
        }

        return match (true) {
            is_int($stored) && (string) (int) $value === $value => (int) $value,
            is_float($stored) && is_numeric($value) => (float) $value,
            is_bool($stored) && in_array($value, ['', '0', '1'], true) => (bool) $value,
            $stored === null && $value === '' => null,
            default => $value,
        };
    }

    /**
     * Add/edit form.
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
        $expire = $refused ? Http::post('expire', 0) : 0;
        $checksum = '';

        $encoder = Http::get('encoder', 'none');
        $value = Http::post('value', '');

        if ($old_key !== '' && apcu_exists($old_key)) {
            $stored = apcu_fetch($old_key);
            $checksum = Value::checksum($stored);

            if (!$refused) {
                $value = Helpers::mixedToString($stored);
                $expire = apcu_key_info($old_key)['ttl'];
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
        ]);
    }
}
