<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca\Dashboards\Server;

use JsonException;
use RobiNN\Pca\Config;
use RobiNN\Pca\Format;
use RobiNN\Pca\Helpers;
use Throwable;

trait ServerResources {
    /**
     * Last /proc/stat sample, kept in the cache file for the next refresh.
     *
     * @var array{total: int, idle: int, time: float}|null
     */
    private ?array $cpu_sample = null;

    /**
     * CPU, RAM and disk of the machine, what this system can tell.
     *
     * @return array<int, array{label: string, value: string, note: string, percent: float|null}>
     */
    private function resourceTiles(): array {
        $stats = $this->cachedStats();
        $tiles = [];

        if (is_int($stats['cpu'] ?? null)) {
            $tiles[] = ['label' => 'CPU usage', 'value' => $stats['cpu'].'%', 'note' => 'all cores', 'percent' => (float) $stats['cpu']];
        }

        foreach (['memory' => 'RAM', 'disk' => 'Disk'] as $name => $label) {
            $usage = $stats[$name] ?? null;

            if (is_array($usage) && (int) $usage['total'] > 0) {
                $tiles[] = $this->usageTile($label, (int) $usage['used'], (int) $usage['total']);
            }
        }

        return $tiles;
    }

    /**
     * @return array{label: string, value: string, note: string, percent: float}
     */
    private function usageTile(string $label, int $used, int $total): array {
        return [
            'label'   => $label,
            'value'   => Format::bytes($used),
            'note'    => 'of '.Format::bytes($total, 0).', '.Format::bytes($total - $used).' free',
            'percent' => round($used / $total * 100, 1),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cachedStats(): array {
        $dir = Config::get('tmpdir', __DIR__.'/../../../tmp');
        $file = $dir.'/pca_server_resources_'.md5(__DIR__).'.json';

        try {
            $cached = null;

            if (is_readable($file)) {
                $cached = Helpers::jsonArray((string) file_get_contents($file)); // a damaged file is replaced below

                if ($cached !== null && (time() - (int) filemtime($file)) < 5) {
                    return $cached;
                }
            }

            // An older file still has the CPU sample of the last refresh.
            $previous = is_array($cached['cpu_sample'] ?? null) ? $cached['cpu_sample'] : null;

            $stats = [
                'cpu'    => $this->cpuUsage($previous),
                'memory' => $this->systemMemory(),
                'disk'   => $this->diskUsage(),
            ];

            if ($this->cpu_sample !== null) {
                $stats['cpu_sample'] = $this->cpu_sample;
            }

            $json = json_encode($stats, JSON_THROW_ON_ERROR);

            if (Helpers::makeDir($dir)) {
                @file_put_contents($file, $json, LOCK_EX);
            }

            return $stats;
        } catch (JsonException) {
            return [];
        }
    }

    /**
     * @return array{total: int, used: int, free: int}|null
     */
    private function diskUsage(): ?array {
        $total = @disk_total_space(__DIR__);
        $free = @disk_free_space(__DIR__);

        if (!is_float($total) || $total <= 0.0 || !is_float($free)) {
            return null;
        }

        return ['total' => (int) $total, 'used' => (int) ($total - $free), 'free' => (int) $free];
    }

    /**
     * @param array<string, mixed>|null $previous CPU sample of the last refresh.
     */
    private function cpuUsage(?array $previous = null): ?int {
        if (PHP_OS_FAMILY === 'Linux') {
            return $this->linuxCpuUsage($previous);
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return $this->windowsStats()['cpu'];
        }

        if (PHP_OS_FAMILY === 'Darwin') {
            $usage = $this->darwinStats()['cpu'];

            // ps reports %cpu per core, normalize the sum to 0-100 across all cores.
            return $usage === null ? null : min(100, max(0, (int) round($usage / max(1, $this->darwinStats()['cores']))));
        }

        if (PHP_OS_FAMILY !== 'BSD') {
            return null;
        }

        $output = $this->shell('top -b -d 2 | grep "CPU: " | tail -1 | awk \'{print $10}\' | grep -Eo \'[0-9]+\.[0-9]+\' | awk \'{ print 100 - $1 }\'');

        return $output === null ? null : min(100, max(0, (int) round((float) $output)));
    }

    /**
     * Usage since the last refresh sample when it is recent, otherwise measured over 0.2 s.
     *
     * @param array<string, mixed>|null $previous
     */
    private function linuxCpuUsage(?array $previous): ?int {
        $first = $this->readProcStat();

        if ($first === null) {
            return null;
        }

        $first['time'] = microtime(true);
        $this->cpu_sample = $first;

        if (isset($previous['total'], $previous['idle'], $previous['time'])) {
            $age = $first['time'] - (float) $previous['time'];
            $usage = $age > 0 && $age <= 60 ? $this->cpuPercent(['total' => (int) $previous['total'], 'idle' => (int) $previous['idle']], $first) : null;

            if ($usage !== null) {
                return $usage;
            }
        }

        usleep(200000);
        $second = $this->readProcStat();

        if ($second === null) {
            return null;
        }

        $this->cpu_sample = $second + ['time' => microtime(true)];

        return $this->cpuPercent($first, $second);
    }

    /**
     * @param array{total: int, idle: int} $first
     * @param array{total: int, idle: int} $second
     */
    private function cpuPercent(array $first, array $second): ?int {
        $total = $second['total'] - $first['total'];
        $idle = $second['idle'] - $first['idle'];

        if ($total <= 0) {
            return null;
        }

        return min(100, max(0, (int) round((1 - $idle / $total) * 100)));
    }

    /**
     * All macOS values from one shell call.
     *
     * @return array{cpu: float|null, cores: int, memsize: int, pagesize: int, vm_stat: string}
     */
    private function darwinStats(): array {
        static $stats = null;

        if ($stats !== null) {
            return $stats;
        }

        $separator = '__PCA_SEPARATOR__';
        $output = (string) $this->shell(
            'ps -A -o %cpu | awk \'{s+=$1} END {print s}\'; echo '.$separator.'; sysctl -n hw.logicalcpu hw.memsize hw.pagesize; echo '.$separator.'; vm_stat'
        );
        $parts = array_map(trim(...), explode($separator, $output));
        $sysctl = preg_split('/\s+/', $parts[1] ?? '') ?: [];

        return $stats = [
            'cpu'      => ($parts[0] ?? '') !== '' ? (float) $parts[0] : null,
            'cores'    => (int) ($sysctl[0] ?? 0),
            'memsize'  => (int) ($sysctl[1] ?? 0),
            'pagesize' => (int) ($sysctl[2] ?? 0),
            'vm_stat'  => $parts[2] ?? '',
        ];
    }

    /**
     * @return array{total: int, idle: int}|null
     */
    private function readProcStat(): ?array {
        $stat = @file_get_contents('/proc/stat');

        if ($stat === false || preg_match('/^cpu\s+(.+)$/m', $stat, $matches) !== 1) {
            return null;
        }

        $values = array_map(intval(...), preg_split('/\s+/', trim($matches[1])) ?: []);

        return [
            'total' => array_sum($values),
            'idle'  => ($values[3] ?? 0) + ($values[4] ?? 0),
        ];
    }

    /**
     * @return array{total: int, used: int, free: int}|null
     */
    private function systemMemory(): ?array {
        $total = 0;
        $used = 0;

        switch (PHP_OS_FAMILY) {
            case 'Darwin':
                $darwin = $this->darwinStats();
                $total = $darwin['memsize'];
                $pagesize = $darwin['pagesize'] ?: $this->intShell('pagesize');
                $vm_stat = $darwin['vm_stat'];

                // Like Activity Monitor's "Memory Used" (App + Wired + Compressed), the reclaimable cache is not counted.
                $used_pages = $this->vmStatPages($vm_stat, 'Anonymous pages')
                    - $this->vmStatPages($vm_stat, 'Pages purgeable')
                    + $this->vmStatPages($vm_stat, 'Pages wired down')
                    + $this->vmStatPages($vm_stat, 'Pages occupied by compressor');
                $used = $used_pages * $pagesize;
                break;
            case 'Linux':
                $cgroup = $this->cgroupMemory();

                if ($cgroup !== null) {
                    [$total, $used] = $cgroup;
                    break;
                }

                $meminfo = (string) @file_get_contents('/proc/meminfo');
                $total = $this->meminfoBytes($meminfo, 'MemTotal');
                $available = $this->meminfoBytes($meminfo, 'MemAvailable');
                $used = $total - $available;
                break;
            case 'BSD':
                $total = $this->intShell('sysctl -n hw.physmem');
                $pagesize = $this->intShell('pagesize');
                $pages = $this->intShell('( sysctl vm.stats.vm.v_cache_count | grep -Eo \'[0-9]+\' ; sysctl vm.stats.vm.v_inactive_count | grep -Eo \'[0-9]+\' ; sysctl vm.stats.vm.v_active_count | grep -Eo \'[0-9]+\' ) | awk \'{s+=$1} END {print s}\'');
                $used = $pages * $pagesize;
                break;
            case 'Windows':
                $win = $this->windowsStats();
                $total = $win['total'];
                $used = $total - $win['free'];
                break;
        }

        if ($total <= 0) {
            return null;
        }

        $used = max(0, min($used, $total));

        return ['total' => $total, 'used' => $used, 'free' => $total - $used];
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function cgroupMemory(): ?array {
        // cgroup v2
        $max = @file_get_contents('/sys/fs/cgroup/memory.max');

        if (is_string($max)) {
            $max = trim($max);

            if (preg_match('/^\d+$/', $max) !== 1) {
                return null;
            }

            $current = (int) @file_get_contents('/sys/fs/cgroup/memory.current');
            $stat = (string) @file_get_contents('/sys/fs/cgroup/memory.stat');
            $inactive_file = preg_match('/^inactive_file (\d+)$/m', $stat, $matches) === 1 ? (int) $matches[1] : 0;

            return [(int) $max, max(0, $current - $inactive_file)];
        }

        // cgroup v1
        $limit = (int) @file_get_contents('/sys/fs/cgroup/memory/memory.limit_in_bytes');

        if ($limit <= 0 || $limit >= 1 << 60) {
            return null;
        }

        $usage = (int) @file_get_contents('/sys/fs/cgroup/memory/memory.usage_in_bytes');
        $stat = (string) @file_get_contents('/sys/fs/cgroup/memory/memory.stat');
        $inactive_file = preg_match('/^total_inactive_file (\d+)$/m', $stat, $matches) === 1 ? (int) $matches[1] : 0;

        return [$limit, max(0, $usage - $inactive_file)];
    }

    /**
     * @return array{cpu: int|null, total: int, free: int}
     */
    private function windowsStats(): array {
        static $stats = null;

        $stats ??= $this->windowsStatsCom() ?? $this->windowsStatsPowershell();

        return $stats;
    }

    /**
     * @return array{cpu: int|null, total: int, free: int}|null
     */
    private function windowsStatsCom(): ?array {
        if (!class_exists('COM')) {
            return null;
        }

        try {
            /** @noinspection PhpFullyQualifiedNameUsageInspection */
            $wmi = new \COM('winmgmts://./root/cimv2');

            $cpu = null;

            foreach ($wmi->ExecQuery("SELECT PercentProcessorTime FROM Win32_PerfFormattedData_PerfOS_Processor WHERE Name='_Total'") as $row) {
                $cpu = min(100, max(0, (int) round((float) $row->PercentProcessorTime)));
            }

            $total = 0;

            foreach ($wmi->ExecQuery('SELECT TotalPhysicalMemory FROM Win32_ComputerSystem') as $row) {
                $total = (int) $row->TotalPhysicalMemory;
            }

            $free = 0;

            foreach ($wmi->ExecQuery('SELECT FreePhysicalMemory FROM Win32_OperatingSystem') as $row) {
                $free = (int) $row->FreePhysicalMemory * 1024;
            }

            return ['cpu' => $cpu, 'total' => $total, 'free' => $free];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{cpu: int|null, total: int, free: int}
     */
    private function windowsStatsPowershell(): array {
        $output = $this->shell('powershell -NoProfile -NonInteractive -Command "'.
            '(Get-CimInstance Win32_PerfFormattedData_PerfOS_Processor | Where-Object Name -eq \'_Total\').PercentProcessorTime; '.
            '(Get-CimInstance Win32_ComputerSystem).TotalPhysicalMemory; '.
            '(Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory"');

        $lines = [];

        if ($output !== null) {
            $lines = preg_split('/\r\n|\n|\r/', $output) ?: [];
        }

        $cpu = isset($lines[0]) && is_numeric(trim($lines[0])) ? min(100, max(0, (int) round((float) $lines[0]))) : null;

        return [
            'cpu'   => $cpu,
            'total' => isset($lines[1]) ? (int) trim($lines[1]) : 0,
            'free'  => isset($lines[2]) ? (int) trim($lines[2]) * 1024 : 0,
        ];
    }

    private function shell(string $command): ?string {
        static $available = null;

        if ($available === null) {
            $disabled = array_map(trim(...), explode(',', (string) ini_get('disable_functions')));
            $available = function_exists('shell_exec') && !in_array('shell_exec', $disabled, true);
        }

        if (!$available) {
            return null;
        }

        // Add the system paths, so tools like sysctl work under a restricted PATH (some PHP-FPM setups).
        if (PHP_OS_FAMILY !== 'Windows') {
            $command = 'export PATH="/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:$PATH"; '.$command;
        }

        $output = @shell_exec($command);

        return is_string($output) && trim($output) !== '' ? trim($output) : null;
    }

    private function intShell(string $command): int {
        return (int) $this->shell($command);
    }

    /**
     * Extract a page count from a `vm_stat` line.
     */
    private function vmStatPages(string $vm_stat, string $label): int {
        return preg_match('/'.preg_quote($label, '/').':\s+(\d+)/', $vm_stat, $matches) === 1 ? (int) $matches[1] : 0;
    }

    /**
     * Extract a /proc/meminfo value (reported in kB) as bytes.
     */
    private function meminfoBytes(string $meminfo, string $key): int {
        return preg_match('/^'.preg_quote($key, '/').':\s+(\d+)/m', $meminfo, $matches) === 1 ? (int) $matches[1] * 1024 : 0;
    }
}
