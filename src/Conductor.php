<?php

namespace Robin6750\LaravelConductor;

use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\PendingDispatch;
use Robin6750\LaravelConductor\Services\QueueJobContext;
use Robin6750\LaravelConductor\Services\QueueDecider;

final class Conductor
{
    public const SMART_QUEUES = [
        'smart-default',
        'high-memory',
        'long-running',
        'high-cpu',
        'io',
        'critical',
    ];

    /**
     * 同 key 按入队顺序互斥执行。数组内的步骤依赖前序成功，最终失败暂存本组剩余步骤，手动重试时从失败步骤续跑。
     * @param ShouldQueue|list<ShouldQueue> $job
     */
    public static function dispatchOrdered(ShouldQueue|array $job, string $key, ?string $queue = null): void
    {
        if (!config('conductor.enabled')) {
            throw new \LogicException('Enable Conductor on producers and workers before dispatching.');
        }
        $jobs = is_array($job) ? $job : [$job];
        if (!$jobs || !array_is_list($jobs) || trim($key) === ''
            || ($queue !== null && !in_array($queue, self::SMART_QUEUES, true))) {
            throw new \InvalidArgumentException('Expected a non-empty job list, order key and smart queue');
        }
        foreach ($jobs as $item) {
            if (!$item instanceof ShouldQueue || $item instanceof ShouldBeUnique || isset($item->delay)
                || method_exists($item, 'queue') || !empty($item->chained)
                || !method_exists($item, 'onConnection') || !method_exists($item, 'onQueue')) {
                throw new \InvalidArgumentException('Expected immediate, non-unique Queueable jobs without chains');
            }
        }
        $driver = app('queue')->connection('redis');
        if (!$driver instanceof Queue\OrderedQueue) {
            throw new \LogicException('Ordered dispatch requires an OrderedQueue driver');
        }
        foreach ($jobs as $item) {
            $driver->prepareOrderedJob($item, $queue);
        }
        $driver->ordered($jobs, $key);
    }

    public static function dispatch(ShouldQueue $job, ?string $queue = null): PendingDispatch
    {
        self::prepareJob($job, $queue);
        return dispatch($job);
    }

    public static function prefersIo(object $job): bool
    {
        return $job instanceof CoroutineIoJob
            || ($job instanceof CoroutineSafe && config('conductor.coroutine_jobs', false));
    }

    public static function prepareWrappedJob(object $job): string
    {
        return self::prepareJob($job, null);
    }

    public static function batchQueue(array $jobs): string
    {
        if (!$jobs || !config('conductor.coroutine_jobs')) {
            return QueueDecider::QUEUE_DEFAULT;
        }
        foreach ($jobs as $job) {
            // Nested arrays are chains. Never opt an entire chain into concurrent consumption.
            if (!$job instanceof CoroutineSafe) {
                return QueueDecider::QUEUE_DEFAULT;
            }
        }
        return 'io';
    }

    public static function batch(array $jobs, ?string $queue = null): PendingBatch
    {
        $automatic = $queue === null;
        $queue ??= Conductor::batchQueue($jobs);
        $batch = new PendingBatch(app(), Collection::wrap($jobs));
        foreach ($jobs as $entry) {
            foreach (is_array($entry) ? $entry : [$entry] as $job) {
                self::prepareJob($job, $queue);
                QueueJobContext::markSmartDispatch($job, $automatic);
            }
        }
        return $batch->onConnection('redis')->onQueue($queue);
    }

    public static function prepareJob(object $job, ?string $queue): string
    {
        if (!config('conductor.enabled')) {
            throw new \LogicException('Enable Conductor on producers and workers before dispatching.');
        }
        $automatic = $queue === null;
        if ($automatic && self::prefersIo($job)) {
            $queue = 'io';
        }
        $queue ??= QueueDecider::pickQueue(ProfileJob::identifier($job));
        if (!in_array($queue, self::SMART_QUEUES, true)) {
            throw new \InvalidArgumentException('Unknown Conductor queue');
        }
        $job->onConnection('redis')->onQueue($queue);
        $job->middleware ??= [];
        foreach ($job->middleware as $item) {
            if ($item instanceof ProfileJob) {
                QueueJobContext::markSmartDispatch($job, $automatic);
                return $queue;
            }
        }
        $job->middleware[] = new ProfileJob();
        QueueJobContext::markSmartDispatch($job, $automatic);
        return $queue;
    }
}
