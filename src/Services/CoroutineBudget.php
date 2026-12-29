<?php

namespace Robin6750\LaravelConductor\Services;

/** Reserve capacity for additional in-flight operations, never for the first job. */
final class CoroutineBudget
{
    public static function enabled(): bool
    {
        return (bool) (config('conductor.coroutine_budget') ?? config('conductor.resource_budget', false));
    }

    /** @return array{int,string} Effective concurrency and the binding constraint. */
    public static function decide(int $limit, array $usage): array
    {
        $limit = max(1, min(32, $limit));
        $reason = 'limit';
        if ($limit === 1) {
            return [1, $reason];
        }
        foreach ([
            ['cpu', 'cores', 0.85, 'coroutine_reserve_cores', 0.01],
            ['memory', 'limit', 0.75, 'coroutine_reserve_mb', 16],
        ] as [$metric, $capacity, $fraction, $key, $default]) {
            if (($usage[$capacity] ?? 0) <= 0) {
                continue;
            }
            if (!isset($usage[$metric])) {
                return [1, $metric.'_missing'];
            }
            $reserve = (float) config('conductor.'.$key, $default);
            $spare = $fraction * $usage[$capacity] - $usage[$metric];
            $allowed = 1 + (int) floor(max(0, $spare) / ($reserve > 0 ? $reserve : $default) + 1e-9);
            if ($allowed < $limit) {
                $limit = $allowed;
                $reason = $metric.'_pressure';
            }
        }
        return [$limit, $reason];
    }
}
