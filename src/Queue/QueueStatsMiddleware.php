<?php

namespace Robin6750\LaravelConductor\Queue;

use Robin6750\LaravelConductor\ProfileJob;
use Robin6750\LaravelConductor\Services\QueueSmartDispatch;

class QueueStatsMiddleware extends ProfileJob
{
    protected function completed(object $job, float $duration, bool $success): void
    {
        $queue = isset($job->job) ? $job->job->getQueue() : ($job->queue ?? 'smart-default');
        QueueSmartDispatch::recordJobCompletion($queue, $job::class, $duration, $success);
    }
}
