<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Contracts\Cache\Repository;

class QueuePodRecommendations
{
    public static function pools(): array
    {
        return config('conductor.capacity_pools') ?? array_unique([...array_keys(config('conductor.pools', [])), 'smart-worker']);
    }

    public static function maxPods(): int
    {
        return (int) config('conductor.manual_pod_max', 30);
    }

    public const MINUTES = [10, 15, 30, 60];
    private const BOOST = ':v1:manual-floor:';
    private const PREFIX = ':v1:last-target:';
    private const TTL = 600;

    // 同一 Deployment 的新旧 ReplicaSet 心跳会重叠 90 秒。
    // 保留可见实例和真实负载缺口，但不能把临时副本数作为新的维持或缩容基线。
    public static function guardRollout(array $fleet): array
    {
        $revisions = [];
        foreach ($fleet['instances'] ?? [] as $instance) {
            $pool = $instance['role'] ?? null;
            if (!in_array($pool, static::pools(), true)
                || !preg_match('/^(.+)-([a-z0-9]{8,10})-[a-z0-9]{5}$/D', $instance['pod'] ?? '', $parts)) {
                continue;
            }
            [, $deployment, $revision] = $parts;
            $revisions[$pool][$deployment][$revision] = true;
            $group = $fleet['pools'][$pool] ?? null;
            if (count($revisions[$pool][$deployment]) < 2 || !$group || ($group['extra'] ?? 0) > 0) {
                continue;
            }
            $fleet['pools'][$pool]['rollout'] = true;
            $fleet['pools'][$pool]['target'] = null;
            $fleet['pools'][$pool]['reason'] = '新旧版本 Pod 心跳重叠，暂停更新副本建议';
        }

        return $fleet;
    }

    public static function validRows(array $snapshot, int $now): array
    {
        $time = $snapshot['time'] ?? null;
        if (!is_int($time) || $time > $now || $now - $time > 90) {
            return [];
        }
        $rows = [];
        foreach ($snapshot['rows'] ?? [] as $row) {
            if (($row['connection'] ?? null) === 'redis' && isset($row['queue'])) {
                $rows[$row['queue']] = $row;
            }
        }
        foreach (\Robin6750\LaravelConductor\Conductor::SMART_QUEUES as $name) {
            $row = $rows[$name] ?? [];
            if (($row['data_status'] ?? null) !== 'ok' || !isset($row['ready_count'], $row['due_delayed_count'])) {
                return [];
            }
        }

        return $rows;
    }

    // 仅采样端更新。未知目标和 Prometheus 抓取都不能延长上次建议的有效期。
    public static function remember(Repository $store, array $snapshot): void
    {
        if (!self::validRows($snapshot, time())) {
            return;
        }
        foreach (static::pools() as $pool) {
            $target = $snapshot['fleet']['pools'][$pool]['target'] ?? null;
            if (is_int($target) && $target > 0) {
                $store->put(config('conductor.panel_prefix').self::PREFIX.$pool, ['target' => $target, 'time' => $snapshot['time']], self::TTL);
            }
        }
    }

    public static function setFloor(Repository $store, string $pool, int $pods, int $minutes, int|string $operator): void
    {
        if (!in_array($pool, static::pools(), true) || !in_array($minutes, self::MINUTES, true)
            || $pods < 1 || $pods > static::maxPods()) {
            throw new \InvalidArgumentException('无效的临时扩容参数');
        }
        $now = time();
        $point = ['target' => $pods, 'time' => $now, 'expires' => $now + 60 * $minutes, 'operator' => $operator];
        if (!$store->put(config('conductor.panel_prefix').self::BOOST.$pool, $point, 60 * $minutes)) {
            throw new \RuntimeException('无法保存临时扩容建议');
        }
    }

    public static function clearFloor(Repository $store, string $pool): void
    {
        $store->forget(config('conductor.panel_prefix').self::BOOST.$pool);
    }

    // 自动建议与临时下限分别保存，抓取、自动采样和发布均不延长手动设置的有效期。
    public static function resolve(Repository $store, array $snapshot, int $now): array
    {
        $targets = self::automatic($store, $snapshot, $now);
        foreach (static::pools() as $pool) {
            $floor = $store->get(config('conductor.panel_prefix').self::BOOST.$pool);
            if (!is_array($floor) || ($floor['expires'] ?? 0) <= $now
                || !is_int($floor['target'] ?? null) || $floor['target'] < 1
                || $floor['target'] > static::maxPods()) {
                continue;
            }
            $autoTime = $targets[$pool]['time'] ?? null;
            $automatic = $targets[$pool]['target'] ?? null;
            if ($floor['target'] > ($automatic ?? 0)) {
                $targets[$pool] = ['target' => $floor['target'], 'time' => $floor['time']];
            }
            $targets[$pool]['automatic_time'] = $autoTime;
            $targets[$pool]['automatic'] = $automatic;
            $targets[$pool]['floor'] = $floor;
        }

        return $targets;
    }

    private static function automatic(Repository $store, array $snapshot, int $now): array
    {
        $result = [];
        foreach (static::pools() as $pool) {
            $target = $snapshot['fleet']['pools'][$pool]['target'] ?? null;
            if (is_int($target) && $target > 0) {
                $result[$pool] = ['target' => $target, 'time' => $snapshot['time']];
                continue;
            }
            $last = $store->get(config('conductor.panel_prefix').self::PREFIX.$pool);
            $time = $last['time'] ?? null;
            $target = $last['target'] ?? null;
            if (is_int($time) && $time <= $now && $now - $time < self::TTL && is_int($target) && $target > 0) {
                $result[$pool] = $last;
            }
        }

        return $result;
    }
}
