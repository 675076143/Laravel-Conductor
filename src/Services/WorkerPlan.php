<?php

namespace Robin6750\LaravelConductor\Services;

final class WorkerPlan
{
    /** Laravel queue:work options, independent of the number of consumers. */
    public const OPTIONS = [
        'smart-default' => [1, 2, 120, 128],
        'long-running' => [1, 1, 900, 1024],
        'high-memory' => [1, 2, 600, 4096],
        'critical' => [3, 3, 60, 512],
        'high-cpu' => [1, 2, 300, 512],
        'io' => [1, 3, 180, 256],
    ];

    public static function limits(): array
    {
        $limits = [];
        foreach (self::OPTIONS as $queue => $_) {
            $range = config('conductor.process_preview', [])["redis / $queue"] ?? null;
            if (!is_array($range) || count($range) !== 2 || !array_is_list($range)
                || !is_int($range[0]) || !is_int($range[1]) || $range[0] < 1 || $range[1] < $range[0]) {
                throw new \InvalidArgumentException("Invalid process bounds for $queue");
            }
            $limits[$queue] = $range;
        }
        return $limits;
    }

    public static function command(string $queue): array
    {
        [$sleep, $tries, $timeout, $memory] = self::OPTIONS[$queue];
        if ($queue === 'smart-default') {
            // Allow the existing post-job collector to run before the worker exits.
            $memory = max($memory, min(512, (int) config('conductor.recycle_mb', 0)));
        }
        $args = [PHP_BINARY, base_path('artisan'), 'queue:work', 'redis', "--queue=$queue",
            "--sleep=$sleep", "--tries=$tries", "--timeout=$timeout", "--memory=$memory", '--quiet'];
        if ($queue === 'high-memory' && config('conductor.isolate_high_memory', false)) {
            $args[] = '--max-jobs=1';
        }
        return $queue === 'high-cpu' ? ['nice', '-n', '10', ...$args] : $args;
    }

    /** All managers use the same sorted snapshot. Never multiply a global backlog by Pod count. */
    public static function allocate(array $snapshot, string $instance, array $limits, array $current, array $ready, int $now, array $reserved = []): array
    {
        $fleet = $snapshot['fleet'] ?? [];
        $age = $now - ($snapshot['time'] ?? 0);
        $pods = array_filter($fleet['instances'] ?? [], static fn ($p) => $p['role'] === 'smart-worker');
        if ($age < 0 || $age > 90 || !isset($pods[$instance]) || !empty($fleet['pools']['smart-worker']['rollout'])
            || ($fleet['containers'] ?? null) === null) {
            return $current;
        }
        ksort($pods);
        $rank = array_search($instance, array_keys($pods), true);
        $count = count($pods);
        foreach ($limits as $queue => [$min, $max]) {
            $label = "redis / $queue";
            $plan = $fleet['process_preview'][$label] ?? [];
            $counts = array_map(static fn ($p) => $p['queues'][$label] ?? 0, $pods);
            if (min($counts) < 1 || max($counts) > $max || !isset($ready[$queue])
                || !empty($fleet['capacity'][$label]['shared'])) {
                continue;
            }
            $total = array_sum($counts);
            $target = $plan['target'] ?? $total;
            $waiting = $ready[$queue];
            if ($waiting > 0) {
                // A new burst may have no latency histogram yet.
                $busy = $reserved[$queue] ?? $plan['busy'] ?? $total;
                $duration = $plan['runtime_p90_ms'] ?? 0;
                $seconds = max(1, (int) (config('conductor.target_wait_seconds', [])[$queue] ?? 15));
                // A free slot can process several short jobs within the wait budget.
                $slots = $duration > 0 ? min($waiting, (int) ceil($waiting * $duration / ($seconds * 1000))) : $waiting;
                $target = max($total, $target, $busy + $slots);
            } elseif (!isset($plan['target'])) {
                continue;
            }
            $local = intdiv($target, $count) + (int) ($rank < $target % $count);
            if ($local < $current[$queue] && ($waiting || $target >= $total || $counts[$instance] !== $current[$queue])) {
                continue;
            }
            $current[$queue] = min($max, max($min, $local));
        }
        return $current;
    }
}
