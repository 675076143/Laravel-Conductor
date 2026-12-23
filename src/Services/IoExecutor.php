<?php

namespace Robin6750\LaravelConductor\Services;

/** Only explicitly supplied operations share a runtime. Laravel retains one delivery and timeout. */
final class IoExecutor
{
    /** @param list<\Closure> $operations */
    public static function run(array $operations, int $limit): array
    {
        if (!array_is_list($operations)) {
            throw new \InvalidArgumentException('Expected a list of independent operations');
        }
        foreach ($operations as $operation) {
            if (!$operation instanceof \Closure) {
                throw new \InvalidArgumentException('Expected closures created inside the worker');
            }
        }
        $limit = min(32, $limit, count($operations));
        if ($limit < 2 || !extension_loaded('swoole') || !class_exists(\Swoole\Coroutine\Scheduler::class)
            || \Swoole\Coroutine::getCid() >= 0) {
            return array_map(static fn ($operation) => $operation(), $operations);
        }

        $results = [];
        $error = null;
        $next = 0;
        $scheduler = new \Swoole\Coroutine\Scheduler();
        for ($i = 0; $i < $limit; ++$i) {
            $scheduler->add(static function () use (&$next, &$error, &$results, $operations) {
                while (!$error && $next < count($operations)) {
                    $index = $next++;
                    try {
                        $results[$index] = $operations[$index]();
                    } catch (\Throwable $failure) {
                        $error ??= $failure;
                    }
                }
            });
        }
        // Never replay operations serially after a partial failure.
        $scheduler->start();
        if ($error) {
            throw $error;
        }
        if (count($results) !== count($operations)) {
            throw new \RuntimeException('Incomplete I/O group');
        }
        ksort($results);
        return $results;
    }
}
