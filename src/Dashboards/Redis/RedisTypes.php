<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use InvalidArgumentException;
use JsonException;
use RobiNN\Pca\Format;
use RobiNN\Pca\Http;
use RuntimeException;
use Throwable;

trait RedisTypes {
    private int $max_vector_members = 1000;

    /**
     * Get all data types.
     *
     * Used in form.
     *
     * @return array<string, string>
     *
     * @throws Exception
     */
    public function getAllTypes(): array {
        $types = [];
        $exclude = ['none', 'other'];

        if (!$this->redis->checkModule('ReJSON')) {
            $exclude[] = 'json';
        }

        if (!$this->redis->checkModule('vectorset')) {
            $exclude[] = 'vectorset';
        }

        foreach ($this->redis->data_types as $type) {
            if (!in_array($type, $exclude, true)) {
                $types[$type] = ucfirst($type);
            }
        }

        return $types;
    }

    /**
     * Extra data for templates.
     *
     * Used in 'view_key_array' template.
     *
     * @return array<string, array<string, array<int, string>|string>>
     */
    public function typesTplOptions(): array {
        return [
            'extra'     => [
                'hide_title' => ['set'],
            ],
            'set'       => ['param' => 'member', 'title' => ''],
            'list'      => ['param' => 'index', 'title' => 'Index'],
            'zset'      => ['param' => 'range', 'title' => 'Score'],
            'hash'      => ['param' => 'hash_key', 'title' => 'Field'],
            'stream'    => ['param' => 'stream_id', 'title' => 'Entry ID'],
            'vectorset' => ['param' => 'element', 'title' => 'Element'],
        ];
    }

    /**
     * Get key's value.
     *
     * Used in edit form.
     *
     * @return array<int, mixed>
     *
     * @throws Exception
     * @throws Throwable
     */
    public function getKeyValue(string $type, string $key): array {
        $index = null;
        $score = 0;
        $hash_key = '';
        $stream_id = '*';

        switch ($type) {
            case 'string':
                $value = $this->redis->get($key);
                break;
            case 'set':
                $member = (string) Http::get('member', '', true);
                $value = $member !== '' && $this->redis->sIsMember($key, $member) ? $member : '';
                break;
            case 'list':
                $index = Http::get('index', 0);
                $value = $this->redis->lIndex($key, $index);
                break;
            case 'zset':
                $member = (string) Http::get('range', '', true);
                // phpredis returns false and Predis null for a missing member.
                $score = $member !== '' ? $this->redis->zScore($key, $member) : false;
                $value = is_scalar($score) && $score !== false ? $member : '';
                $score = $value !== '' ? $this->zsetScore($this->zsetScoreText($score)) : 0;
                break;
            case 'hash':
                $hash_key = (string) Http::get('hash_key', '', true);
                $value = $this->redis->hGet($key, $hash_key);
                break;
            case 'stream':
                $stream_id = Http::get('stream_id', '');
                $entry = $stream_id !== '' ? $this->redis->xRange($key, $stream_id, $stream_id) : [];
                $value = is_array($entry) ? ($entry[$stream_id] ?? []) : [];
                $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                break;
            case 'json':
                $value = $this->redis->jsonGet($key);
                break;
            case 'vectorset':
                $element = (string) Http::get('element', '', true);
                $value = implode(', ', $this->redis->vectorEmbedding($key, $element));
                break;
            default:
                $value = '';
        }

        return [$value, $index, $score, $hash_key, $stream_id];
    }

    /**
     * Get all key values.
     *
     * Used in view page.
     *
     * @return string|array<int|string, string>
     *
     * @throws Exception
     */
    public function getAllKeyValues(string $type, string $key): array|string {
        return match ($type) {
            'string' => $this->redis->get($key),
            'set' => $this->redis->sMembers($key),
            'list' => $this->redis->lRange($key, 0, -1),
            'zset' => $this->redis->zRange($key, 0, -1),
            'hash' => $this->redis->hGetAll($key),
            'stream' => $this->redis->xRange($key, '-', '+'),
            'json' => $this->redis->jsonGet($key),
            'vectorset' => array_combine($members = $this->redis->vectorMembers($key, $this->max_vector_members), $members),
            default => '',
        };
    }

    /**
     * Save the key with the correct function.
     *
     * Used in saveKey(). The old item is removed only after the new one is stored, a refused to write must not lose it.
     *
     * @param array<string, mixed> $options
     *
     * @throws Exception When the value was not saved.
     */
    public function store(string $type, string $key, string $value, string $old_value = '', array $options = []): void {
        $this->clearWriteError();

        switch ($type) {
            case 'string':
                $this->redis->set($key, $value);
                $this->checkWrite();
                break;
            case 'set':
                if ($value !== $old_value) {
                    $this->redis->sAdd($key, $value);
                    $this->checkWrite();

                    // A new member has no old value, which must not remove an empty one.
                    if ($old_value !== '' || isset($_GET['member'])) {
                        $this->redis->sRem($key, $old_value);
                    }
                }

                break;
            case 'list':
                $size = $this->redis->lLen($key);
                $index = $options['list_index'] ?? '';

                if ($index === '' || $index === (string) $size) { // append
                    $this->redis->rPush($key, $value);
                } elseif ($index === '-1') { // prepend
                    $this->redis->lPush($key, $value);
                } elseif ($index >= 0 && $index < $size) {
                    $this->redis->lSet($key, (int) $index, $value);
                } else {
                    throw new InvalidArgumentException('Out of bounds index.');
                }

                $this->checkWrite();
                break;
            case 'zset':
                $score = $options['zset_score'];
                // Predis would round a float to 14 digits.
                $this->redis->zAdd($key, is_finite($score) ? Format::exact($score) : $score, $value);
                $this->checkWrite();

                if ($value !== $old_value && ($old_value !== '' || isset($_GET['range']))) {
                    $this->redis->zRem($key, $old_value);
                }

                break;
            case 'hash':
                $old_field = (string) Http::get('hash_key', '', true);
                $this->redis->hSet($key, $options['hash_key'], $value);
                $this->checkWrite();

                if (isset($_GET['hash_key']) && $old_field !== (string) $options['hash_key'] && $this->redis->hExists($key, $old_field)) {
                    $this->redis->hDel($key, $old_field);
                }

                $this->storeHashFieldTtl($key, (string) $options['hash_key'], $options['hash_ttl'] ?? null);
                break;
            case 'stream':
                if ($options['stream_id'] === Http::get('stream_id', '')) {
                    [$timestamp, $sequence] = array_pad(explode('-', Http::get('stream_id', '')), 2, 0);
                    $options['stream_id'] = $timestamp.'-'.((int) $sequence + 1);
                }

                $this->redis->streamAdd($key, $options['stream_id'], $this->streamFields($value));
                $this->checkWrite();

                if (Http::get('stream_id', '') !== '') {
                    $this->redis->xDel($key, [Http::get('stream_id', '')]);
                }

                break;
            case 'json':
                $this->redis->jsonSet($key, $value);
                $this->checkWrite();
                break;
            case 'vectorset':
                $element = (string) ($options['element'] ?? '');
                $old_element = (string) Http::get('element', '', true);
                $vector = $this->parseVector($value);

                if ($element === '' || $vector === []) {
                    throw new InvalidArgumentException('An element name and a vector of numbers are required.');
                }

                // VADD keeps the attributes of an existing element, a renamed one is new.
                $attributes = $old_element !== '' && $old_element !== $element ? $this->redis->vectorAttributes($key, $old_element) : '';
                $this->redis->vectorAdd($key, $element, $vector, $attributes);
                $this->checkWrite();

                if ($old_element !== '' && $old_element !== $element) {
                    $this->redis->vectorRem($key, $old_element);
                }

                break;
            default:
        }

        if (isset($options['ttl']) && is_numeric($options['ttl'])) {
            $ttl = (int) $options['ttl'];

            if ($ttl > 0) {
                $this->redis->expire($key, $ttl);
            } elseif ($ttl === -1) {
                $this->redis->persist($key);
            }
        }
    }

    /**
     * PHP does not read "inf" as a number.
     */
    private function zsetScore(string $score): float {
        return match (strtolower(trim($score))) {
            'inf', '+inf' => INF,
            '-inf' => -INF,
            default => (float) $score,
        };
    }

    private function zsetScoreText(float|int|string|bool|null $score): string {
        return is_float($score) ? Format::exact($score) : (string) $score;
    }

    private function clearWriteError(): void {
        if ($this->redis instanceof Compatibility\Redis || $this->redis instanceof Compatibility\Cluster\RedisCluster) {
            $this->redis->clearLastError();
        }
    }

    /**
     * Predis throws when the server refuses to write (no free memory, a wrong ID, ...), phpredis only returns false.
     *
     * @throws Exception
     */
    private function checkWrite(): void {
        if ($this->redis instanceof Compatibility\Redis || $this->redis instanceof Compatibility\Cluster\RedisCluster) {
            $error = $this->redis->getLastError();

            if ($error !== null) {
                throw new RuntimeException($error);
            }
        }
    }

    /**
     * A JSON object gives the fields of a stream entry, any other text is stored as a single field.
     *
     * @return array<int|string, string>
     *
     * @throws JsonException
     */
    private function streamFields(string $value): array {
        $fields = json_validate($value) ? json_decode($value, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) : null;

        if (!is_array($fields)) {
            return [$value];
        }

        if ($fields === []) {
            throw new InvalidArgumentException('A stream entry needs at least one field.');
        }

        // Fields are flat, a nested value is kept as JSON.
        return array_map(static fn (mixed $field): string => is_string($field) ? $field : json_encode($field, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $fields);
    }

    /**
     * @throws Exception
     */
    private function storeHashFieldTtl(string $key, string $field, mixed $ttl): void {
        if (!is_numeric($ttl) || !$this->isCommandSupported('HTTL')) {
            return;
        }

        $ttl = (int) $ttl;

        if ($ttl > 0 || $ttl === -1) {
            $this->redis->hashFieldExpire($key, $field, $ttl);
        }
    }

    /**
     * False when another list item is at the index now, $checksum is the SHA1 of the shown one.
     *
     * @throws Exception
     */
    public function deleteSubKey(string $type, string $key, int|string|null $subkey = null, string $checksum = ''): bool {
        switch ($type) {
            case 'set':
                $this->redis->sRem($key, (string) $subkey);
                break;
            case 'list':
                return $this->redis->listRemoveIndex($key, (int) $subkey, $checksum) !== -1;
            case 'zset':
                $this->redis->zRem($key, (string) $subkey);
                break;
            case 'hash':
                $this->redis->hDel($key, $subkey);
                break;
            case 'stream':
                $this->redis->xDel($key, [$subkey]);
                break;
            case 'vectorset':
                $this->redis->vectorRem($key, (string) $subkey);
                break;
            default:
        }

        return true;
    }

    /**
     * A vector typed into the form, either as a JSON array or as plain separated numbers.
     *
     * @return array<int, float>
     *
     * @throws JsonException
     */
    private function parseVector(string $value): array {
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        if (json_validate($value)) {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($decoded)) {
                $numbers = array_filter($decoded, is_numeric(...));

                return count($numbers) === count($decoded) ? array_map(floatval(...), array_values($decoded)) : [];
            }
        }

        $parts = preg_split('/[\s,]+/', trim($value, "[] \t\n\r"), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $numbers = array_filter($parts, is_numeric(...));

        return count($numbers) === count($parts) ? array_map(floatval(...), $parts) : [];
    }
}
