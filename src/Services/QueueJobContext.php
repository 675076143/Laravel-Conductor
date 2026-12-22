<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Str;

/** 进程内 Job 执行栈；不访问 Redis，支持常驻 worker 和嵌套同步任务。 */
class QueueJobContext
{
    private static ?\WeakMap $routes = null;

    public static function markSmartDispatch(object $job, bool $automatic): void
    {
        self::$routes ??= new \WeakMap();
        self::$routes[$job] = $automatic ? 'auto' : 'explicit';
    }

    private static array $frames = [];
    private static ?string $workerInstance = null;

    public static function nowMs(): int
    {
        return (int) now()->format('Uv');
    }

    /** 区分同名 Laravel connection 实际使用的 Redis 后端，不输出连接凭证。 */
    public static function scope(string $connection): string
    {
        $queue = config('queue.connections', [])[$connection] ?? [];
        $redis = config('database.redis', []);
        $name = $queue['connection'] ?? 'default';
        $backend = $redis[$name] ?? ($redis['clusters'][$name] ?? []);
        $identity = [$connection, $name, $redis['options']['prefix'] ?? ''];
        foreach (isset($backend[0]) ? $backend : [$backend] as $node) {
            $url = isset($node['url']) ? parse_url($node['url']) : [];
            $identity[] = [$url['host'] ?? $node['host'] ?? null, $url['port'] ?? $node['port'] ?? null,
                $url['path'] ?? $node['database'] ?? null];
        }

        return config('conductor.scope', config('app.name', 'laravel')) . ':'
            . substr(hash('sha256', json_encode($identity)), 0, 12);
    }

    /** 仅给已知包装任务附加安全标识，不反序列化 payload 中的 command。 */
    public static function payloadFields($connection, $queue, array $payload): array
    {
        try {
            $job = $payload['data']['commandName'] ?? null;
            $fields = [];
            if (is_object($job) && isset(self::$routes[$job])) {
                $fields['smart_route'] = self::$routes[$job];
                unset(self::$routes[$job]);
            }
            if ($job instanceof \Robin6750\LaravelConductor\CommandLabel) {
                $fields['command'] = strtok($job->commandLabel(), " \t\r\n");
            }
            if ($job instanceof \Robin6750\LaravelConductor\ObservationMetadata) {
                $probe = $job->observationMetadata()['probe_run_id'] ?? null;
                if (is_string($probe) && preg_match('/^[a-zA-Z0-9_.:-]{1,120}$/D', $probe)) {
                    $fields['probe_run_id'] = $probe;
                }
            }
            return $fields ? ['queue_observation' => $fields] : [];
        } catch (\Throwable) {
            // 观测元数据失败不影响框架创建和投递原始 payload。
        }

        return [];
    }

    public static function fromPayload(array $payload, string $connection, ?string $queue): array
    {
        $driver = config('queue.connections', [])[$connection]['driver'] ?? $connection;
        $attempt = $payload['attempts'] ?? null;
        $timing = $payload['queue_observation'] ?? [];
        $first = $timing['first_enqueued_at_ms'] ?? null;
        $enqueuedAt = $timing['enqueued_at_ms'] ?? null;
        $readyAt = $timing['ready_at_ms'] ?? null;
        // Expired reservations and old workers can requeue without updating this attempt's timing.
        $hasTiming = $driver === 'redis' && is_int($attempt) && $attempt >= 0
            && ($timing['timing_attempt'] ?? null) === $attempt
            && is_int($enqueuedAt) && $enqueuedAt > 0 && is_int($readyAt) && $readyAt >= $enqueuedAt;

        return [
            'schema_version' => 2,
            'ordered_key_hash' => $payload['ordered_key'] ?? null,
            'ordered_group' => $payload['ordered_group'] ?? null,
            'queue_scope' => self::scope($connection),
            'connection' => $connection,
            'queue' => $queue,
            'job_id' => $payload['uuid'] ?? $payload['id'] ?? null,
            'job_name' => $payload['displayName'] ?? $payload['data']['commandName'] ?? $payload['job'] ?? null,
            'execution_id' => null,
            'attempt' => (int) $attempt,
            'mode' => $driver === 'sync' ? 'sync' : 'async',
            'first_enqueued_at_ms' => $driver === 'redis' && is_int($first) && $first > 0 ? $first : null,
            'enqueued_at_ms' => $hasTiming ? $enqueuedAt : null,
            'ready_at_ms' => $hasTiming ? $readyAt : null,
            'started_at_ms' => null,
            'runtime_ms' => null,
            'queue_wait_ms' => null,
            'enqueue_to_start_ms' => null,
            'wait_quality' => 'unknown',
            'next_ready_at_ms' => null,
            'timeout_s' => $payload['timeout'] ?? null,
            'smart_route' => isset($payload['retry_of']) ? null : ($timing['smart_route'] ?? null),
            'command' => $payload['queue_observation']['command'] ?? null,
            'probe_run_id' => $payload['queue_observation']['probe_run_id'] ?? null,
            'worker_id' => null,
            'worker_pid' => null,
            'worker_pod_name' => null,
            'worker_pod_uid' => null,
        ];
    }

    public static function describe($job, string $connection): array
    {
        $fields = self::fromPayload($job->payload(), $connection, $job->getQueue());
        $fields['job_id'] = $job->getJobId() ?: $fields['job_id'];
        $fields['job_name'] = $job->resolveName();
        $fields['attempt'] = $job->attempts();
        if ($job instanceof SyncJob) {
            $fields['mode'] = 'sync';
        }

        return $fields;
    }

    public static function begin($job, string $connection): void
    {
        $key = spl_object_id($job);
        $fields = self::describe($job, $connection);
        $pod = config('conductor.pod_name', gethostname() ?: null);
        self::$workerInstance ??= (string) Str::uuid();
        $startedAt = self::nowMs();
        $enqueuedAt = $fields['enqueued_at_ms'];
        $readyAt = $fields['ready_at_ms'];
        if ($enqueuedAt !== null && $startedAt >= $enqueuedAt) {
            $fields['enqueue_to_start_ms'] = $startedAt - $enqueuedAt;
        }
        if ($readyAt !== null && $startedAt >= $readyAt) {
            $fields['queue_wait_ms'] = $startedAt - $readyAt;
            // shortcut: immediate pushes use the producer clock before Redis writes; use Redis-side timing if network or bulk dispatch skews the estimate.
            $fields['wait_quality'] = $readyAt > $enqueuedAt ? 'exact' : 'estimated';
        }
        $fields = array_replace($fields, [
            'execution_id' => (string) Str::uuid(),
            'started_at_ms' => $startedAt,
            'worker_id' => $pod . ':' . getmypid() . ':' . self::$workerInstance,
            'worker_pid' => getmypid(),
            'worker_pod_name' => $pod,
            'worker_pod_uid' => config('conductor.pod_uid'),
        ]);
        if (!self::$frames && $fields['mode'] === 'async') {
            QueueContainerMemory::track($fields, true);
        }
        // Only reset at the outer worker boundary. Nested sync jobs share this peak.
        $reset = !self::$frames && $fields['mode'] === 'async'
            && config('conductor.panel_metrics') && function_exists('memory_reset_peak_usage');
        if ($reset) {
            memory_reset_peak_usage();
        }
        self::$frames[$key] = ['reset' => $reset, 'fields' => $fields, 'clock' => hrtime(true),
            'memory' => memory_get_usage(true), 'peak' => memory_get_peak_usage(true), 'exception' => false];
    }

    public static function current(): array
    {
        return self::$frames ? self::$frames[array_key_last(self::$frames)]['fields'] : [];
    }

    public static function forJob($job): array
    {
        return self::$frames[spl_object_id($job)]['fields'] ?? [];
    }

    /** 获取同一 payload 投递代际的上下文，供 Redis JobReleased 事件使用。 */
    public static function find(array $payload, string $connection, string $queue): ?int
    {
        $id = $payload['uuid'] ?? $payload['id'] ?? null;
        foreach (array_reverse(self::$frames, true) as $key => $frame) {
            $fields = $frame['fields'];
            if ($id !== null && $fields['job_id'] === $id && $fields['connection'] === $connection
                && $fields['queue'] === $queue && $fields['attempt'] === (int) ($payload['attempts'] ?? 0)) {
                return $key;
            }
        }

        return null;
    }

    public static function frame(?int $key): array
    {
        return $key === null ? [] : self::$frames[$key]['fields'] ?? [];
    }

    /** 计算本次执行耗时和内存变化；单调时钟不受系统时间调整影响。 */
    public static function metrics(?int $key): array
    {
        $frame = $key === null ? null : self::$frames[$key] ?? null;

        return [
            'runtime_ms' => $frame ? (int) round((hrtime(true) - $frame['clock']) / 1000000) : null,
            'job_peak_growth_mb' => ($frame['reset'] ?? false)
                ? round((memory_get_peak_usage(true) - $frame['memory']) / 1048576, 2) : null,
            'memory_mb' => round(memory_get_usage(true) / 1048576, 2),
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            'memory_growth_mb' => $frame ? round((memory_get_usage(true) - $frame['memory']) / 1048576, 2) : null,
            'peak_growth_mb' => $frame ? round((memory_get_peak_usage(true) - $frame['peak']) / 1048576, 2) : null,
        ];
    }

    public static function markException($job): void
    {
        $key = spl_object_id($job);
        if (isset(self::$frames[$key])) {
            self::$frames[$key]['exception'] = true;
        }
    }

    public static function hadException(?int $key): bool
    {
        return $key !== null && (self::$frames[$key]['exception'] ?? false);
    }

    public static function finish(?int $key): void
    {
        if ($key !== null) {
            if (array_key_first(self::$frames) === $key && self::$frames[$key]['fields']['mode'] === 'async') {
                QueueContainerMemory::track(self::$frames[$key]['fields'], false);
            }
            unset(self::$frames[$key]);
        }
    }

    /** Worker 循环的兜底清理；正常结束按对象清理，保留嵌套任务的父上下文。 */
    public static function reset(): void
    {
        self::finish(array_key_first(self::$frames));
        self::$frames = [];
    }
}
