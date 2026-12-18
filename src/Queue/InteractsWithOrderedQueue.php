<?php

namespace Robin6750\LaravelConductor\Queue;

use Robin6750\LaravelConductor\Conductor;

/** Share the FIFO protocol without replacing the host Redis driver's event lifecycle. */
trait InteractsWithOrderedQueue
{
    abstract protected function orderedPushed(string $key, string $payload): void;

    protected function orderedPayload(object $job, string $payload): string
    {
        return $payload;
    }

    protected function orderedDeleted(string $key, object $job): void
    {
        // Native Laravel jobs already report their own completion.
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
            $payload = $this->orderedPayload($job, json_encode($data, JSON_THROW_ON_ERROR));
            $entries[] = ['queue' => $this->getQueue($queue), 'payload' => $payload, 'id' => $data->uuid];
        }

        $push = function () use ($entries, $digest, $jobs) {
            foreach ($entries as $i => $entry) {
                $entries[$i]['payload'] = $this->withTiming($entry['payload']);
            }
            (new OrderedRedis($this->getConnection(), $digest))->enqueue($entries);
            foreach ($entries as $i => $entry) {
                $this->orderedPushed($entry['queue'], $entry['payload']);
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
        if ($fifo->finish($key, $data['uuid'], $job->getReservedJob(), $job->hasFailed(), $data['ordered_group'] ?? null)) {
            $this->orderedDeleted($key, $job);
        }
    }

    protected function retryOrdered(string $payload, string $queue): string
    {
        $data = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        // A manual retry consumes one failure receipt and appends the unfinished chain.
        // Only legacy failed heads still resume in place.
        if ($queue !== $data->ordered_queue || !in_array($queue, Conductor::SMART_QUEUES, true)) {
            throw new \InvalidArgumentException('Invalid ordered queue destination');
        }
        $key = $this->getQueue($queue);
        $fifo = new OrderedRedis($this->getConnection(), $data->ordered_key);
        $fifo->enqueue([['queue' => $key, 'payload' => $payload, 'id' => $data->uuid]], $data->retry_of ?? $data->uuid);
        $this->orderedPushed($key, $payload);

        return $data->uuid;
    }
}
