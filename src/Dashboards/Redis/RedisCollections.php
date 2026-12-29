<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use JsonException;

/**
 * Collections are read page by page, HGETALL or LRANGE 0 -1 on a huge key would block the server.
 */
trait RedisCollections {
    /**
     * Items per command.
     */
    private int $collection_batch = 1000;

    /**
     * Items a search looks at.
     */
    private int $collection_search_limit = 100_000;

    /**
     * One page of a collection, optionally only of the items that contain $search.
     * Items are [id, value, label], the id is the list index, member, hash field or stream entry ID.
     *
     * @return array{items: array<int, array{0: int|string, 1: mixed, 2: string}>, total: int, matched: int, searched: int, complete: bool}
     *
     * @throws Exception
     */
    public function collectionPage(string $type, string $key, int $offset, int $limit, string $search = ''): array {
        if ($type === 'vectorset') {
            // A random sample, a vector set cannot be walked.
            $members = $this->redis->vectorMembers($key, $this->max_vector_members);
            $batches = [array_map(static fn (string $member): array => [$member, $member, $member], $members)];
            $total = count($members);
        } else {
            $total = $this->collectionSize($type, $key);

            if ($search === '' && in_array($type, ['list', 'zset'], true)) {
                return ['items' => $this->collectionRange($type, $key, $offset, $limit), 'total' => $total, 'matched' => $total, 'searched' => 0, 'complete' => true];
            }

            $batches = $this->collectionBatches($type, $key);
        }

        $needle = mb_strtolower($search);
        $items = [];
        $matched = 0;
        $searched = 0;

        foreach ($batches as $batch) {
            foreach ($batch as $item) {
                if ($search !== '') {
                    if ($searched >= $this->collection_search_limit) {
                        return ['items' => $items, 'total' => $total, 'matched' => $matched, 'searched' => $searched, 'complete' => false];
                    }

                    $searched++;

                    if (!str_contains(mb_strtolower($item[2].' '.$this->searchableValue($item[1])), $needle)) {
                        continue;
                    }
                }

                if ($matched >= $offset && count($items) < $limit) {
                    $items[] = $item;
                }

                $matched++;

                if ($search === '' && count($items) >= $limit) {
                    break 2;
                }
            }
        }

        return ['items' => $items, 'total' => $total, 'matched' => $search === '' ? $total : $matched, 'searched' => $searched, 'complete' => true];
    }

    /**
     * @throws Exception
     */
    private function collectionSize(string $type, string $key): int {
        return (int) match ($type) {
            'list' => $this->redis->lLen($key),
            'zset' => $this->redis->zCard($key),
            'hash' => $this->redis->hLen($key),
            'set' => $this->redis->sCard($key),
            'stream' => $this->redis->xLen($key),
            default => 0,
        };
    }

    /**
     * @return array<int, array{0: int|string, 1: mixed, 2: string}>
     *
     * @throws Exception
     */
    private function collectionRange(string $type, string $key, int $offset, int $limit): array {
        $stop = $offset + $limit - 1;

        $items = [];

        if ($type === 'zset') {
            foreach ($this->redis->zRange($key, $offset, $stop, ['withscores' => true]) as $member => $score) {
                $items[] = [(string) $member, (string) $member, $this->zsetScoreText($score)];
            }

            return $items;
        }

        foreach (array_values($this->redis->lRange($key, $offset, $stop)) as $i => $value) {
            $items[] = [$offset + $i, $value, (string) ($offset + $i)];
        }

        return $items;
    }

    /**
     * @return iterable<int, array<int, array{0: int|string, 1: mixed, 2: string}>>
     *
     * @throws Exception
     */
    private function collectionBatches(string $type, string $key): iterable {
        if (in_array($type, ['hash', 'set'], true)) {
            foreach ($this->redis->collectionScan($type, $key, $this->collection_batch) as $batch) {
                $items = [];

                foreach ($batch as $field => $value) {
                    $items[] = $type === 'hash' ? [(string) $field, $value, (string) $field] : [(string) $value, (string) $value, ''];
                }

                yield $items;
            }

            return;
        }

        if ($type === 'stream') {
            $start = '-';

            do {
                $entries = $this->redis->xRange($key, $start, '+', $this->collection_batch);
                $entries = is_array($entries) ? $entries : [];
                $items = [];

                foreach ($entries as $id => $fields) {
                    $items[] = [(string) $id, $fields, (string) $id];
                }

                yield $items;

                $start = $this->nextStreamId((string) array_key_last($entries));
            } while (count($entries) === $this->collection_batch);

            return;
        }

        if (in_array($type, ['list', 'zset'], true)) {
            $offset = 0;

            do {
                $items = $this->collectionRange($type, $key, $offset, $this->collection_batch);

                yield $items;

                $offset += $this->collection_batch;
            } while (count($items) === $this->collection_batch);
        }
    }

    /**
     * The next ID, XRANGE "(" ranges need Redis 6.2.
     */
    private function nextStreamId(string $id): string {
        [$time, $sequence] = array_pad(explode('-', $id, 2), 2, '0');

        return $time.'-'.((int) $sequence + 1);
    }

    private function searchableValue(mixed $value): string {
        if (is_array($value)) {
            try {
                return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (JsonException) {
                return '';
            }
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
