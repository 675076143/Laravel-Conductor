<?php

namespace Robin6750\LaravelConductor\Queue;

use Robin6750\LaravelConductor\ShouldQueueSmart;
use Robin6750\LaravelConductor\Services\QueueJobContext;
use Robin6750\LaravelConductor\Conductor;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Carbon;
use Illuminate\Queue\RedisQueue;
use Robin6750\LaravelConductor\QueueObserver;

class ObservedRedisQueue extends RedisQueue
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
        if ($queue === null && $job instanceof CallQueuedListener
            && is_a($job->class, ShouldQueueSmart::class, true)) {
            return Conductor::prepareWrappedJob($job);
        }
        if ($queue === null && $job instanceof SendQueuedNotifications && $job->notification instanceof ShouldQueueSmart) {
            return Conductor::prepareWrappedJob($job);
        }
        return $queue;
    }

    /** Serialize all steps before registering a single transaction callback. */
    public function ordered(array $jobs, string $key): void
    {
        $digest = hash('sha256', $key);
        $entries = [];
        // One submission ID per call, independent of the serialization key.
        $group = (string) \Illuminate\Support\Str::uuid();
        $afterCommit = false;
        foreach ($jobs as $job) {
            $queue = $job->queue;
            if (!in_array($queue, Conductor::SMART_QUEUES, true)) {
                throw new \InvalidArgumentException('Invalid ordered queue destination');
            }
            $afterCommit = $afterCommit || $this->shouldDispatchAfterCommit($job);
            $raw = $this->createPayload($job, $this->getQueue($queue));
            $data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            $data->ordered_key = $digest;
            $data->ordered_queue = $queue;
            $data->ordered_group = $group;
            $payload = json_encode($data, JSON_THROW_ON_ERROR);
            $entries[] = ['queue' => $this->getQueue($queue), 'payload' => $payload, 'id' => $data->uuid];
        }

        $push = function () use ($entries, $digest, $jobs) {
            foreach ($entries as $i => $entry) {
                $entries[$i]['payload'] = $this->withTiming($entry['payload']);
            }
            (new OrderedRedis($this->getConnection(), $digest))->enqueue($entries);
            foreach ($entries as $i => $entry) {
                $this->observe($entry['queue'], $entry['payload']);
                $this->raiseJobQueuedEvent($entry['id'], $jobs[$i]);
            }
        };
        if ($afterCommit && $this->container->bound('db.transactions')) {
            $this->container->make('db.transactions')->addCallback($push);
        } else {
            $push();
        }
    }

    public function deleteReserved($queue, $job)
    {
        $data = $job->payload();
        if (!isset($data['ordered_key'])) {
            return parent::deleteReserved($queue, $job);
        }

        $key = $this->getQueue($queue);
        $fifo = new OrderedRedis($this->getConnection(), $data['ordered_key']);
        $fifo->finish($key, $data['uuid'], $job->getReservedJob(), $job->hasFailed(), $data['ordered_group'] ?? null);
    }

    private function observe(string $key, string $payload, bool $released = false): void
    {
        try {
            app(QueueObserver::class)->redis($this->getConnectionName(), substr($key, strlen('queues:')), $payload, $released);
        } catch (\Throwable) {
            // A reporting outage must not make the producer retry a successful write.
        }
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

        $data = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        // A manual retry consumes one failure receipt and appends the unfinished chain.
        // Only legacy failed heads still resume in place.
        if ($queue !== $data->ordered_queue || !in_array($queue, Conductor::SMART_QUEUES, true)) {
            throw new \InvalidArgumentException('Invalid ordered queue destination');
        }
        $key = $this->getQueue($queue);
        $fifo = new OrderedRedis($this->getConnection(), $data->ordered_key);
        $fifo->enqueue([['queue' => $key, 'payload' => $payload, 'id' => $data->uuid]], $data->retry_of ?? $data->uuid);
        $this->observe($key, $payload);

        return $data->uuid;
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
