<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Redis;

use Exception;
use RobiNN\Pca\Config;
use RobiNN\Pca\Dashboards\AnalysisTrait;
use RobiNN\Pca\Format;
use RobiNN\Pca\Http;

trait RedisAnalysis {
    use AnalysisTrait;

    /**
     * TTL buckets, in seconds. The last one catches everything above.
     *
     * @var array<string, int>
     */
    private array $ttl_buckets = [
        '< 1 minute' => 60,
        '< 1 hour'   => 3600,
        '< 1 day'    => 86400,
        '< 1 week'   => 604800,
        '1 week +'   => PHP_INT_MAX,
    ];

    private int $default_sample = 10_000;

    /**
     * Distinct key patterns tallied before the rest are summed up, a keyspace without structure would grow the list forever.
     */
    private int $max_patterns = 5_000;

    private string $other_patterns = '(other patterns)';

    /**
     * What a key part becomes in its pattern, checked in this order.
     *
     * @var array<string, string>
     */
    private array $pattern_tokens = [
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i' => '{uuid}',
        '/^[0-9a-f]{16,}$/i'                                                => '{hash}',
        '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?)?$/'              => '{date}',
        '/(?<![A-Za-z0-9])\d+(?![A-Za-z])/'                                 => '{id}',
    ];

    /**
     * Part => pattern cache of partPattern().
     *
     * @var array<string, string>
     */
    private array $part_patterns = [];

    private int $big_key_bytes = 1_048_576; // 1 MB

    private int $huge_key_bytes = 10_485_760; // 10 MB

    private int $long_collection_items = 5_000;

    private int $finding_examples = 5;

    /**
     * Expiries are tallied per minute this far ahead, a week is at most 10 080 minutes to keep count of.
     */
    private int $expiry_horizon = 604_800;

    /**
     * The fewest sampled keys in one minute worth a warning.
     */
    private int $expiry_wave_keys = 50;

    /**
     * How many times busier than the steady rate a minute has to be. Keys written all the time with
     * the same TTL also expire all the time, that is a steady rate and not a wave.
     */
    private int $expiry_wave_ratio = 10;

    private int $long_name_bytes = 200;

    /**
     * Above this average, the names themselves are worth shortening even when none is long.
     */
    private int $long_name_average = 100;

    /**
     * The two halves of the KEYSIZES section, bytes for strings and items for the rest.
     *
     * @var array<string, array<string, string>>
     */
    private array $keysize_metrics = [
        'sizes' => [
            'metric' => 'sizes',
            'title'  => 'String sizes',
            'note'   => 'How long the stored strings are, in bytes.',
        ],
        'items' => [
            'metric' => 'items',
            'title'  => 'Collection lengths',
            'note'   => 'How many items the lists, sets, sorted sets and hashes hold.',
        ],
    ];

    /**
     * Worst first, so the recommendations read top down.
     *
     * @var array<string, int>
     */
    private array $status_order = ['critical' => 0, 'warning' => 1, 'info' => 2];

    /**
     * @return array<string, mixed>
     */
    private function analysisContext(): array {
        $context = ['memory' => $this->isCommandSupported('MEMORY')];

        try {
            $memory = $this->redis->getInfo('memory');

            // In a cluster these come back per node and only collapse when every node agrees.
            if (is_numeric($memory['maxmemory'] ?? null)) {
                $context['maxmemory'] = (int) $memory['maxmemory'];
            }

            if (is_string($memory['maxmemory_policy'] ?? null)) {
                $context['maxmemory_policy'] = $memory['maxmemory_policy'];
            }
        } catch (Exception) {
            // INFO is unavailable.
        }

        // Redis < 7 calls it ziplist, 7 keeps that name as an alias.
        foreach (['hash-max-listpack-entries', 'hash-max-ziplist-entries'] as $directive) {
            try {
                $config = $this->redis->execConfig('GET', $directive);
            } catch (Exception) {
                break; // CONFIG is disabled.
            }

            if (is_array($config) && is_numeric($config[$directive] ?? null)) {
                $context['hash_directive'] = $directive;
                $context['hash_limit'] = (int) $config[$directive];
                break;
            }
        }

        return $context;
    }

    /**
     * The sample form shared by the Analysis and Hot keys tabs.
     *
     * @return array{sample_size: int, pattern: string, total_keys: int}
     *
     * @throws Exception
     */
    private function sampleForm(): array {
        $pattern = trim((string) Http::get('pattern', '*', true));
        $max_sample = (int) Config::get('redisoptions.maxsample', 500_000);

        return [
            'sample_size' => max(100, min((int) Http::get('sample', $this->default_sample), $max_sample)),
            'pattern'     => $pattern !== '' ? $pattern : '*',
            'total_keys'  => $this->redis->databaseSize(),
        ];
    }

    /**
     * SCAN up to $sample_size keys and pass each one with its info to $collect, batch by batch,
     * so only the tallies stay in memory however big the sample is.
     *
     * @param callable(string, array<string, mixed>): void $collect
     *
     * @return array{scanned: int, complete: bool} complete: every key that matches the pattern was seen.
     *
     * @throws Exception
     */
    private function scanSample(string $pattern, int $sample_size, bool $access, callable $collect): array {
        $seen = 0;
        $scanned = 0;

        foreach ($this->redis->scanBatches($pattern, 1000) as $batch) {
            $batch = array_slice($batch, 0, $sample_size - $seen);
            $seen += count($batch);

            // A key can expire between the SCAN and the pipeline call.
            foreach ($this->pipeline($batch, $access) as $key => $info) {
                if (($info['ttl'] ?? 0) !== -2) {
                    $scanned++;
                    $collect((string) $key, $info);
                }
            }

            if ($seen >= $sample_size) {
                return ['scanned' => $scanned, 'complete' => false];
            }
        }

        return ['scanned' => $scanned, 'complete' => true];
    }

    /**
     * How much the sample is multiplied by to describe the whole database, null when it cannot be.
     * A slice of the keys that match a pattern says nothing about how many match in total.
     *
     * @param array{scanned: int, complete: bool} $scan
     */
    private function sampleScale(array $scan, string $pattern, int $total_keys): ?float {
        return match (true) {
            $scan['complete'] => 1.0,
            $pattern === '*' && $scan['scanned'] > 0 => max(1.0, $total_keys / $scan['scanned']),
            default => null,
        };
    }

    /**
     * The shape of a key, e.g. 'user:12:posts' and 'user:345:posts' are both 'user:{id}:posts'.
     */
    public function keyPattern(string $key, string $separator): string {
        $parts = $separator !== '' ? explode($separator, $key) : [$key];

        foreach ($parts as $i => $part) {
            $parts[$i] = $this->part_patterns[$part] ?? $this->partPattern($part);
        }

        return implode($separator, $parts);
    }

    /**
     * Pattern of one key part, every part except plain numbers is cached.
     */
    private function partPattern(string $part): string {
        // {uuid} and {hash} need at least 16 characters, {date} and {id} need a digit.
        if (strlen($part) < 16 && ctype_digit($part)) {
            return '{id}';
        }

        $pattern = $part;

        if (strlen($part) >= 16 || strpbrk($part, '0123456789') !== false) {
            foreach ($this->pattern_tokens as $regex => $token) {
                $replaced = preg_replace($regex, $token, $part);

                if ($replaced !== $part) {
                    $pattern = $replaced;
                    break;
                }
            }
        }

        if (count($this->part_patterns) < 10_000) {
            $this->part_patterns[$part] = $pattern;
        }

        return $pattern;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function analysisTab(): array {
        $depth = max(1, min((int) Http::get('depth', 1), 5));

        $data = $this->sampleForm() + [
                'depth'    => $depth,
                'keysizes' => $this->keySizes(),
                'analysis' => null,
            ];

        if (Http::get('analyze') === null) {
            return $data;
        }

        $context = $this->analysisContext();
        $options = $this->analysisOptions($depth, $context);
        $this->resetTopThresholds();
        $stats = $this->emptyStats();

        $scan = $this->scanSample($data['pattern'], $data['sample_size'], false, function (string $key, array $info) use (&$stats, $options): void {
            $this->collectKey($stats, $key, $info, $options);
        });

        if ($scan['scanned'] === 0) {
            return $data + ['tab_message' => 'No keys matched the pattern.'];
        }

        $context['scale'] = $this->sampleScale($scan, $data['pattern'], $data['total_keys']);
        $context['complete'] = $scan['complete'];
        $data['analysis'] = $this->analysisResult($stats, $depth, $data['total_keys'], $context);

        // One call per key, but only for the few biggest ones.
        foreach ($data['analysis']['top_memory'] as $i => $row) {
            try {
                $data['analysis']['top_memory'][$i]['encoding'] = $this->redis->keyEncoding($row['key']);
            } catch (Exception) {
                $data['analysis']['top_memory'][$i]['encoding'] = '';
            }
        }

        return $data;
    }

    /**
     * Read the KEYSIZES histogram of the selected database.
     *
     * @return array<string, mixed>|null
     */
    private function keySizes(): ?array {
        try {
            $section = $this->redis->getInfo('keysizes');
        } catch (Exception) {
            return null;
        }

        $db = (int) Http::get('db', $this->servers[$this->current_server]['database'] ?? 0);

        return $this->keySizeDistribution($section, $db);
    }

    /**
     * Redis 8 KEYSIZES histogram of string sizes and collection lengths per database.
     *
     * @param array<int|string, mixed> $section
     *
     * @return array<string, mixed>|null
     */
    public function keySizeDistribution(array $section, int $db = 0): ?array {
        $groups = [];

        foreach (array_keys($section) as $field) {
            if (preg_match('/^db'.$db.'_distrib_(?<type>\w+)_(?<metric>sizes|items)$/', (string) $field, $matches) !== 1) {
                continue;
            }

            $type = $matches['type'];
            $metric = $matches['metric'];

            // In a cluster the same histogram comes back once per node.
            foreach ($this->fieldValues($section, (string) $field) as $histogram) {
                foreach (explode(',', $histogram) as $pair) {
                    if (!str_contains($pair, '=')) {
                        continue;
                    }

                    [$bucket, $count] = explode('=', $pair, 2);

                    if (is_numeric($count)) {
                        $groups[$metric][$type][$bucket] = ($groups[$metric][$type][$bucket] ?? 0) + (int) $count;
                    }
                }
            }
        }

        $distribution = array_values(array_filter(array_map(
            fn (string $metric): ?array => $this->keySizeGroup($groups[$metric] ?? [], $metric),
            array_keys($this->keysize_metrics)
        )));

        return $distribution === [] ? null : ['db' => $db, 'groups' => $distribution];
    }

    /**
     * Turn the histograms of one metric into rows, one per bucket, with a column per data type.
     *
     * @param array<string, array<int|string, int>> $types
     *
     * @return array<string, mixed>|null
     */
    private function keySizeGroup(array $types, string $metric): ?array {
        if ($types === []) {
            return null;
        }

        ksort($types);

        $buckets = [];

        foreach ($types as $histogram) {
            $buckets += $histogram;
        }

        $buckets = array_keys($buckets);
        usort($buckets, fn (int|string $a, int|string $b): int => $this->bucketBound($a) <=> $this->bucketBound($b));

        $totals = array_map(array_sum(...), $types);
        $total = array_sum($totals);
        $rows = [];

        foreach ($buckets as $bucket) {

            $counts = array_map(static function (array $histogram) use ($bucket) {
                return $histogram[$bucket] ?? 0;
            }, $types);

            $count = array_sum($counts);
            $rows[] = [
                'bucket'  => (string) $bucket,
                'counts'  => $counts,
                'count'   => $count,
                'percent' => $this->percent($count, $total),
            ];
        }

        return $this->keysize_metrics[$metric] + [
                'types'  => array_keys($types),
                'totals' => $totals,
                'total'  => $total,
                'rows'   => $rows,
            ];
    }

    /**
     * The lower bound of a bucket, e.g. '4K' is 4096.
     */
    private function bucketBound(int|string $bucket): int {
        $units = ['K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3, 'T' => 1024 ** 4];
        $unit = strtoupper(substr((string) $bucket, -1));

        return (int) $bucket * ($units[$unit] ?? 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, string>>
     */
    private function findingExamples(array $rows, string $column, int $threshold, callable $note): array {
        $examples = [];

        foreach ($rows as $row) {
            if ($row[$column] < $threshold || count($examples) >= $this->finding_examples) {
                break;
            }

            $examples[] = ['key' => $row['key'], 'note' => $note($row)];
        }

        return $examples;
    }

    /**
     * @param array<string, mixed>             $finding
     * @param array<int, array<string, mixed>> $top_memory
     *
     * @return array<string, mixed>|null
     */
    private function bigKeysRecommendation(array $finding, array $top_memory): ?array {
        if ($finding['count'] === 0) {
            return null;
        }

        return [
            'name'       => 'Big keys',
            'status'     => $finding['largest'] >= $this->huge_key_bytes ? 'critical' : 'warning',
            'directive'  => '',
            'detail'     => sprintf(
                '%s of the sampled keys are %s or bigger, the largest is %s.',
                Format::number($finding['count']),
                Format::bytes($this->big_key_bytes),
                Format::bytes($finding['largest'])
            ),
            'suggestion' => 'Every command that touches a big key is slow, and deleting or expiring one blocks the server while it frees the memory. Split them into smaller keys, or keep the payload elsewhere and store only a reference.',
            'keys'       => $this->findingExamples($top_memory, 'size', $this->big_key_bytes, static fn (array $row): string => Format::bytes($row['size'])),
        ];
    }

    /**
     * @param array<string, mixed>             $finding
     * @param array<int, array<string, mixed>> $top_length
     *
     * @return array<string, mixed>|null
     */
    private function longCollectionsRecommendation(array $finding, array $top_length): ?array {
        if ($finding['count'] === 0) {
            return null;
        }

        return [
            'name'       => 'Long collections',
            'status'     => 'warning',
            'directive'  => '',
            'detail'     => sprintf(
                '%s of the sampled keys hold %s items or more, the longest holds %s.',
                Format::number($finding['count']),
                Format::number($this->long_collection_items),
                Format::number($finding['longest'])
            ),
            'suggestion' => 'Commands that walk a whole collection (HGETALL, SMEMBERS, LRANGE 0 -1) are O(N) and block the server for the whole walk. Read them with the SCAN family (HSCAN, SSCAN, ZSCAN) instead, or shard the key.',
            'keys'       => $this->findingExamples($top_length, 'items', $this->long_collection_items, static fn (array $row): string => Format::number($row['items']).' items'),
        ];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|null
     */
    private function noExpiryRecommendation(array $summary, array $context, bool $has_memory): ?array {
        $share = $this->percent($summary['no_expiry']['count'], $summary['scanned']);

        if ($share < 50.0 || !isset($context['maxmemory'])) {
            return null;
        }

        $policy = (string) ($context['maxmemory_policy'] ?? '');
        $counts = Format::number($summary['no_expiry']['count']).($has_memory ? ', '.Format::bytes($summary['no_expiry']['memory']) : '');
        $detail = sprintf('%s%% of the sampled keys (%s) never expire.', Format::number($share, 2), $counts);

        // volatile-* may only evict keys that have a TTL, so without one there is nothing to reclaim.
        if ($context['maxmemory'] > 0 && str_starts_with($policy, 'volatile-')) {
            return [
                'name'       => 'Keys without a TTL',
                'status'     => 'critical',
                'directive'  => 'maxmemory-policy',
                'detail'     => $detail.' The policy is "'.$policy.'", which may only evict keys that have one.',
                'suggestion' => 'Once maxmemory is reached Redis will have almost nothing it is allowed to evict, and writes will start failing even though most of the memory is reclaimable. Give these keys a TTL, or switch to an allkeys-* policy.',
                'keys'       => [],
            ];
        }

        if ($context['maxmemory'] <= 0) {
            return [
                'name'       => 'Keys without a TTL',
                'status'     => 'warning',
                'directive'  => 'maxmemory',
                'detail'     => $detail.' No memory limit is set.',
                'suggestion' => 'Nothing bounds the keyspace, so it grows until the machine runs out of memory and Redis is killed. Set maxmemory together with a policy, or give the keys a TTL.',
                'keys'       => [],
            ];
        }

        if ($policy === 'noeviction') {
            return [
                'name'       => 'Keys without a TTL',
                'status'     => 'warning',
                'directive'  => 'maxmemory-policy',
                'detail'     => $detail.' The policy is "noeviction".',
                'suggestion' => 'Nothing will be removed to make room, so writes fail once maxmemory is reached. Give the keys a TTL, or pick an eviction policy.',
                'keys'       => [],
            ];
        }

        return null; // an allkeys-* policy with a limit set reclaims these on its own
    }

    /**
     * @param array<string, mixed> $finding
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|null
     */
    private function hashEncodingRecommendation(array $finding, array $context): ?array {
        if ($finding['count'] === 0 || !isset($context['hash_limit'], $context['hash_directive'])) {
            return null;
        }

        return [
            'name'       => 'Hashes past the listpack limit',
            'status'     => 'info',
            'directive'  => $context['hash_directive'].' = '.Format::number($context['hash_limit']),
            'detail'     => sprintf(
                '%s of the sampled hashes hold more than %s fields.',
                Format::number($finding['count']),
                Format::number($context['hash_limit'])
            ),
            'suggestion' => 'Past that many fields a hash drops the compact listpack encoding for a hashtable, which costs several times more memory per field. Raising the limit trades CPU for memory, splitting the hash keeps both down.',
            'keys'       => $finding['keys'],
        ];
    }

    /**
     * A minute in which many more keys expire than in an average one: a wave of misses that all reload at once.
     *
     * @param array<int, array{count: int, keys: array<int, string>}> $minutes
     *
     * @return array<string, mixed>|null
     */
    private function expiryWaveRecommendation(array $minutes): ?array {
        if ($minutes === []) {
            return null;
        }

        $minute = (int) array_key_first($minutes);

        foreach ($minutes as $next => $bucket) {
            if ($bucket['count'] > $minutes[$minute]['count']) {
                $minute = $next;
            }
        }

        $count = $minutes[$minute]['count'];
        $expiring = array_sum(array_column($minutes, 'count'));
        // From now to the last minute in which a sampled key expires, empty minutes included.
        $average = $expiring / (max(array_keys($minutes)) + 1);

        if ($count < $this->expiry_wave_keys || $count < $average * $this->expiry_wave_ratio) {
            return null;
        }

        $at = time() + $minute * 60;

        return [
            'name'       => 'Keys expiring at once',
            'status'     => 'warning',
            'directive'  => '',
            'detail'     => sprintf(
                '%s of the sampled keys (%s%% of those that expire within a week) expire in the same minute, in %s (%s).',
                Format::number($count),
                Format::number($this->percent($count, $expiring), 2),
                $minute > 0 ? Format::seconds($minute * 60, false, 2) : 'less than a minute',
                Format::time($at)
            ),
            'suggestion' => 'Keys written together with the same TTL expire together, every client then misses at once and reloads them from the backend (a cache stampede). Add a random jitter to the TTL when writing, e.g. ±10%, or refresh popular keys before they expire.',
            'keys'       => array_map(static fn (string $key): array => ['key' => $key, 'note' => ''], $minutes[$minute]['keys']),
        ];
    }

    /**
     * @param array<string, mixed> $findings
     *
     * @return array<string, mixed>|null
     */
    private function longNamesRecommendation(array $findings, int $scanned): ?array {
        $average = $scanned > 0 ? $findings['name_bytes'] / $scanned : 0;
        $long = $findings['long_names']['count'];

        if ($average < $this->long_name_average && ($long < 10 || $this->percent($long, $scanned) < 1.0)) {
            return null;
        }

        return [
            'name'       => 'Long key names',
            'status'     => 'info',
            'directive'  => '',
            'detail'     => sprintf(
                '%s of the sampled keys have names of %s bytes or more, the average name is %s bytes.',
                Format::number($long),
                Format::number($this->long_name_bytes),
                Format::number($average)
            ),
            'suggestion' => 'Every key name is kept in memory, sent to the replicas and in every command that uses the key. Shorten long prefixes, and hash long natural identifiers instead of embedding them, while keeping the names readable.',
            'keys'       => array_map(
                static fn (array $row): array => ['key' => $row['key'], 'note' => Format::number($row['bytes']).' bytes'],
                $this->topRows($findings['long_names']['keys'], 'bytes', $this->finding_examples)
            ),
        ];
    }

    /**
     * @param array<string, mixed> $analysis
     * @param array<string, mixed> $findings
     * @param array<string, mixed> $context
     *
     * @return array<int, array<string, mixed>>
     */
    private function recommendations(array $analysis, array $findings, array $context): array {
        $recommendations = array_values(array_filter([
            // Without MEMORY USAGE there is no size to call a key big by.
            $analysis['memory'] ? $this->bigKeysRecommendation($findings['big_keys'], $analysis['top_memory']) : null,
            $this->longCollectionsRecommendation($findings['long_collections'], $analysis['top_length']),
            $this->noExpiryRecommendation($analysis['summary'], $context, $analysis['memory']),
            $this->hashEncodingRecommendation($findings['big_hashes'], $context),
            $this->expiryWaveRecommendation($findings['expiry_minutes']),
            $this->longNamesRecommendation($findings, $analysis['summary']['scanned']),
        ]));

        usort($recommendations, fn (array $a, array $b): int => ($this->status_order[$a['status']] ?? PHP_INT_MAX) <=> ($this->status_order[$b['status']] ?? PHP_INT_MAX));

        return $recommendations;
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @return array<int, array<string, string>>
     */
    private function summaryTiles(array $summary, int $total_keys, int $depth, bool $has_memory, ?float $scale = null, bool $complete = false): array {
        $share = $total_keys > 0 ? ($summary['scanned'] / $total_keys) * 100 : 0;

        $tiles = [
            [
                'label' => 'Keys scanned',
                'value' => Format::number($summary['scanned']),
                'note'  => ($complete ? 'every matching key, ' : '').Format::number($share, 2).'% of '.Format::number($total_keys).' keys in the database',
            ],
        ];

        if ($has_memory) {
            $estimate = match (true) {
                $scale === null => '',
                $complete => ', all of it measured',
                default => ', ~'.Format::bytes((int) round($summary['memory'] * $scale)).' in the whole database',
            };

            $tiles[] = [
                'label' => 'Memory in sample',
                'value' => Format::bytes($summary['memory']),
                'note'  => Format::bytes($summary['avg_memory']).' per key on average'.$estimate,
            ];
        }

        $tiles[] = [
            'label' => 'Namespaces',
            'value' => Format::number($summary['namespaces']),
            'note'  => 'at depth '.$depth,
        ];

        $tiles[] = [
            'label' => 'Keys without TTL',
            'value' => Format::number($summary['no_expiry']['count']),
            'note'  => ($has_memory ? Format::bytes($summary['no_expiry']['memory']).', never' : 'never').' expire on their own',
        ];

        return $tiles;
    }

    /**
     * @param array<int, string>       $keys
     * @param array<int|string, mixed> $pipeline
     * @param array<string, mixed>     $context Server settings for the recommendations, see analysisContext().
     *
     * @return array<string, mixed>
     */
    public function analyzeKeys(array $keys, array $pipeline, int $depth, int $total_keys, array $context = []): array {
        $options = $this->analysisOptions($depth, $context);

        $this->resetTopThresholds();
        $stats = $this->emptyStats();

        foreach ($keys as $key) {
            // A key can expire between the SCAN and the pipeline call.
            if (isset($pipeline[$key])) {
                $this->collectKey($stats, $key, $pipeline[$key], $options);
            }
        }

        return $stats['scanned'] > 0 ? $this->analysisResult($stats, $depth, $total_keys, $context) : [];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array{separator: string, depth: int, hash_limit: int|null}
     */
    private function analysisOptions(int $depth, array $context): array {
        return [
            'separator'  => (string) ($this->servers[$this->current_server]['separator'] ?? ':'),
            'depth'      => $depth,
            'hash_limit' => $context['hash_limit'] ?? null,
        ];
    }

    /**
     * Everything the loop tallies into, in one place.
     *
     * @return array<string, mixed>
     */
    private function emptyStats(): array {
        return [
            'scanned'         => 0,
            'memory'          => 0,
            'memory_reported' => false,
            'no_expiry'       => ['count' => 0, 'memory' => 0],
            'types'           => [],
            'namespaces'      => [],
            'patterns'        => [],
            'expiry'          => array_fill_keys(array_keys($this->ttl_buckets), 0),
            'by_memory'       => [],
            'by_length'       => [],
            'findings'        => [
                'big_keys'         => ['count' => 0, 'largest' => 0],
                'long_collections' => ['count' => 0, 'longest' => 0],
                'big_hashes'       => ['count' => 0, 'keys' => []],
                'expiry_minutes'   => [],
                'name_bytes'       => 0,
                'long_names'       => ['count' => 0, 'keys' => []],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $stats
     * @param array<string, mixed> $info
     * @param array<string, mixed> $options
     */
    private function collectKey(array &$stats, string $key, array $info, array $options): void {
        $size = (int) ($info['size'] ?? 0);
        $type = (string) ($info['type'] ?? 'unknown');
        $ttl = (int) ($info['ttl'] ?? -1);
        // Strings have no item count, only collections do.
        $items = isset($info['count']) ? (int) $info['count'] : null;

        $stats['scanned']++;
        $stats['memory'] += $size;
        $stats['memory_reported'] = $stats['memory_reported'] || $size > 0;

        $stats['types'][$type]['count'] = ($stats['types'][$type]['count'] ?? 0) + 1;
        $stats['types'][$type]['memory'] = ($stats['types'][$type]['memory'] ?? 0) + $size;

        $namespace = $this->namespaceOf($key, $options['separator'], $options['depth']);
        $stats['namespaces'][$namespace]['count'] = ($stats['namespaces'][$namespace]['count'] ?? 0) + 1;
        $stats['namespaces'][$namespace]['memory'] = ($stats['namespaces'][$namespace]['memory'] ?? 0) + $size;

        $pattern = $this->keyPattern($key, $options['separator']);
        $pattern = isset($stats['patterns'][$pattern]) || count($stats['patterns']) < $this->max_patterns ? $pattern : $this->other_patterns;

        $group = $stats['patterns'][$pattern] ?? ['count' => 0, 'memory' => 0, 'largest' => 0, 'no_expiry' => 0];
        $group['count']++;
        $group['memory'] += $size;
        $group['largest'] = max($group['largest'], $size);
        $group['no_expiry'] += $ttl < 0 ? 1 : 0;
        $stats['patterns'][$pattern] = $group;

        if ($ttl < 0) {
            $stats['no_expiry']['count']++;
            $stats['no_expiry']['memory'] += $size;
        } else {
            $stats['expiry'][$this->bucket($ttl, $this->ttl_buckets)]++;
        }

        $row = ['key' => $key, 'type' => $type, 'size' => $size, 'items' => $items];

        $this->collectTop($stats['by_memory'], $row, 'size');

        if ($items !== null) {
            $this->collectTop($stats['by_length'], $row, 'items');
        }

        $this->collectFindings($stats['findings'], $row, $options['hash_limit']);
        $this->collectExpiry($stats['findings']['expiry_minutes'], $key, $ttl);
        $this->collectName($stats['findings'], $key);
    }

    /**
     * Count the keys by the minute they expire in, counted from the time of the sample.
     *
     * @param array<int, array{count: int, keys: array<int, string>}> $minutes
     */
    private function collectExpiry(array &$minutes, string $key, int $ttl): void {
        if ($ttl < 0 || $ttl >= $this->expiry_horizon) {
            return;
        }

        $minute = intdiv($ttl, 60);
        $minutes[$minute] ??= ['count' => 0, 'keys' => []];
        $minutes[$minute]['count']++;

        if (count($minutes[$minute]['keys']) < $this->finding_examples) {
            $minutes[$minute]['keys'][] = $key;
        }
    }

    /**
     * @param array<string, mixed> $findings
     */
    private function collectName(array &$findings, string $key): void {
        $length = strlen($key);
        $findings['name_bytes'] += $length;

        if ($length < $this->long_name_bytes) {
            return;
        }

        $findings['long_names']['count']++;
        $findings['long_names']['keys'][] = ['key' => $key, 'bytes' => $length];

        // Only the longest few are shown.
        if (count($findings['long_names']['keys']) > $this->finding_examples * 10) {
            $findings['long_names']['keys'] = $this->topRows($findings['long_names']['keys'], 'bytes', $this->finding_examples);
        }
    }

    /**
     * @param array<string, mixed> $findings
     * @param array<string, mixed> $row
     */
    private function collectFindings(array &$findings, array $row, ?int $hash_limit): void {
        if ($row['size'] >= $this->big_key_bytes) {
            $findings['big_keys']['count']++;
            $findings['big_keys']['largest'] = max($findings['big_keys']['largest'], $row['size']);
        }

        if ($row['items'] === null) {
            return;
        }

        if ($row['items'] >= $this->long_collection_items) {
            $findings['long_collections']['count']++;
            $findings['long_collections']['longest'] = max($findings['long_collections']['longest'], $row['items']);
        }

        if ($hash_limit !== null && $row['type'] === 'hash' && $row['items'] > $hash_limit) {
            $findings['big_hashes']['count']++;

            if (count($findings['big_hashes']['keys']) < $this->finding_examples) {
                $findings['big_hashes']['keys'][] = ['key' => $row['key'], 'note' => Format::number($row['items']).' fields'];
            }
        }
    }

    /**
     * The biggest patterns with their average and largest key, scaled to the database when the sample allows it.
     *
     * @param array<string, array<string, int>> $patterns
     *
     * @return array<int, array<string, mixed>>
     */
    private function patternRows(array $patterns, string $column, int $total, ?float $scale): array {
        $rows = $this->topGroups($patterns, $column, $total, $this->top_items);

        foreach ($rows as $i => $row) {
            $group = $patterns[$row['name']];
            $rows[$i] += [
                'average'    => (int) round($group['memory'] / $group['count']),
                'largest'    => $group['largest'],
                'no_expiry'  => $this->percent($group['no_expiry'], $group['count']),
                'est_count'  => $scale !== null ? (int) round($group['count'] * $scale) : null,
                'est_memory' => $scale !== null ? (int) round($group['memory'] * $scale) : null,
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $stats
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function analysisResult(array $stats, int $depth, int $total_keys, array $context): array {
        $summary = [
            'scanned'    => $stats['scanned'],
            'memory'     => $stats['memory'],
            'avg_memory' => (int) round($stats['memory'] / $stats['scanned']),
            'no_expiry'  => $stats['no_expiry'],
            'namespaces' => count($stats['namespaces']),
        ];

        // Without MEMORY USAGE every size is 0, so rank and weigh everything by key count instead of showing zeros.
        $has_memory = ($context['memory'] ?? true) && $stats['memory_reported'];
        $column = $has_memory ? 'memory' : 'count';
        $total = $has_memory ? $stats['memory'] : $stats['scanned'];

        $scale = $context['scale'] ?? null;

        $analysis = [
            'summary'       => $summary,
            'memory'        => $has_memory,
            'scale'         => $scale,
            'tiles'         => $this->summaryTiles($summary, $total_keys, $depth, $has_memory, $scale, (bool) ($context['complete'] ?? false)),
            'namespaces'    => $this->topGroups($stats['namespaces'], $column, $total, $this->top_items),
            'patterns'      => $this->patternRows($stats['patterns'], $column, $total, $scale),
            'pattern_count' => count($stats['patterns']),
            'types'         => $this->topGroups($stats['types'], $column, $total),
            'expiry'        => $this->distribution(['No expiry' => $stats['no_expiry']['count']] + $stats['expiry'], $stats['scanned']),
            'top_memory'    => $has_memory ? $this->topRows($stats['by_memory'], 'size', $this->top_items) : [],
            'top_length'    => $this->topRows($stats['by_length'], 'items', $this->top_items),
        ];

        // The top lists double as the examples, so this has to run once they are sorted.
        $analysis['recommendations'] = $this->recommendations($analysis, $stats['findings'], $context);

        return $analysis;
    }
}
