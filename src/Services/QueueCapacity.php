<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Contracts\Cache\Repository;

final class QueueCapacity
{
    // 覆盖低流量的 30 分钟稳定窗口及滚动发布；仅在队列快照持续有效时使用。
    private const MAX_AGE = 45 * 60;

    public static function scalingMetrics(?array $metrics): ?array
    {
        $deferred = array_unique(config('conductor.deferred_jobs', []));
        if (!$deferred || !$metrics || !empty($metrics['overflow']) || !empty($metrics['combined']) || !empty($metrics['missing'])) {
            return $metrics;
        }

        // 仅调整容量计算副本。队列汇总与 Job 明细不一致时保留原保护。
        foreach ($metrics['groups']['queues'] ?? [] as $queue => $stats) {
            $discounts = [];
            foreach ($deferred as $class) {
                $label = $queue.' / '.$class;
                $job = $metrics['groups']['jobs'][$label] ?? [];
                $waiting = $job['release_reason']['explicit_release'] ?? 0;
                if ($waiting > 0 && $waiting <= ($job['released'] ?? 0) - ($job['release_reason']['exception_retry'] ?? 0)) {
                    $discounts[$label] = $waiting;
                }
            }
            $total = array_sum($discounts);
            if (!$total || $total > ($stats['release_reason']['explicit_release'] ?? 0)
                || $total > ($stats['released'] ?? 0) - ($stats['release_reason']['exception_retry'] ?? 0)) {
                continue;
            }
            $metrics['groups']['queues'][$queue]['released'] -= $total;
            $metrics['groups']['queues'][$queue]['release_reason']['explicit_release'] -= $total;
            foreach ($discounts as $label => $waiting) {
                $metrics['groups']['jobs'][$label]['released'] -= $waiting;
                $metrics['groups']['jobs'][$label]['release_reason']['explicit_release'] -= $waiting;
            }
        }
        return $metrics;
    }

    /** 仅沿用上次真实的自动建议，不把临时下限、发布期间的 Pod 数或抓取时刻写成新建议。 */
    public static function history(array $snapshot, array $previous, int $now): array
    {
        $history = [];
        $valid = QueuePodRecommendations::validRows($snapshot, $now);
        foreach (QueuePodRecommendations::pools() as $pool) {
            $target = $snapshot['fleet']['pools'][$pool]['target'] ?? null;
            $point = $previous[$pool] ?? [];
            if ($valid && is_int($target) && $target > 0) {
                $point = ['target' => $target, 'time' => $snapshot['time']];
            }
            if (is_int($point['target'] ?? null) && $point['target'] > 0
                && is_int($point['time'] ?? null) && $point['time'] <= $now && $now - $point['time'] < self::MAX_AGE) {
                $history[$pool] = $point;
            }
        }
        return $history;
    }

    public static function resolve(Repository $store, array $snapshot, int $now): array
    {
        $targets = QueuePodRecommendations::resolve($store, $snapshot, $now);
        if (!QueuePodRecommendations::validRows($snapshot, $now)) {
            return $targets;
        }
        foreach (self::history($snapshot, $snapshot['last_targets'] ?? [], $now) as $pool => $point) {
            $current = $targets[$pool] ?? [];
            if (isset($current['target']) && (!isset($current['floor']) || isset($current['automatic']))) {
                continue;
            }
            if (isset($current['floor'])) {
                $current['automatic'] = $point['target'];
                if ($current['target'] >= $point['target']) {
                    $targets[$pool] = $current;
                    continue;
                }
            }
            $targets[$pool] = $point + $current;
        }
        return $targets;
    }
}
