<?php

namespace Robin6750\LaravelConductor\Services;

final class QueueIdleCapacity
{
    public const IDLE_MINUTES = 1440;
    public const STABLE_MINUTES = 60;

    /** Keep only the current streak, never a list of minute snapshots. */
    public function sample(array $fleet, array $rows, ?array $metrics, array $previous, int $minute): ?array
    {
        if (($metrics['end'] ?? null) !== $minute || !empty($metrics['overflow']) || !empty($metrics['combined'])
            || empty($fleet['instances']) || $fleet['containers'] === null) {
            return null;
        }
        // A missing event bucket is indistinguishable from a fleet-wide collection outage.
        $events = array_flip(['in', 'started', 'done', 'failed', 'released']);
        for ($i = $minute - 15; $i < $minute; ++$i) {
            if (!array_sum(array_intersect_key($metrics['trend'][$i] ?? [], $events))) {
                return null;
            }
        }

        $idle = [];
        foreach ($rows as $row) {
            $label = $row['connection'].' / '.$row['queue'];
            $item = $fleet['capacity'][$label] ?? [];
            if (empty($item['workers']) || $row['data_status'] !== 'ok'
                || isset($metrics['groups']['queues'][$label])) {
                continue;
            }
            foreach (['ready_count', 'delayed_count', 'due_delayed_count', 'reserved_count',
                'expired_reserved_count', 'ordered_waiting', 'ordered_failed'] as $field) {
                if (($row[$field] ?? null) !== 0) {
                    continue 2;
                }
            }

            $role = $item['role'];
            $counts = [];
            foreach ($fleet['instances'] as $key => $instance) {
                if (isset($instance['queues'][$label])) {
                    $counts[$key] = $instance['queues'][$label];
                }
            }
            $shared = $item['shared'] || !isset($fleet['pools'][$role]);
            $uniform = !$shared && $counts && count($counts) === $fleet['pools'][$role]['pods']
                && min($counts) === max($counts);
            $identity = $uniform ? sha1(json_encode([$role, $counts])) : null;
            $last = $previous[$label] ?? [];
            if (!in_array($last['minute'] ?? null, [$minute - 1, $minute], true)) {
                $last = [];
            }
            $since = $last['since'] ?? $minute;
            $stable = $identity && ($last['identity'] ?? null) === $identity ? $last['stable'] : $minute;
            $minutes = $minute - $since + 1;
            $reduce = 0;
            if ($shared) {
                $action = '共享或跨组，按组评估';
            } elseif (!$uniform) {
                $action = '各 Pod 监听数不一致';
            } elseif ($minutes < self::IDLE_MINUTES) {
                $action = '观察至 24 小时';
            } elseif ($minute - $stable + 1 < self::STABLE_MINUTES) {
                $action = '等待配置稳定 60 分钟';
            } elseif (min($counts) === 1) {
                $action = '已达保留量，评估合并';
            } else {
                $reduce = $item['workers'] - count($counts);
                $action = '评估每 Pod '.min($counts).' → 1';
            }
            $idle[$label] = compact('minute', 'since', 'identity', 'stable', 'minutes', 'action', 'reduce', 'shared')
                + array_intersect_key($item, array_flip(['role', 'workers', 'instances']));
        }
        uasort($idle, static fn ($a, $b) => [$b['reduce'], $b['minutes'], $b['workers']]
            <=> [$a['reduce'], $a['minutes'], $a['workers']]);

        return $idle;
    }
}
