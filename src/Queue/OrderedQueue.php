<?php

namespace Robin6750\LaravelConductor\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;

/** The host driver owns payload preparation, transactions and queue events. */
interface OrderedQueue
{
    public function prepareOrderedJob(ShouldQueue $job, ?string $queue): void;

    public function ordered(array $jobs, string $key): void;
}
