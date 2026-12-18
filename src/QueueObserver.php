<?php

namespace Conductor;

use Conductor\Services\QueueFleet;
use Conductor\Services\QueueJobContext as Context;
use Conductor\Services\QueuePanelMetrics;
use Illuminate\Queue\Events\{JobProcessing, JobProcessed, JobFailed, JobExceptionOccurred, Looping};
use Laravel\Horizon\Events\{JobPushed, JobReleased};

final class QueueObserver
{
    public function subscribe($events): void
    {
        $events->listen(Looping::class, static function ($event) {
            Context::reset();
            QueueFleet::heartbeat($event);
        });
        foreach ([JobProcessing::class, JobProcessed::class, JobFailed::class, JobExceptionOccurred::class,
            JobPushed::class, JobReleased::class] as $type) {
            $events->listen($type, [$this, 'observe']);
        }
    }

    public function observe($event): void
    {
        try {
            if (!config('conductor.panel_metrics')) {
                return;
            }
            if ($event instanceof JobPushed || $event instanceof JobReleased) {
                $payload = json_decode($event->payload->value, true, 512, JSON_THROW_ON_ERROR);
                $fields = Context::fromPayload($payload, $event->connectionName, $event->queue);
                if ($event instanceof JobPushed) {
                    $this->record('enqueued', $fields);
                } else {
                    $key = Context::find($payload, $event->connectionName, $event->queue);
                    $fields['reason'] = Context::hadException($key) ? 'exception_retry' : 'explicit_release';
                    $this->record('released', $fields + Context::metrics($key));
                }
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
