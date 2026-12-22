<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Support\Facades\Redis;

final class QueueContainerMemory
{
    private static int $next = 0;

    // Linux stat 第 22 列是进程启动时刻，防止 PID 被复用后关联旧任务。
    private static function birth(int $pid): ?string
    {
        $stat = (string) @file_get_contents("/proc/$pid/stat");
        return explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[19] ?? null;
    }

    private static function path(int $pid): string
    {
        $scope = substr(hash('sha256', config('conductor.panel_prefix').':'.config('conductor.scope')), 0, 16);
        return "/dev/shm/conductor-$scope-$pid.json";
    }

    // 任务边界只更新容器本地 tmpfs，不为每个任务增加 Redis 往返。
    public static function track(array $fields, bool $running): void
    {
        static $birth;
        try {
            if (!config('conductor.memory_details') || !config('conductor.panel_metrics') || !config('conductor.container_name') || !is_writable('/dev/shm')) {
                return;
            }
            $pid = getmypid();
            $path = self::path($pid);
            if (!$birth) {
                $birth = self::birth($pid);
                if (!$birth) {
                    return;
                }
                register_shutdown_function(static fn () => @unlink($path));
            }
            $name = class_basename((string) $fields['job_name']);
            if (!preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                $name = '(其他)';
            }
            $command = strtok((string) ($fields['command'] ?? ''), " \t\r\n");
            if ($command && preg_match('/^[a-zA-Z][a-zA-Z0-9_:.-]{0,119}$/D', $command)) {
                $name .= ' · '.$command;
            }
            $data = json_encode(['birth'=>$birth, 'name'=>mb_substr($name, 0, 180),
                'queue'=>mb_substr((string) $fields['queue'], 0, 100),
                'running'=>$running, 'at'=>time()], JSON_THROW_ON_ERROR);
            $tmp = @tempnam('/dev/shm', 'queue-');
            if (!$tmp || @file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $path)) {
                @unlink($path);
                if ($tmp) {
                    @unlink($tmp);
                }
            }
        } catch (\Throwable) {
            // 监控异常不影响任务。
        }
    }

    private static function key(string $instance): string
    {
        return config('conductor.panel_prefix').':memory:v1:'.config('conductor.scope').':'.hash('sha256', $instance);
    }

    public static function heartbeat(): void
    {
        $now = time();
        if (!config('conductor.memory_details') || $now < self::$next || !config('conductor.panel_metrics') || !config('conductor.container_name')) {
            return;
        }
        self::$next = $now + 30;
        try {
            $instance = (config('conductor.pod_name') ?: gethostname()).'/'.config('conductor.container_name');
            $key = self::key($instance);
            $redis = Redis::connection(config('conductor.metrics_connection'));
            // Every process loops. Only one per container reads cgroup and /proc in each minute.
            $minute = intdiv($now, 60);
            if (!$redis->eval("return redis.call('set', KEYS[1], '1', 'NX', 'EX', 75)", 1, "$key:lock:$minute")) {
                return;
            }
            $sample = self::sample();
            if ($sample === null) {
                return;
            }
            $sample['time'] = $now;
            $redis->eval(<<<'LUA'
redis.call('hset', KEYS[1], 'latest', ARGV[1], ARGV[2], ARGV[3])
redis.call('expire', KEYS[1], 3900)
LUA, 1, $key, json_encode($sample, JSON_THROW_ON_ERROR), $minute % 60,
                json_encode([$now, $sample['used']], JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // Monitoring failures must not prevent the worker from claiming its next job.
        }
    }

    public static function sample(string $root = '/sys/fs/cgroup', string $proc = '/proc'): ?array
    {
        $v2 = is_file("$root/cgroup.controllers");
        $dir = $v2 ? $root : "$root/memory";
        $read = static fn ($name) => trim((string) @file_get_contents("$dir/$name"));
        $bytes = static fn ($n) => is_numeric($n) ? round($n / 1048576, 1) : null;
        $current = $read($v2 ? 'memory.current' : 'memory.usage_in_bytes');
        if (!ctype_digit($current)) {
            return null;
        }
        $limit = $read($v2 ? 'memory.max' : 'memory.limit_in_bytes');
        $peak = $read($v2 ? 'memory.peak' : 'memory.max_usage_in_bytes');
        $stat = $read('memory.stat');
        $events = $read($v2 ? 'memory.events' : 'memory.oom_control');
        $field = static fn ($text, $key) => preg_match('/^'.$key.'\s+(\d+)$/m', $text, $m) ? (int) $m[1] : null;
        $anon = $v2 ? $field($stat, 'anon') : ($field($stat, 'total_rss') ?? $field($stat, 'rss'));
        $file = $v2 ? $field($stat, 'file') : ($field($stat, 'total_cache') ?? $field($stat, 'cache'));
        $inactive = $v2 ? $field($stat, 'inactive_file') : ($field($stat, 'total_inactive_file') ?? $field($stat, 'inactive_file'));
        $processes = [];
        $pids = array_unique(explode("\n", $read('cgroup.procs')));
        if (in_array((string) getmypid(), $pids, true)) {
            foreach (array_slice($pids, 0, 256) as $pid) {
                if (!ctype_digit($pid) || (int) $pid <= 0) {
                    continue;
                }
                $status = (string) @file_get_contents("$proc/$pid/status");
                if (!preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $rss)) {
                    continue;
                }
                $process = ['pid' => (int) $pid, 'rss' => round($rss[1] / 1024, 1)];
                foreach (['RssAnon', 'RssFile', 'RssShmem'] as $name) {
                    $process[$name] = preg_match('/^'.$name.':\s+(\d+) kB/m', $status, $m) ? round($m[1] / 1024, 1) : null;
                }
                $processes[] = $process;
            }
        }
        usort($processes, static fn ($a, $b) => $b['rss'] <=> $a['rss']);
        $processes = array_slice($processes, 0, 10);
        foreach ($processes as $i => $row) {
            $pid = $row['pid'];
            $job = json_decode((string) @file_get_contents(self::path($pid), false, null, 0, 4096), true);
            if (isset($job['birth'], $job['name'], $job['queue'], $job['running'], $job['at'])
                && $job['birth'] === self::birth($pid)) {
                $processes[$i]['job'] = $job;
            }
        }
        return [
            'used' => $bytes($current),
            'limit' => ctype_digit($limit) && $limit > 0 && $limit < 2 ** 60 ? $bytes($limit) : null,
            'peak' => $bytes($peak), 'anon' => $bytes($anon), 'file' => $bytes($file),
            'working' => $inactive === null ? null : $bytes(max(0, $current - $inactive)),
            'oom' => $field($events, 'oom_kill'),
            'processes' => $processes,
        ];
    }

    public static function report(string $instance, int $minutes): array
    {
        $now = time();
        $history = [];
        $latest = null;
        try {
            $raw = Redis::connection(config('conductor.metrics_connection'))->hgetall(self::key($instance));
            $latest = json_decode($raw['latest'] ?? '', true);
            unset($raw['latest']);
            foreach ($raw as $point) {
                [$at, $used] = json_decode($point, true, flags: JSON_THROW_ON_ERROR);
                $age = intdiv($now, 60) - intdiv($at, 60);
                if ($age >= 0 && $age < $minutes && $at <= $now) {
                    $history[$minutes - 1 - $age] = [$at, $used];
                }
            }
            ksort($history);
        } catch (\Throwable) {
            // The last fleet snapshot is still available without detailed counters.
        }
        if (!isset($latest['time']) || $latest['time'] > $now || $latest['time'] < $now - 90) {
            $latest = null;
        }
        return compact('latest', 'history');
    }
}
