<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

use JsonException;

class Value {
    /**
     * Decoded and formatted, the default view.
     */
    public const MODE_FORMATTED = 'formatted';

    /**
     * Exactly what is stored, with no decoding or formatting applied.
     */
    public const MODE_RAW = 'raw';

    /**
     * A hex dump of the stored bytes, the only readable view of binary data.
     */
    public const MODE_HEX = 'hex';

    /**
     * Bytes of a value the hex dump covers. It takes about four screen characters to show one byte
     */
    public const HEX_LIMIT = 65_536;

    public static function isMode(string $mode): bool {
        return in_array($mode, [self::MODE_FORMATTED, self::MODE_RAW, self::MODE_HEX], true);
    }

    /**
     * Format and decode value.
     *
     * @return array<int, mixed>
     */
    public static function format(string $value, string $mode = self::MODE_FORMATTED): array {
        // Raw and hex show the value as stored, so nothing is decoded, and there is no encoder to name.
        if ($mode === self::MODE_HEX) {
            return ['<pre class="json-code">'.htmlspecialchars(self::hexDump($value)).'</pre>', null, false];
        }

        if ($mode === self::MODE_RAW) {
            return ['<pre class="json-code">'.htmlspecialchars($value).'</pre>', null, false];
        }

        // It's only used to display the name in the UI
        $encoder = null;
        $is_formatted = false;

        if (!json_validate($value)) {
            // Decoding must be done first, in case there is data that can also be formatted
            $value = self::decoded($value, $encoder);
            $value = self::formatted($value, $is_formatted);
        }

        // Always pretty print the JSON because some formatters may return the value as JSON
        $value = self::prettyPrintJson($value);

        return [$value, $encoder, $is_formatted];
    }

    /**
     * The usual offset / bytes / printable layout.
     */
    public static function hexDump(string $value, int $per_line = 16): string {
        $length = strlen($value);
        $shown = min($length, self::HEX_LIMIT);
        $output = '';

        for ($offset = 0; $offset < $shown; $offset += $per_line) {
            $chunk = substr($value, $offset, min($per_line, $shown - $offset));
            $hex = '';
            $printable = '';

            for ($i = 0; $i < $per_line; $i++) {
                if ($i < strlen($chunk)) {
                    $byte = ord($chunk[$i]);
                    $hex .= sprintf('%02x ', $byte);
                    $printable .= $byte >= 0x20 && $byte <= 0x7E ? $chunk[$i] : '.';
                } else {
                    $hex .= '   '; // keep the printable column aligned on the last, shorter line
                }

                if ($i === ($per_line / 2) - 1) {
                    $hex .= ' ';
                }
            }

            // $hex already ends in a space, the byte column is padded to a fixed width above.
            $output .= sprintf("%08x  %s|%s|\n", $offset, $hex, $printable);
        }

        if ($length > $shown) {
            $output .= sprintf("\n%s of %s bytes shown.\n", Format::bytes($shown), Format::bytes($length));
        }

        return $output === '' ? "(empty)\n" : $output;
    }

    public static function decoded(string $value, ?string &$encoder = null): string {
        foreach (Config::get('converters', []) as $name => $decoder) {
            if (is_callable($decoder['view']) && ($decoded = $decoder['view']($value)) !== null) {
                $encoder = (string) $name;

                return $decoded;
            }
        }

        return $value;
    }

    public static function formatted(string $value, bool &$is_formatted = false): string {
        foreach (Config::get('formatters', []) as $formatter) {
            if (is_callable($formatter) && ($formatted = $formatter($value)) !== null) {
                $is_formatted = true;

                return $formatted;
            }
        }

        return $value;
    }

    /**
     * A serialized array or object as JSON. No class is created, objects stay __PHP_Incomplete_Class.
     */
    public static function unserialize(string $value): ?string {
        if (preg_match('/^[aOC]:\d+:/', $value) !== 1) {
            return null;
        }

        return self::json(@unserialize($value, ['allowed_classes' => false]));
    }

    /**
     * An array or object as JSON, an object as its class name and properties.
     */
    public static function json(mixed $data): ?string {
        if (!is_array($data) && !is_object($data)) {
            return null;
        }

        try {
            return json_encode(self::plain($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @param array<int, true> $path Objects above this one, a reference back to them is a recursion.
     */
    private static function plain(mixed $data, array $path = [], int $depth = 0): mixed {
        if ($depth > 64) {
            return '*DEPTH*'; // an array that contains itself
        }

        if (is_array($data)) {
            return array_map(static fn (mixed $item): mixed => self::plain($item, $path, $depth + 1), $data);
        }

        if (!is_object($data)) {
            return $data;
        }

        $id = spl_object_id($data);

        if (isset($path[$id])) {
            return '*RECURSION*';
        }

        $path[$id] = true;
        $properties = (array) $data;
        $plain = ['__class' => (string) ($properties['__PHP_Incomplete_Class_Name'] ?? $data::class)];
        unset($properties['__PHP_Incomplete_Class_Name']);

        foreach ($properties as $name => $value) {
            // Protected and private names start with "\0*\0" and "\0Class\0".
            $name = (string) $name;
            $plain[substr($name, (int) strrpos("\0".$name, "\0"))] = self::plain($value, $path, $depth + 1);
        }

        return $plain;
    }

    public static function prettyPrintJson(string $value): string {
        if (!is_numeric($value) && json_validate($value)) {
            try {
                $json_array = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
                $value = json_encode($json_array, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                return '<pre class="json-code">'.htmlspecialchars($value).'</pre>';
            } catch (JsonException) {
                return htmlspecialchars($value);
            }
        }

        return htmlspecialchars($value);
    }

    /**
     * Whether the value can go through the edit form. A textarea holds text only,
     * bytes that are not valid UTF-8 would be replaced on the way and the saved value corrupted.
     *
     * @param string|null $encoder The converter the form decodes the value with, see format().
     */
    public static function isEditable(string $value, ?string $encoder = null): bool {
        return mb_check_encoding(self::converter($value, $encoder ?? 'none', 'view'), 'UTF-8');
    }

    /**
     * Shown instead of the edit form for such a value.
     */
    public static function binaryMessage(): string {
        return 'This value is binary data, not text. Editing it in the form would corrupt it, use the Hex view to inspect it.';
    }

    /**
     * Identifies the value the edit form was opened with, a different one on save means someone else changed it.
     */
    public static function checksum(mixed $value): string {
        return hash('xxh128', is_string($value) ? $value : serialize($value));
    }

    /**
     * The edit form refuses to save over a value changed since it was opened.
     */
    public static function changedMessage(): string {
        return 'The key was changed or deleted since you opened it. Your version is still in the form: save again to overwrite it, or reload the form to start from the current value.';
    }

    /**
     * New and renamed keys never overwrite another key.
     */
    public static function existsMessage(string $key): string {
        return sprintf('A key named "%s" already exists, it was not overwritten. Choose another name.', $key);
    }

    /**
     * Decode/Encode value.
     *
     * Used in forms.
     */
    public static function converter(string $value, string $converter, string $type): string {
        if ($converter === 'none') {
            return $value;
        }

        $converters = (array) Config::get('converters', []);

        if (!isset($converters[$converter][$type])) {
            return $value;
        }

        // $type can be view (decode) or save (encode)
        if (
            is_callable($converters[$converter][$type]) &&
            ($converted = $converters[$converter][$type]($value)) !== null
        ) {
            return $converted;
        }

        return $value;
    }
}
