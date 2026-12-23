<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Queue\Events\Looping;
use Robin6750\LaravelConductor\Pool\JobScope;
use Illuminate\Support\Facades\Redis;

final class QueueFleet
{
    private static int $next = 0;

    private static function key(): string
    {
        return config('conductor.panel_prefix').':fleet:' . config('conductor.scope');
    }

    /** A long job cannot emit Looping. The parent still knows the live PID. */
    public static function managed(array $running, array $exited): void
    {
        if (!config('conductor.panel_metrics')) {
            return;
        }
        $pod = config('conductor.pod_name') ?: gethostname();
        $container = config('conductor.container_name') ?: null;
        $members = [];
        foreach ([$exited, $running] as $group) {
            foreach ($group as $pid => $queue) {
                $members[] = json_encode([$pod, $container, $pid, 'redis', $queue], JSON_THROW_ON_ERROR);
            }
        }
        Redis::connection(config('conductor.metrics_connection'))->eval(<<<'LUA'
for i=3,#ARGV do
    if i <= tonumber(ARGV[2])+2 then
        redis.call('ZREM', KEYS[1], ARGV[i])
    else
        redis.call('ZADD', KEYS[1], ARGV[1], ARGV[i])
    end
end
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', ARGV[1]-90)
redis.call('EXPIRE', KEYS[1], 120)
LUA, 1, self::key(), time(), count($exited), ...$members);
    }

    /** Idle workers also emit Looping. Never return a value to the halting event dispatcher. */
    public static function heartbeat(Looping $event): void
    {
        $now = time();
        if ($now < self::$next || !config('conductor.panel_metrics')) {
            return;
        }
        self::$next = $now + 15;
        try {
            $pod = config('conductor.pod_name') ?: gethostname();
            $container = config('conductor.container_name') ?: null;
            $connection = $event->connectionName ?: config('queue.default');
            $queues = $event->queue ?: config("queue.connections.$connection.queue", 'default');
            $member = json_encode([$pod, $container, getmypid(), $connection, $queues], JSON_THROW_ON_ERROR);
            Redis::connection(config('conductor.metrics_connection'))->eval(<<<'LUA'
redis.call('ZADD', KEYS[1], ARGV[1], ARGV[2])
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', ARGV[1]-90)
redis.call('EXPIRE', KEYS[1], 120)
LUA, 1, self::key(), $now, $member);
            if ($queues === 'io' && ($pools = JobScope::stats())) {
                Redis::connection(config('conductor.metrics_connection'))->eval(<<<'LUA'
redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
return redis.call('EXPIRE', KEYS[1], 150)
LUA, 1, self::key().':leases:'.intdiv($now, 60), $member,
                    json_encode(['time' => $now, 'pools' => $pools], JSON_THROW_ON_ERROR));
            }
            if ($container) {
                $sample = QueueContainerUsage::sample();
                $resource = self::key() . ':usage:' . intdiv($now, 60);
                Redis::connection(config('conductor.metrics_connection'))->eval(<<<'LUA'
redis.call('HSET', KEYS[1], ARGV[1], ARGV[2])
redis.call('EXPIRE', KEYS[1], 150)
LUA, 1, $resource, "$pod/$container", json_encode(['time' => $now] + $sample, JSON_THROW_ON_ERROR));
            }
        } catch (\Throwable) {
            // Do not interrupt consumption on a monitoring failure.
        }
    }

    public function snapshot(array $rows, ?array $metrics): array
    {
        $members = Redis::connection(config('conductor.metrics_connection'))->zrangebyscore(self::key(), time() - 89, '+inf', ['withscores' => true]);
        $plans = config('conductor.pools', []);
        $report = $this->summarize($members, $rows, $metrics, $plans, config('conductor.pool_aliases', []));
        try {
            $cache = cache()->store('redis');
            $key = self::key().':idle:v1';
            $idle = (new QueueIdleCapacity())->sample($report, $rows, $metrics, $cache->get($key, []), intdiv(time(), 60));
            $cache->put($key, $idle ?? [], 180);
            $report['idle'] = $idle;
        } catch (\Throwable) {
            // Idle history is optional and must not affect the live fleet report.
        }
        try {
            (new QueueScaleDown())->apply($report, $rows, $metrics, $plans, config('conductor.queues', []), self::key());
        } catch (\Throwable) {
            // Failed history reads must not hide live counts or scale-up advice.
        }
        try {
            $minute = intdiv(time(), 60);
            foreach ([$minute - 1, $minute] as $period) {
                $usage = Redis::connection(config('conductor.metrics_connection'))->hgetall(self::key() . ':usage:' . $period);
                foreach ($usage as $key => $raw) {
                    $sample = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                    if (isset($report['instances'][$key]) && $sample['time'] > time() - 90) {
                        $report['instances'][$key]['usage'] = $sample;
                    }
                }
            }
        } catch (\Throwable) {
            // Missing resource counters must not suppress the heartbeat inventory.
        }
        try {
            $minute = intdiv(time(), 60);
            $samples = [];
            foreach ([$minute - 1, $minute] as $period) {
                $key = self::key().':leases:'.$period;
                $samples = array_replace($samples, Redis::connection(config('conductor.metrics_connection'))->hgetall($key));
            }
            foreach (array_intersect_key($samples, $members) as $member => $raw) {
                $sample = json_decode($raw, true);
                if (($sample['time'] ?? 0) < time() - 90) {
                    continue;
                }
                foreach ($sample['pools'] as $name => $stats) {
                    $row = $report['connection_pools'][$name] ?? ['processes' => 0, 'wait_p99_ms' => 0];
                    ++$row['processes'];
                    foreach (['limit', 'idle', 'created', 'discarded', 'timeouts'] as $metric) {
                        $row[$metric] = ($row[$metric] ?? 0) + $stats[$metric];
                    }
                    $row['peak'] = max($row['peak'] ?? 0, $stats['peak']);
                    $row['wait_p99_ms'] = max($row['wait_p99_ms'], $stats['wait_p99_ms']);
                    $report['connection_pools'][$name] = $row;
                }
            }
        } catch (\Throwable) {
            // Connection telemetry is optional and never feeds scaling decisions.
        }
        try {
            $key = self::key().':process-preview:v1';
            $cache = cache()->store('redis');
            $preview = QueueProcessPreview::sample(
                QueuePodRecommendations::guardRollout($report), $rows, $metrics,
                config('conductor.process_preview', []), $cache->get($key, []), intdiv(time(), 60)
            );
            if ($preview) {
                $cache->put($key, $preview, 150);
                $report['process_preview'] = $preview;
            }
        } catch (\Throwable) {
            // Simulation must never interrupt fleet or HPA sampling.
        }
        return $report;
    }

    public function summarize(array $members, array $rows, ?array $metrics, array $plans = [], array $aliases = []): array
    {
        $pods = $instances = $listeners = $capacity = [];
        $shared = [];
        $unknown = false;
        foreach ($members as $member => $seen) {
            [$pod, $container, $pid, $connection, $queues] = json_decode($member, true, flags: JSON_THROW_ON_ERROR);
            $pods[$pod] = true;
            $unknown = $unknown || !$container;
            $key = "$pod/$container";
            $instances[$key] ??= ['pod' => $pod, 'container' => $container, 'workers' => 0, 'queues' => [], 'seen' => 0];
            $instances[$key]['workers']++;
            $instances[$key]['seen'] = max($instances[$key]['seen'], (int) $seen);
            foreach (explode(',', $queues) as $queue) {
                $label = "$connection / $queue";
                if (str_contains($queues, ',')) {
                    $shared[$label] = true;
                }
                $instances[$key]['queues'][$label] = ($instances[$key]['queues'][$label] ?? 0) + 1;
                $listeners[$label][$key] = $instances[$key]['queues'][$label];
            }
        }
        ksort($instances);
        $pools = $limits = [];
        foreach (array_unique([...array_keys($plans), 'smart-worker']) as $role) {
            $pools[$role] = ['pods' => 0, 'extra' => null, 'processes' => 0];
            foreach ($plans[$role] ?? [] as $plan) {
                foreach ($plan['queue'] as $queue) {
                    // Multiple queues share one Supervisor cap. Do not allocate it repeatedly.
                    $limits[$plan['connection'] . ' / ' . $queue][$role] = count($plan['queue']) === 1
                        ? (int) $plan['maxProcesses'] : 0;
                }
            }
        }
        foreach ($instances as $key => $instance) {
            $role = $aliases[$instance['container']] ?? $instance['container'];
            $instances[$key]['role'] = $role;
            if (isset($pools[$role])) {
                ++$pools[$role]['pods'];
            }
        }
        foreach ($rows as $row) {
            $label = $row['connection'] . ' / ' . $row['queue'];
            $counts = $listeners[$label] ?? [];
            $stats = $metrics['groups']['queues'][$label] ?? [];
            $backlog = $row['data_status'] === 'ok' ? QueueBacklog::pending($row) : null;
            $roles = array_unique(array_column(array_intersect_key($instances, $counts), 'role'));
            $role = count($roles) === 1 ? reset($roles) : null;
            $extra = $processes = null;
            $workers = array_sum($counts);
            $max = $limits[$label][$role] ?? 0;
            if ($role === 'smart-worker' && config('conductor.elastic_workers', false)) {
                $max = config('conductor.process_preview', [])[$label][1] ?? 0;
            } elseif ($role === 'smart-worker' && min($counts) === max($counts)) {
                $max = min($counts);
            }
            if ($max && !isset($shared[$label]) && !$unknown && count($limits[$label] ?? []) <= 1 && count($counts) === $pools[$role]['pods']
                && max($counts) <= $max && $backlog !== null && empty($metrics['overflow'])
                && ($stats['runtime_ms']['n'] ?? 0) >= 30 && $stats['runtime_ms'][90] > 0
                && !$stats['failed'] && !$stats['released'] && !$row['expired_reserved_count']) {
                $needed = (int) ceil(($stats['in'] / 15 + $backlog / 10) * $stats['runtime_ms'][90] / 45000);
                $processes = max(0, min($needed, count($counts) * $max) - $workers);
                $extra = max(0, (int) ceil($needed / $max) - count($counts));
                $pools[$role]['extra'] = max($pools[$role]['extra'] ?? 0, $extra);
                $pools[$role]['processes'] += $processes;
            }
            if ($counts || $backlog || $stats) {
                $capacity[$label] = compact('workers', 'backlog', 'extra', 'processes') +
                    ['role' => implode(' + ', $roles), 'instances' => count($counts),
                        'shared' => isset($shared[$label]) || count($roles) !== 1
                            || count($limits[$label] ?? []) > 1 || ($limits[$label][$role] ?? null) === 0];
            }
        }
        uasort($capacity, static fn ($a, $b) => [$b['extra'] ?? -1, $b['backlog']] <=> [$a['extra'] ?? -1, $a['backlog']]);
        return ['pods' => count($pods), 'containers' => $unknown ? null : count($instances),
            'workers' => count($members), 'instances' => $instances, 'capacity' => $capacity,
            'pools' => $pools];
    }
}
