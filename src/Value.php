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
     * The stored bytes as Base64, to copy a binary value exactly.
     */
    public const MODE_BASE64 = 'base64';

    /**
     * Nodes of a JSON tree, a bigger document is only pretty printed.
     */
    public const TREE_LIMIT = 10_000;

    /**
     * Bytes of a value the hex dump covers. It takes about four screen characters to show one byte
     */
    public const HEX_LIMIT = 65_536;

    /**
     * The mode from the URL.
     */
    public static function mode(): string {
        $mode = (string) Http::get('value_mode', self::MODE_FORMATTED);

        return in_array($mode, [self::MODE_FORMATTED, self::MODE_RAW, self::MODE_HEX, self::MODE_BASE64], true) ? $mode : self::MODE_FORMATTED;
    }

    /**
     * Format and decode value.
     *
     * @return array<int, mixed>
     */
    public static function format(string $value, string $mode = self::MODE_FORMATTED): array {
        // Raw, hex and Base64 show the value as stored, so nothing is decoded, and there is no encoder to name.
        if ($mode === self::MODE_HEX) {
            return ['<pre class="json-code">'.htmlspecialchars(self::hexDump($value)).'</pre>', null, false];
        }

        if ($mode === self::MODE_BASE64) {
            return ['<pre class="json-code value-base64">'.base64_encode($value).'</pre>', null, false];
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

            if (!$is_formatted && self::isBinary($value)) {
                $dump = '<pre class="json-code">'.htmlspecialchars(self::hexDump($value)).'</pre>';

                return [$dump, $encoder, false];
            }
        }

        // Always format the JSON because some formatters may return the value as JSON, objects and arrays fold.
        $value = self::jsonTree($value) ?? self::prettyPrintJson($value);

        return [$value, $encoder, $is_formatted];
    }

    /**
     * Not UTF-8 or it has control characters, which are invisible on a page.
     */
    private static function isBinary(string $value): bool {
        return !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0E-\x1A\x1C-\x1F\x7F]/', $value) === 1;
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

    /**
     * Null when the value is not a JSON object or array, or has more than TREE_LIMIT nodes.
     */
    public static function jsonTree(string $value): ?string {
        if (is_numeric($value) || !json_validate($value)) {
            return null;
        }

        try {
            $data = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) && !is_object($data)) {
            return null;
        }

        $nodes = 0;
        $tree = self::treeNode($data, null, true, $nodes);

        return $tree !== null ? '<div class="json-tree">'.$tree.'</div>' : null;
    }

    private static function treeNode(mixed $data, ?string $key, bool $last, int &$nodes): ?string {
        if (++$nodes > self::TREE_LIMIT) {
            return null;
        }

        $name = $key !== null ? '<span class="json-tree-key">'.htmlspecialchars(self::jsonScalar($key)).'</span>: ' : '';
        $comma = $last ? '' : ',';

        if (!is_array($data) && !is_object($data)) {
            $class = match (true) {
                is_string($data) => 'json-tree-string',
                is_int($data), is_float($data) => 'json-tree-number',
                default => 'json-tree-literal',
            };

            return '<div class="json-tree-leaf">'.$name.'<span class="'.$class.'">'.htmlspecialchars(self::jsonScalar($data)).'</span>'.$comma.'</div>';
        }

        $is_object = is_object($data);
        $items = (array) $data;
        $count = count($items);
        [$open, $close] = $is_object ? ['{', '}'] : ['[', ']'];
        $children = '';
        $i = 0;

        foreach ($items as $child_key => $child) {
            $child = self::treeNode($child, $is_object ? (string) $child_key : null, ++$i === $count, $nodes);

            if ($child === null) {
                return null;
            }

            $children .= $child;
        }

        if ($count === 0) {
            return '<div class="json-tree-leaf">'.$name.$open.$close.$comma.'</div>';
        }

        $keys_text = $count === 1 ? 'key' : 'keys';
        $items_text = $count === 1 ? 'item' : 'items';
        $hint = $count.' '.($is_object ? $keys_text : $items_text);

        return '<details open><summary data-close="'.$close.$comma.'">'.$name.$open.'<span class="json-tree-count">'.$hint.'</span></summary>'.
            '<div class="json-tree-items">'.$children.'</div><div class="json-tree-leaf">'.$close.$comma.'</div></details>';
    }

    private static function jsonScalar(mixed $value): string {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            return '';
        }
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
     * null bytes and bytes that are not valid UTF-8 would be replaced on the way and the saved value corrupted.
     *
     * @param string|null $encoder The converter the form decodes the value with, see format().
     */
    public static function isEditable(string $value, ?string $encoder = null): bool {
        $value = self::converter($value, $encoder ?? 'none', 'view');

        return mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0");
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
    /**
     * Browsers send every newline as CRLF, a value that had only LF gets it back.
     */
    public static function posted(string $value, string $original = ''): string {
        $unix = static fn (string $text): string => str_replace(["\r\n", "\r"], "\n", $text);

        // Not edited, it can have various newlines.
        if ($unix($value) === $unix($original)) {
            return $original;
        }

        return str_contains($original, "\r\n") ? $value : str_replace("\r\n", "\n", $value);
    }

    /**
     * A text field drops newlines and invalid bytes. A name that was left as shown stays the original one.
     */
    public static function postedName(string $name, string $original): string {
        $shown = htmlspecialchars_decode(htmlspecialchars($original, ENT_QUOTES | ENT_SUBSTITUTE), ENT_QUOTES);

        return $name === str_replace(["\r", "\n", "\0"], ['', '', "\u{FFFD}"], $shown) ? $original : $name;
    }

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
