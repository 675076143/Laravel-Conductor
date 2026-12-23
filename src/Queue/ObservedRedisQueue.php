<?php

namespace Robin6750\LaravelConductor\Queue;

use Robin6750\LaravelConductor\ShouldQueueSmart;
use Robin6750\LaravelConductor\Services\QueueSmartDispatch;
use Robin6750\LaravelConductor\Services\QueueJobContext;
use Robin6750\LaravelConductor\Conductor;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Carbon;
use Illuminate\Queue\RedisQueue;
use Robin6750\LaravelConductor\QueueObserver;
use Robin6750\LaravelConductor\Services\OrderedQueueMonitor;

class ObservedRedisQueue extends RedisQueue implements OrderedQueue
{
    // Share one identifier across native JobQueued events, the FIFO and the retry panel.
    protected function createPayloadArray($job, $queue, $data = '')
    {
        $payload = parent::createPayloadArray($job, $queue, $data);
        $payload['id'] = $payload['uuid'] ?? $payload['id'];
        return $payload;
    }

    public function push($job, $data = '', $queue = null)
    {
        return parent::push($job, $data, $this->smartQueue($job, $queue));
    }

    private function smartQueue($job, $queue)
    {
        if ($job instanceof \Illuminate\Contracts\Queue\ShouldQueue && ($job->chainQueue ?? null) === $queue
            && in_array($queue, Conductor::SMART_QUEUES, true)) {
            return QueueSmartDispatch::prepareChainStep($job, $queue);
        }
        if ($queue === null && $job instanceof CallQueuedListener
            && is_a($job->class, ShouldQueueSmart::class, true)) {
            return config('conductor.dispatch_middleware')
                ? QueueSmartDispatch::prepareWrappedJob($job) : Conductor::prepareWrappedJob($job);
        }
        if ($queue === null && $job instanceof SendQueuedNotifications && $job->notification instanceof ShouldQueueSmart) {
            return config('conductor.dispatch_middleware')
                ? QueueSmartDispatch::prepareWrappedJob($job) : Conductor::prepareWrappedJob($job);
        }
        return $queue;
    }

    public function prepareOrderedJob(\Illuminate\Contracts\Queue\ShouldQueue $job, ?string $queue): void
    {
        Conductor::prepareJob($job, $queue);
    }

    use InteractsWithOrderedQueue {
        ordered as private enqueueOrdered;
    }

    public function ordered(array $jobs, string $key): void
    {
        $this->enqueueOrdered($jobs, $key);
        if (config('conductor.ordered_labels')) {
            try {
                OrderedQueueMonitor::label($this->getConnection(), $key);
            } catch (\Throwable) {
                // Labelling is optional and must not cause duplicate dispatch.
            }
        }
    }

    public function pop($queue = null)
    {
        $previous = $this->blockFor;
        if ($previous === null && $this->getConnectionName() === 'redis'
            && getenv('SMART_QUEUE_IDLE_POOL') === $queue && in_array($queue, ['high-cpu', 'io'], true)) {
            $this->blockFor = 2;
        }
        try {
            $job = parent::pop($queue);
        } finally {
            $this->blockFor = $previous;
        }
        if ($job && $queue === 'io' && $this->getConnectionName() === 'redis'
            && config('conductor.coroutine_jobs') && IoWorker::eligible($job)) {
            // Adjust an existing reservation only. Never resurrect an acknowledged message.
            $this->getConnection()->eval(
                "return redis.call('zadd', KEYS[1], 'XX', ARGV[1], ARGV[2])",
                1, $this->getQueue($queue).':reserved', $this->availableAt(180), $job->getReservedJob()
            );
        }
        if ($job && isset($job->payload()['ordered_key'])) {
            OrderedQueueMonitor::record($this->getConnection(), json_decode($job->getReservedJob(), true) ?: [], 'running');
        }
        return $job;
    }

    protected function orderedDeleted(string $key, object $job): void
    {
        OrderedQueueMonitor::record($this->getConnection(), $job->payload(), 'done');
    }

    protected function orderedPushed(string $key, string $payload): void
    {
        OrderedQueueMonitor::record($this->getConnection(), json_decode($payload, true) ?: [], 'queued');
        $this->observe($key, $payload);
    }

    private function observe(string $key, string $payload, bool $released = false): void
    {
        try {
            app(config('conductor.redis_observer', QueueObserver::class))->redis($this->getConnectionName(), substr($key, strlen('queues:')), $payload, $released);
        } catch (\Throwable) {
            // A reporting outage must not make the producer retry a successful write.
        }
    }

    public function getConnection()
    {
        return $this->redis instanceof \Robin6750\LaravelConductor\Pool\RedisManager
            ? $this->redis->queueConnection($this->connection) : parent::getConnection();
    }

    /** Stamp immediate pushes at dispatch, including jobs replayed through pushRaw. */
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $payload = $this->withTiming($payload);
        if (!str_contains($payload, '"ordered_key"') || !isset(json_decode($payload)->ordered_key)) {
            $id = parent::pushRaw($payload, $queue, $options);
            $this->observe($this->getQueue($queue), $payload);
            return $id;
        }

        return $this->retryOrdered($payload, $queue);
    }

    /** Use the same availability timestamp in the payload and Redis delayed score, after commit. */
    public function later($delay, $job, $data = '', $queue = null)
    {
        $queue = $this->smartQueue($job, $queue);
        $payload = $this->createPayload($job, $queue, $data);

        return $this->enqueueUsing($job, $payload, $queue, $delay, function ($payload, $queue, $delay) {
            $availableAt = $this->availableAt($delay);
            $payload = $this->withTiming($payload, $availableAt);
            $id = $this->laterRaw(Carbon::createFromTimestampUTC($availableAt), $payload, $queue);
            $this->observe($this->getQueue($queue), $payload);

            return $id;
        });
    }

    /** Atomically release using the original reserved member and the next attempt's timestamps. */
    public function deleteAndRelease($queue, $job, $delay)
    {
        $reserved = $job->getReservedJob();
        $availableAt = $this->availableAt($delay);
        $payload = $this->withTiming($reserved, $availableAt);
        $queue = $this->getQueue($queue);

        $released = $this->getConnection()->eval(<<<'LUA'
if redis.call('zrem', KEYS[2], ARGV[1]) == 0 then return 0 end
redis.call('zadd', KEYS[1], ARGV[2], ARGV[3])
return true
LUA, 2, $queue.':delayed', $queue.':reserved', $reserved, $availableAt, $payload);

        if ($released) {
            if (str_contains($reserved, '"ordered_key"')) {
                OrderedQueueMonitor::record($this->getConnection(), json_decode($reserved, true) ?: [], 'released', $availableAt);
            }
            $this->observe($queue, $payload, true);
        }
    }

    private function withTiming(string $payload, ?int $availableAt = null): string
    {
        try {
            $decoded = json_decode($payload);
            if ($decoded instanceof \stdClass && is_int($decoded->attempts ?? null)) {
                $enqueuedAt = QueueJobContext::nowMs();
                $observation = (object) ($decoded->queue_observation ?? []);
                // Keep the original timestamp across releases, expired reservations and replay.
                if ($decoded->attempts === 0 && !isset($decoded->retry_of)) {
                    $observation->first_enqueued_at_ms ??= $enqueuedAt;
                }
                $observation->enqueued_at_ms = $enqueuedAt;
                $observation->ready_at_ms = max($enqueuedAt, ($availableAt ?? 0) * 1000);
                $observation->timing_attempt = $decoded->attempts;
                $decoded->queue_observation = $observation;

                return json_encode($decoded) ?: $payload;
            }
        } catch (\Throwable) {
            // 观测失败时仍用原 payload 完成投递或释放。
        }

        return $payload;
    }
}
