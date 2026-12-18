<?php

namespace Robin6750\LaravelConductor\Services;

final class QueueBacklog
{
    /** Precondition: a complete Redis queue sample. */
    public static function pending(array $row): int
    {
        return $row['ready_count'] + $row['due_delayed_count'];
    }

    // Only consecutive minute samples count. A repeated run replaces this minute.
    public static function sample(array $rows, int $now, array $previous = []): array
    {
        $minute = intdiv($now, 60);
        $history = $previous['history'] ?? [];
        unset($history[$minute]);
        $last = $history[$minute - 1] ?? null;
        if (!$last || $now - $last['time'] > 90 || $now <= $last['time']) {
            $history = [];
            $last = null;
        }
        $partial = !$rows;
        $items = $counts = [];
        $ready = $due = $expired = $failed = 0;
        foreach ($rows as $row) {
            if ($row['data_status'] !== 'ok') {
                $partial = true;
                continue;
            }
            $name = $row['connection'].' / '.$row['queue'];
            $ready += $row['ready_count'];
            $due += $row['due_delayed_count'];
            $expired += $row['expired_reserved_count'];
            $failed += $row['ordered_failed'] ?? 0;
            $pending = self::pending($row);
            $counts[$name] = $pending;
            if (!$pending && !$row['expired_reserved_count'] && empty($row['ordered_failed'])) {
                continue;
            }
            $streak = (int) ($pending > 0);
            while ($streak && ($history[$minute - $streak]['counts'][$name] ?? 0) > 0) {
                ++$streak;
            }
            $delta = isset($last['counts'][$name]) ? $pending - $last['counts'][$name] : null;
            $age = max($row['head_wait_ms'] ?? 0, $row['head_blocked_ms'] ?? 0, $row['oldest_due_delay_ms'] ?? 0);
            $level = match (true) {
                !empty($row['ordered_failed']), $row['expired_reserved_count'] > 0,
                    ($row['head_blocked_ms'] ?? 0) >= 60000 => 4,
                $age >= 60000 => 3,
                $streak >= 3 => 2,
                default => 1,
            };
            $items[$name] = compact('level', 'pending', 'streak', 'delta', 'age') + array_intersect_key($row,
                array_flip(['head_wait_ms','head_blocked_ms','oldest_due_delay_ms','expired_reserved_count','ordered_failed','due_delayed_count']));
        }
        uasort($items, static fn ($a, $b) => [$b['level'], $b['age'], $b['pending']] <=> [$a['level'], $a['age'], $a['pending']]);
        $history[$minute] = ['time' => $now, 'counts' => $counts, 'total' => $partial ? null : $ready + $due];
        $history = array_slice($history, -60, null, true);
        return compact('history', 'items', 'partial', 'ready', 'due', 'expired', 'failed');
    }
}
