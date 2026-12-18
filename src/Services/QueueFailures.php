<?php

namespace Conductor\Services;

use Illuminate\Contracts\Queue\Factory;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Jobs\RetryFailedJob;

final class QueueFailures
{
    public function __construct(private JobRepository $jobs, private Factory $queues) {}

    /** Horizon 5.x lists 50 jobs at a time. Never pass the serialized command or stack trace to Blade. */
    public function recent(int $page): array
    {
        $rows = [];
        foreach ($this->jobs->getFailed(($page - 1) * 50 - 1) as $job) {
            if ($job->status !== 'failed') {
                continue;
            }
            $payload = json_decode($job->payload, true) ?: [];
            $name = $job->name;
            $command = $payload['queue_observation']['command'] ?? null;
            $short = class_basename($name);
            if (is_string($command) && preg_match('/^[a-zA-Z][a-zA-Z0-9_:.-]{0,119}$/D', $command)) {
                $short = $command;
            }
            $tags = array_filter((array) ($payload['tags'] ?? []), static fn ($tag) =>
                is_string($tag) && preg_match('/^[a-zA-Z0-9_:.\\\\-]{1,120}$/D', $tag));
            $history = json_decode($job->retried_by ?? '[]', true) ?: [];
            $last = end($history);
            preg_match('/^([a-zA-Z0-9_\\\\]+)/', $job->exception ?? '', $error);
            $rows[] = [
                'id' => $job->id, 'name' => $name, 'short' => $short, 'queue' => $job->queue,
                'connection' => $job->connection, 'attempts' => $payload['attempts'] ?? null,
                'tags' => implode(', ', $tags), 'failed' => (int) $job->failed_at,
                'runtime' => is_numeric($job->reserved_at) && $job->failed_at >= $job->reserved_at
                    ? round($job->failed_at - $job->reserved_at, 2) : null,
                'error' => $error[1] ?? '—', 'retry' => $last ?: null,
                'eligible' => !$history && $this->eligible($job, $payload),
            ];
        }
        return ['rows' => $rows, 'more' => $this->jobs->totalFailed() > $page * 50];
    }

    private function eligible(object $job, array $payload): bool
    {
        return $job->status === 'failed' && ($payload['uuid'] ?? $payload['id'] ?? null) === $job->id
            && ($job->queue ?? '') !== '' && (config('queue.connections')[$job->connection]['driver'] ?? null) === 'redis';
    }

    /** Only the failed ID comes from the browser. Horizon reconstructs the payload and links the new UUID. */
    public function retry(string $id): ?string
    {
        $job = $this->jobs->findFailed($id);
        if (!$job || !$this->eligible($job, json_decode($job->payload, true) ?: [])
            || !empty(json_decode($job->retried_by ?? '[]', true))) {
            return null;
        }
        // Leave a guard on ambiguous push/ack errors to avoid blindly duplicating business actions.
        if (!cache()->store('redis')->add('conductor:panel:retry:' . hash('sha256', $id), 1, 600)) {
            return null;
        }
        (new RetryFailedJob($id))->handle($this->queues, $this->jobs);
        $history = json_decode($this->jobs->findFailed($id)->retried_by ?? '[]', true) ?: [];
        $latest = end($history);
        if (empty($latest['id'])) {
            throw new \RuntimeException('Missing retry reference');
        }
        return $latest['id'];
    }
}
