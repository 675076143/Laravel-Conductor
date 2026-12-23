<?php

namespace Robin6750\LaravelConductor\Services;

use Robin6750\LaravelConductor\Models\JobProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * QueueDecider Service
 *
 * 智能队列决策服务
 * 根据任务的历史性能画像自动选择最适合的队列
 */
class QueueDecider
{
    // 队列类型定义
    public const QUEUE_HIGH_MEMORY = 'high-memory';
    public const QUEUE_LONG_RUNNING = 'long-running';
    public const QUEUE_CRITICAL = 'critical';
    public const QUEUE_DEFAULT = 'smart-default';

    // 性能阈值
    public const MEMORY_THRESHOLD_MB = 300; // 300MB
    public const DURATION_THRESHOLD_SEC = 20; // 20秒

    // 缓存配置
    public const CACHE_TTL_MINUTES = 10; // 缓存10分钟

    public static function cacheKey(string $jobClass): string
    {
        return config('conductor.decision_prefix', 'conductor:decision').':'.$jobClass;
    }

    /**
     * 根据 Job 类名决定应该使用的队列
     *
     * @param string $jobClass Job 类名
     * @return string 队列名称
     */
    public static function pickQueue(string $jobClass): string
    {
        try {
            // 尝试从缓存获取队列决策
            $cacheKey = self::cacheKey($jobClass);
            $cachedQueue = Cache::get($cacheKey);

            if (in_array($cachedQueue, \Robin6750\LaravelConductor\Conductor::SMART_QUEUES, true)) {
                return $cachedQueue;
            }

            $profile = JobProfile::getSuccessProfile($jobClass);
            $queue = $profile ? self::decideQueueByProfile($profile) : self::QUEUE_DEFAULT;
            Cache::put($cacheKey, $queue, config('conductor.decision_ttl_seconds', self::CACHE_TTL_MINUTES * 60));
            return $queue;
        } catch (\Throwable) {
            return self::QUEUE_DEFAULT;
        }
    }

    /**
     * 根据画像数据决定队列类型
     *
     * @param JobProfile $profile
     * @return string
     */
    public static function decideQueueByProfile(JobProfile $profile): string
    {
        if (!$profile->is_active || !$profile->success_count) {
            return self::QUEUE_DEFAULT;
        }

        $memoryMB = $profile->avg_memory_peak / 1024 / 1024;
        $duration = $profile->avg_duration;

        // 优先级检查：关键任务 > 内存 > 耗时 > 默认

        // 1. 关键任务优先级最高
        if (self::isCriticalJob($profile->job_class)) {
            return self::QUEUE_CRITICAL;
        }

        // 2. 内存密集型任务
        if ($memoryMB > self::MEMORY_THRESHOLD_MB) {
            return self::QUEUE_HIGH_MEMORY;
        }

        // 3. 长时间运行任务
        if ($duration > self::DURATION_THRESHOLD_SEC) {
            return self::QUEUE_LONG_RUNNING;
        }

        // 4. 默认队列
        return self::QUEUE_DEFAULT;
    }

    /**
     * 判断是否为关键任务
     *
     * @param string $jobClass
     * @return bool
     */
    private static function isCriticalJob(string $jobClass): bool
    {
        foreach (config('conductor.critical_prefixes', []) as $prefix) {
            if ($prefix !== '' && str_starts_with($jobClass, $prefix)) {
                return true;
            }
        }
        foreach (config('conductor.critical_patterns', []) as $pattern) {
            if ($pattern !== '' && str_contains($jobClass, $pattern)) {
                return true;
            }
        }
        return false;
    }

    public static function updateJobProfile(
        string $jobClass,
        float $duration,
        int $memoryPeak,
        bool $success = true
    ): void {
        try {
            JobProfile::recordSample($jobClass, $duration, $memoryPeak, $success);

            // 清除相关的缓存，确保下次获取最新的队列决策
            $cacheKey = self::cacheKey($jobClass);
            Cache::forget($cacheKey);

            Log::debug('Job profile updated', [
                'job_class' => $jobClass,
                'duration' => $duration,
                'memory_peak' => $memoryPeak,
                'success' => $success
            ]);

        } catch (\Exception $e) {
            Log::warning('Failed to update job profile', [
                'job_class' => $jobClass,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * 获取所有可用的队列类型
     *
     * @return array
     */
    public static function getAvailableQueues(): array
    {
        return [
            self::QUEUE_HIGH_MEMORY => '高内存任务 (>300MB)',
            self::QUEUE_LONG_RUNNING => '长时间运行任务 (>20秒)',
            self::QUEUE_CRITICAL => '关键任务',
            self::QUEUE_DEFAULT => '智能默认任务'
        ];
    }

    /**
     * 获取当前配置的阈值
     *
     * @return array
     */
    public static function getThresholds(): array
    {
        return [
            'memory_threshold_mb' => self::MEMORY_THRESHOLD_MB,
            'duration_threshold_sec' => self::DURATION_THRESHOLD_SEC,
            'cache_ttl_minutes' => self::CACHE_TTL_MINUTES
        ];
    }

    /**
     * 预热队列决策缓存
     * 为常用的 Job 类预先生成队列决策缓存
     *
     * @param array $jobClasses
     * @return void
     */
    public static function warmupCache(array $jobClasses = []): void
    {
        if (empty($jobClasses)) {
            // 获取最近活跃的 Job 类
            $profiles = JobProfile::getActiveProfiles();
            $jobClasses = $profiles->pluck('job_class')->toArray();
        }

        foreach ($jobClasses as $jobClass) {
            self::pickQueue($jobClass);
        }

        Log::info('Queue decision cache warmed up', [
            'job_classes_count' => count($jobClasses)
        ]);
    }
}
