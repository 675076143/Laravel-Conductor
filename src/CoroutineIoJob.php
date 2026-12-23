<?php

namespace Robin6750\LaravelConductor;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Robin6750\LaravelConductor\Services\IoExecutor;
use Robin6750\LaravelConductor\Services\QueueContainerUsage;
use Robin6750\LaravelConductor\Services\WorkerBudget;

/** One idempotent Laravel job. Do not share connections or mutable application state across operations. */
abstract class CoroutineIoJob implements ShouldQueue
{
    use Queueable;

    /** @return list<\Closure> Build operations at execution time, never serialize closures. */
    abstract protected function operations(): array;

    /** Runs outside the scheduler after every operation succeeds, in original input order. */
    abstract protected function complete(array $results): void;

    final public function handle(): void
    {
        $limit = $this->queue === 'io' ? (int) config('conductor.io_concurrency', 1) : 1;
        $limit = min(32, max(1, $limit));
        if ($limit > 1 && config('conductor.resource_budget', false)) {
            $limit = (new WorkerBudget())->ioLimit($limit, QueueContainerUsage::sample());
        }
        $this->complete(IoExecutor::run($this->operations(), $limit));
    }
}
