<?php

namespace Robin6750\LaravelConductor\Services;

/** Reserve headroom only for new elastic workers. Minimums still start on cold pods. */
final class WorkerBudget
{
    private array $belowSince = [];

    public function slots(array $usage): int
    {
        $slots = 2;
        if (($usage['cores'] ?? 0) > 0) {
            if (!isset($usage['cpu'])) {
                return 0;
            }
            $spare = 0.85 * $usage['cores'] - $usage['cpu'];
            $slots = min($slots, floor($spare / max(0.01, (float) config('conductor.worker_reserve_cores', 0.1))));
        }
        if (($usage['limit'] ?? 0) > 0) {
            if (!isset($usage['memory'])) {
                return 0;
            }
            $spare = 0.75 * $usage['limit'] - $usage['memory'];
            $slots = min($slots, floor($spare / max(1, (int) config('conductor.worker_reserve_mb', 128))));
        }
        return max(0, (int) $slots);
    }

    public function ioLimit(int $limit, array $usage): int
    {
        $slots = $this->slots($usage);
        return match ($slots) {
            0 => 1,
            1 => max(1, intdiv($limit, 2)),
            default => $limit,
        };
    }

    public function keepWarm(array $counts, array $target, int $now): array
    {
        $grace = max(0, min(300, (int) config('conductor.shrink_grace_seconds', 30)));
        foreach ($counts as $queue => $count) {
            if ($target[$queue] >= $count) {
                unset($this->belowSince[$queue]);
                continue;
            }
            $this->belowSince[$queue] ??= $now;
            if ($now - $this->belowSince[$queue] < $grace) {
                $target[$queue] = $count;
            }
        }
        return $target;
    }
}
