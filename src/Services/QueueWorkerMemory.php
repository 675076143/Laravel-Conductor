<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;

final class QueueWorkerMemory
{
    private const MIB = 1048576;
    private ?string $queue = null;
    private int $nextSweep = 0;
    private int $lastUsage = 0;

    public function started(JobProcessing $event): void
    {
        // 同步子任务不会覆盖外层任务，也不在业务执行栈里触发回收。
        if ($event->connectionName === 'redis' && in_array($event->job->getQueue(), \Robin6750\LaravelConductor\Conductor::SMART_QUEUES, true)) {
            $this->queue = $event->job->getQueue();
        }
    }

    /** Laravel 8 在本次任务和异常处理结束、解除超时闹钟后，才会进入下一轮 Looping。 */
    public function beforeNextJob(Looping $event): ?bool
    {
        $queue = $this->queue;
        $this->queue = null;
        if ($queue === null || $event->connectionName !== 'redis' || !in_array($queue, explode(',', $event->queue ?? ''), true)) {
            return null;
        }

        $limit = (int) config('conductor.recycle_mb', 0);
        $before = memory_get_usage(true);
        if ($limit <= 0 || $before < min(256, $limit) * self::MIB) {
            return null;
        }

        // 中等占用且没有明显增长时，最多每分钟清理一次。达到回收阈值始终立即检查。
        if ($before < $limit * self::MIB && time() < $this->nextSweep && $before < $this->lastUsage + 32 * self::MIB) {
            return null;
        }
        $this->nextSweep = time() + 60;
        try {
            gc_collect_cycles();
            gc_mem_caches();
        } catch (\Throwable $e) {
            // 析构函数异常也不能让当前进程领取下一条任务。
            app('queue.worker')->shouldQuit = true;
            report($e);
            return false;
        }
        $this->lastUsage = memory_get_usage(true);
        if ($this->lastUsage < $limit * self::MIB) {
            return null;
        }

        // 只标记当前常驻进程。返回 false 让 Worker 跳过 pop，再由 stopIfNecessary 正常退出。
        app('queue.worker')->shouldQuit = true;
        logger()->info('conductor.worker_memory_recycle', [
            'queue' => $queue, 'pid' => getmypid(), 'limit_mb' => $limit,
            'before_mb' => round($before / self::MIB, 1), 'after_mb' => round($this->lastUsage / self::MIB, 1),
        ]);
        return false;
    }
}
