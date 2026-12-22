<?php

namespace Robin6750\LaravelConductor;

use Robin6750\LaravelConductor\Services\QueueFleet;
use Robin6750\LaravelConductor\Services\QueueJobContext as Context;
use Robin6750\LaravelConductor\Services\QueuePanelMetrics;
use Robin6750\LaravelConductor\Services\QueueContainerMemory;
use Robin6750\LaravelConductor\Services\QueueWorkerMemory;
use Illuminate\Queue\Events\{JobProcessing, JobProcessed, JobFailed, JobExceptionOccurred, Looping};
use Robin6750\LaravelConductor\Services\QueueFailures;

final class QueueObserver
{
    public function subscribe($events): void
    {
        $memory = new QueueWorkerMemory();
        $events->listen(JobProcessing::class, [$memory, 'started']);
        $events->listen(Looping::class, static function ($event) use ($memory) {
            Context::reset();
            if ($memory->beforeNextJob($event) === false) {
                return false;
            }
            QueueFleet::heartbeat($event);
            QueueContainerMemory::heartbeat();
        });
        foreach ([JobProcessing::class, JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $type) {
            $events->listen($type, [$this, 'observe']);
        }
    }

    public function redis(string $connection, string $queue, string $raw, bool $released): void
    {
        if (!config('conductor.panel_metrics')) {
            return;
        }
        $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $fields = Context::fromPayload($payload, $connection, $queue);
        if (!$released) {
            $this->record('enqueued', $fields);
            return;
        }
        $key = Context::find($payload, $connection, $queue);
        $fields['reason'] = Context::hadException($key) ? 'exception_retry' : 'explicit_release';
        $this->record('released', array_replace($fields, Context::metrics($key)));
    }

    public function observe($event): void
    {
        if ($event instanceof JobFailed && $event->connectionName === 'redis') {
            try {
                app(QueueFailures::class)->capture($event);
            } catch (\Throwable $error) {
                try {
                    logger()->warning('conductor.failure_capture_failed', ['exception_class' => $error::class]);
                } catch (\Throwable) {
                }
            }
        }
        try {
            if (!config('conductor.panel_metrics')) {
                return;
            }
            $job = $event->job;
            if ($event instanceof JobProcessing) {
                Context::begin($job, $event->connectionName);
                $this->record('started', Context::forJob($job));
                return;
            }
            if ($event instanceof JobExceptionOccurred) {
                Context::markException($job);
                return;
            }
            $key = spl_object_id($job);
            $fields = array_replace(Context::forJob($job), Context::metrics($key));
            Context::finish($key);
            if ($event instanceof JobFailed) {
                $this->record('failed', $fields);
            } elseif (!$job->hasFailed() && !$job->isReleased() && $job->isDeleted()) {
                $this->record('finished', $fields);
            }
        } catch (\Throwable) {
            // Metrics must never abort a queue operation.
        }
    }

    private function record(string $type, array $fields): void
    {
        $fields['event_at_ms'] = Context::nowMs();
        $first = $fields['first_enqueued_at_ms'] ?? null;
        if ($first && $first <= $fields['event_at_ms']) {
            $fields['end_to_end_ms'] = $fields['event_at_ms'] - $first;
        }
        app(QueuePanelMetrics::class)->record('queue_job_'.$type, $fields);
    }
}
