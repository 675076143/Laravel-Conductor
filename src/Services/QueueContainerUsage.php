<?php

namespace Robin6750\LaravelConductor\Services;

final class QueueContainerUsage
{
    private static ?array $previous = null;

    /** Container counters, not summed process RSS. CPU is the mean cores used between samples. */
    public static function sample(string $root = '/sys/fs/cgroup'): array
    {
        $read = static fn ($path) => is_readable("$root/$path") ? trim((string) @file_get_contents("$root/$path")) : '';
        $v2 = is_file("$root/cgroup.controllers");
        $memory = $read($v2 ? 'memory.current' : 'memory/memory.usage_in_bytes');
        $limit = $read($v2 ? 'memory.max' : 'memory/memory.limit_in_bytes');
        if ($v2) {
            preg_match('/^usage_usec (\d+)/m', $read('cpu.stat'), $match);
            $used = isset($match[1]) ? $match[1] * 1000 : null;
            [$quota, $period] = array_pad(explode(' ', $read('cpu.max')), 2, '');
        } else {
            $used = $read('cpuacct/cpuacct.usage');
            $quota = $read('cpu/cpu.cfs_quota_us');
            $period = $read('cpu/cpu.cfs_period_us');
        }
        $now = hrtime(true);
        $cpu = null;
        if (is_numeric($used)) {
            if (self::$previous) {
                [$last, $start] = self::$previous;
                if ($used >= $last && $now > $start && $now - $start <= 90000000000) {
                    $cpu = round(($used - $last) / ($now - $start), 3);
                }
            }
            self::$previous = [$used, $now];
        }
        return [
            'cpu' => $cpu,
            'cores' => is_numeric($quota) && $quota > 0 && is_numeric($period) && $period > 0 ? round($quota / $period, 3) : null,
            'memory' => ctype_digit($memory) ? round($memory / 1048576, 1) : null,
            'limit' => ctype_digit($limit) && $limit > 0 && $limit < 2 ** 60 ? round($limit / 1048576, 1) : null,
        ];
    }
}
