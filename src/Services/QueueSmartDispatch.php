<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Bus\PendingBatch;
use Illuminate\Cache\RedisStore;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Robin6750\LaravelConductor\Conductor;
use Illuminate\Foundation\Bus\PendingChain;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use Robin6750\LaravelConductor\Queue\QueueStatsMiddleware;
use Throwable;

/**
 * 队列智能调度服务
 *
 * 统一管理任务分发，实时记录队列指标
 * 基于 Redis 的高性能实现，不扫描队列内容
 */
class QueueSmartDispatch
{
    const REDIS_PREFIX = 'queue_stats';
    const JOB_STATS_PREFIX = 'job_stats';
    const RECONCILE_LOCK_KEY = 'queue_reconcile_lock';
    const METRICS_TTL_HOURS = 24; // 指标保存24小时

    /**
     * smart-worker 消费的智能队列清单；显式指定此清单之外的专用业务队列
     * 时不得被 QueueDecider 重定向回 smart-*，也不应挂载 smart 统计中间件。
     */
    public const SMART_QUEUES = Conductor::SMART_QUEUES;

    /**
     * 同 key 按入队顺序互斥执行。数组内的步骤依赖前序成功，最终失败暂存本组剩余步骤，手动重试时从失败步骤续跑。
     * @param ShouldQueue|list<ShouldQueue> $job
     */
    public static function dispatchOrdered(ShouldQueue|array $job, string $key, ?string $queue = null): void
    {
        Conductor::dispatchOrdered($job, $key, $queue);
    }

    public static function prepareOrderedJob(ShouldQueue $job, ?string $queue): void
    {
        $job->onConnection('redis');
        $job->onQueue(self::prepareJob($job, $queue));
    }

    /**
     * 未指定队列时按任务画像分发
     *
     * @param mixed $job Laravel Job 对象
     * @param array $options 可通过 queue 指定队列
     * @return PendingDispatch
     */
    public static function smartDispatch($job, array $options = []): PendingDispatch
    {
        return self::dispatchToQueue($job, $options['queue'] ?? null);
    }

    /**
     * 智能分发任务（重载方法支持两种调用方式）
     *
     * @param mixed $job Laravel Job 对象
     * @param string|array|null $queueOrOptions 队列名称或选项数组
     * @param array $options 可通过 queue 指定队列
     * @return PendingDispatch
     */
    public static function dispatch($job, $queueOrOptions = null, array $options = []): PendingDispatch
    {
        if (is_string($queueOrOptions)) {
            return self::dispatchToQueue($job, $queueOrOptions);
        }

        if ($queueOrOptions === null || is_array($queueOrOptions)) {
            return self::smartDispatch($job, ($queueOrOptions ?? []) + $options);
        }

        throw new \InvalidArgumentException('Invalid queue or options parameter');
    }

    /**
     * 智能分发任务到指定队列（内部方法）
     *
     * @param mixed $job Laravel Job 对象
     * @param string|null $queue 指定队列优先，只有未指定时才查询画像
     * @return PendingDispatch
     */
    private static function dispatchToQueue($job, ?string $queue): PendingDispatch
    {
        $queue = self::prepareJob($job, $queue);

        return dispatch($job)->onQueue($queue);
    }

    public static function prepareWrappedJob(\Illuminate\Notifications\SendQueuedNotifications|\Illuminate\Events\CallQueuedListener $job): string
    {
        $queue = self::prepareJob($job, null);
        $job->onQueue($queue);
        return $queue;
    }

    /** @param non-empty-list<ShouldQueue> $jobs */
    public static function chain(array $jobs, string $queue): PendingChain
    {
        if (!$jobs || !array_is_list($jobs) || !in_array($queue, self::SMART_QUEUES, true)) {
            throw new \InvalidArgumentException('Expected a non-empty chain and a SmartQueue pool');
        }
        foreach ($jobs as $job) {
            if (!$job instanceof ShouldQueue || !method_exists($job, 'chain')) {
                throw new \InvalidArgumentException('Expected queueable chain steps');
            }
            $job->onConnection('redis')->onQueue($queue);
        }
        $first = array_shift($jobs);
        return (new PendingChain($first, $jobs))->onConnection('redis')->onQueue($queue);
    }

    // Laravel 在上一步成功后才投递下一步。此时再计数，避免失败后未执行的步骤形成虚假积压。
    public static function prepareChainStep(ShouldQueue $job, string $queue): string
    {
        // 批内链已在 batch() 计数。独立下载链也携带业务 batchId，不能用它区分。
        foreach ($job->middleware ?? [] as $middleware) {
            if ($middleware instanceof QueueStatsMiddleware) {
                QueueJobContext::markSmartDispatch($job, false);
                return $queue;
            }
        }
        return self::prepareJob($job, $queue);
    }

    /** Laravel batches share one destination and retain their original callbacks and failure policy. */
    public static function batch(array $jobs, ?string $queue = null): PendingBatch
    {
        $automatic = $queue === null;
        $queue ??= Conductor::batchQueue($jobs);
        if (!in_array($queue, self::SMART_QUEUES, true)) {
            throw new \InvalidArgumentException('Batch destination must be a SmartQueue pool');
        }
        // Validate batchability before recording metrics. Only the caller dispatches the batch.
        $batch = new PendingBatch(app(), Collection::wrap($jobs));
        // Aggregate counters per class to avoid one Redis lock per item during bulk dispatch.
        $groups = [];
        // Nested arrays are Laravel chains. Keep the original PendingBatch structure.
        foreach ($jobs as $entry) {
            foreach (is_array($entry) ? $entry : [$entry] as $job) {
                $groups[$job::class][] = $job;
            }
        }
        foreach ($groups as $items) {
            self::prepareJob($items[0], $queue, count($items));
            foreach ($items as $index => $job) {
                $job->onQueue($queue);
                if ($index !== 0) {
                    self::wrapJobWithMiddleware($job);
                }
                QueueJobContext::markSmartDispatch($job, $automatic);
            }
        }
        return $batch->onQueue($queue);
    }

    private static function prepareJob($job, ?string $queue, int $count = 1): string
    {
        $jobClass = match (true) {
            $job instanceof \Illuminate\Notifications\SendQueuedNotifications => $job->displayName(),
            $job instanceof \Illuminate\Events\CallQueuedListener => $job->class,
            default => get_class($job),
        };
        $timestamp = now();

        // 检查是否有自定义的画像标识符（主要针对 ArtisanCommandJob）
        $profileIdentifier = null;
        if (property_exists($job, 'customProfileIdentifier') && $job->customProfileIdentifier) {
            $profileIdentifier = $job->customProfileIdentifier;
        } elseif (method_exists($job, 'getProfileIdentifier')) {
            $profileIdentifier = $job->getProfileIdentifier();
        }

        // Select once, before recording pending counts and attaching middleware.
        $automatic = $queue === null;
        $io = Conductor::prefersIo($job);
        $queue ??= $io ? 'io' : QueueDecider::pickQueue($profileIdentifier ?: $jobClass);
        if (trim($queue) === '') {
            throw new \InvalidArgumentException('Queue name cannot be empty');
        }
        $isSmartQueue = in_array($queue, self::SMART_QUEUES, true);
        if ($queue === 'default') {
            // 强制避免 default 队列污染
            $queue = 'smart-default';
            $isSmartQueue = true;
            Log::warning('Job redirected from default to smart-default', [
                'job_class' => $jobClass,
                'profile_identifier' => $profileIdentifier,
                'reason' => 'default 已退役，智能队列系统必须使用 smart-default',
                'original_queue' => 'default',
                'smart_queue' => $queue
            ]);
        }

        // 画像中间件不依赖旧版缓存统计是否成功。
        if ($isSmartQueue) {
            self::wrapJobWithMiddleware($job);
        }
        try {
            self::adjustCounter(self::getPendingKey($queue), $count);
            self::adjustCounter(self::getJobStatsKey($queue, $jobClass), $count);

            // 最近派发记录仅供诊断。并发时允许跳过样本，绝不等待队列级锁。
            $dispatchKey = self::getDispatchKey($queue);
            Cache::lock($dispatchKey . ':lock', 10)->get(static function () use ($dispatchKey, $jobClass, $queue, $timestamp, $job) {
                $history = Cache::get($dispatchKey, []);
                array_unshift($history, [
                    'job_class' => $jobClass,
                    'queue' => $queue,
                    'dispatched_at' => $timestamp->timestamp,
                    'job_id' => method_exists($job, 'getJobId') ? $job->getJobId() : null,
                ]);
                Cache::put($dispatchKey, array_slice($history, 0, 100), now()->addHour());
            });
        } catch (Throwable $e) {
            Log::warning('Queue metrics unavailable; continuing dispatch', [
                'job_class' => $jobClass,
                'queue' => $queue,
                'exception_class' => get_class($e),
                'error' => $e->getMessage(),
            ]);
        }

        QueueJobContext::markSmartDispatch($job, $automatic);
        return $queue;
    }

    public static function dispatchStaggered(
        iterable $jobs, int $perBatch = 10, int $delaySeconds = 10, ?string $queue = null
    ): void {
        if ($perBatch < 1 || $delaySeconds < 0) {
            throw new \InvalidArgumentException('Expected positive batch size and non-negative delay');
        }
        $index = 0;
        foreach ($jobs as $job) {
            $delay = intdiv($index++, $perBatch) * $delaySeconds;
            try {
                if ($delay) {
                    $job->delay(now()->addSeconds($delay));
                }
                self::dispatch($job, $queue);
            } catch (Throwable $error) {
                Log::error('Staggered dispatch failed', [
                    'index' => $index - 1, 'job_class' => get_debug_type($job),
                    'exception_class' => $error::class,
                ]);
            }
        }
    }

    public static function recordJobCompletion(
        string $queue,
        string $jobClass,
        float $duration,
        bool $success = true
    ): void {
        try {
            $now = now();

            // 1. 减少 pending 数量
            self::adjustCounter(self::getPendingKey($queue), -1);

            if ($success) {
                // 2. 增加处理完成数量
                // 按小时统计
                $hourKey = self::getProcessedKey($queue, 'hour', $now);
                $hourCount = Cache::get($hourKey, 0) + 1;
                Cache::put($hourKey, $hourCount, now()->addHours(24));

                // 按分钟统计（最近1小时）
                $minuteKey = self::getProcessedKey($queue, 'minute', $now);
                $minuteCount = Cache::get($minuteKey, 0) + 1;
                Cache::put($minuteKey, $minuteCount, now()->addHours(1));

                // 3. 记录执行时间统计
                $durationKey = self::getDurationKey($queue);
                $durationData = Cache::get($durationKey, []);
                array_unshift($durationData, [
                    'job_class' => $jobClass,
                    'duration' => $duration,
                    'completed_at' => $now->timestamp,
                    'success' => $success
                ]);
                // 只保留最近1000条记录
                $durationData = array_slice($durationData, 0, 1000);
                Cache::put($durationKey, $durationData, now()->addHours(24));
            }

            Log::debug('Job completion recorded', [
                'job_class' => $jobClass,
                'queue' => $queue,
                'duration' => $duration,
                'success' => $success,
                'completed_at' => $now
            ]);
        } catch (Throwable $e) {
            Log::error('Failed to record job completion', [
                'job_class' => $jobClass,
                'queue' => $queue,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * 自动纠偏：同步 pending 数量与实际队列长度
     */
    public static function reconcile(): array
    {
        $lock = Cache::lock(self::RECONCILE_LOCK_KEY.':lock', 300);
        if (!$lock->get()) {
            return ['error' => 'Reconcile already running'];
        }
        $results = [];
        try {
            $driver = app('queue')->connection('redis');
            foreach (self::SMART_QUEUES as $queue) {
                $size = $driver->size($queue);
                Cache::put(self::getPendingKey($queue), $size, now()->addDay());
                $results[$queue] = ['real_length' => $size, 'pending_corrected' => $size];
            }
        } catch (Throwable $error) {
            $results['error'] = $error->getMessage();
        } finally {
            $lock->release();
        }
        return $results;
    }

    public static function getMetrics(): array
    {
        $queues = config('queue.queues_to_monitor', [
            'default',
            'high-memory',
            'long-running',
            'high-cpu',
            'io',
            'critical',
            'smart-default'
        ]);


        $metrics = [];

        foreach ($queues as $queue) {
            // 准备键
            $pendingKey = self::getPendingKey($queue);
            $durationKey = self::getDurationKey($queue);
            $processedKey = self::getProcessedKey($queue, 'hour', now());


            try {
                // 使用 Laravel Cache 获取数据
                $pending = Cache::get($pendingKey, 0);
                $processed = Cache::get($processedKey, 0);
                $durationData = Cache::get($durationKey, []);

                // 处理 duration 数据
                $avgDuration = self::parseAverageDurationFromArray($durationData);

                $metrics[$queue] = [
                    'pending' => (int)$pending,
                    'processed_last_hour' => (int)$processed,
                    'processed_today' => (int)$processed, // 简化：暂用小时数据
                    'job_distribution' => ['unknown_jobs' => 0], // 简化
                    'avg_duration' => $avgDuration
                ];
            } catch (Throwable $e) {
                Log::error("Error getting metrics for queue {$queue}", [
                    'error' => $e->getMessage()
                ]);

                // 默认值
                $metrics[$queue] = [
                    'pending' => 0,
                    'processed_last_hour' => 0,
                    'processed_today' => 0,
                    'job_distribution' => ['unknown_jobs' => 0],
                    'avg_duration' => 0
                ];
            }
        }


        return $metrics;
    }

    // ========== Helper Methods ==========

    private static function adjustCounter(string $key, int $delta): void
    {
        $store = Cache::getStore();
        $ttl = self::METRICS_TTL_HOURS * 3600;
        if ($store instanceof RedisStore) {
            // 单键原子增减并刷新过期时间，兼容已有 Cache 数值及 Redis 集群。
            $store->connection()->eval(<<<'LUA'
local count = redis.call('incrby', KEYS[1], ARGV[1])
if count < 0 then redis.call('set', KEYS[1], 0) end
return redis.call('expire', KEYS[1], ARGV[2])
LUA, 1, $store->getPrefix() . $key, $delta, $ttl);
            return;
        }

        Cache::put($key, max(0, Cache::get($key, 0) + $delta), $ttl);
    }

    private static function getPendingKey(string $queue): string
    {
        return self::REDIS_PREFIX . ":{$queue}:pending";
    }

    private static function getJobStatsKey(string $queue, string $jobClass): string
    {
        return self::JOB_STATS_PREFIX . ":{$queue}:" . md5($jobClass);
    }

    private static function getProcessedKey(string $queue, string $period, Carbon $datetime): string
    {
        if ($period === 'hour') {
            return self::REDIS_PREFIX . ":{$queue}:processed:" . $datetime->format('Y-m-d-H');
        }
        return self::REDIS_PREFIX . ":{$queue}:processed:" . $datetime->format('Y-m-d-H-i');
    }

    private static function getDurationKey(string $queue): string
    {
        return self::REDIS_PREFIX . ":{$queue}:duration";
    }

    private static function getDispatchKey(string $queue): string
    {
        return self::REDIS_PREFIX . ":{$queue}:dispatched";
    }

    private static function getDelayedKey(string $queue): string
    {
        return self::REDIS_PREFIX . ":{$queue}:delayed";
    }

    /**
     * 为 Job 包装统计中间件（避免重复）
     *
     * @param mixed $job
     * @return mixed
     */
    private static function wrapJobWithMiddleware($job): void
    {
        $class = config('conductor.dispatch_middleware') ?: QueueStatsMiddleware::class;
        $items = $job->middleware ?? [];
        if (is_callable([$job, 'middleware'])) {
            $items = array_merge($items, (array) $job->middleware());
        }
        foreach ($items as $item) {
            if ($item instanceof QueueStatsMiddleware || $item instanceof $class) {
                return;
            }
        }
        $job->middleware[] = new $class();
    }

    private static function parseAverageDurationFromArray(array $durationData): float
    {
        if (empty($durationData)) {
            return 0;
        }

        try {
            $total = 0;
            $count = 0;

            // 只取最近的几条记录
            $recentData = array_slice($durationData, 0, 10);

            foreach ($recentData as $record) {
                if (isset($record['duration'], $record['success']) && $record['success']) {
                    $total += $record['duration'];
                    $count++;
                }
            }

            return $count > 0 ? $total / $count : 0;
        } catch (Throwable $e) {
            // 解析失败，返回0
            Log::warning('Failed to parse duration data', ['error' => $e->getMessage()]);
        }

        return 0;
    }
}
