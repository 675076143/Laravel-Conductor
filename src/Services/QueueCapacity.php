<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Contracts\Cache\Repository;

final class QueueCapacity
{
    // 覆盖低流量的 30 分钟稳定窗口及滚动发布；仅在队列快照持续有效时使用。
    private const MAX_AGE = 45 * 60;

    public static function scalingMetrics(?array $metrics): ?array
    {
        if (!$metrics || !empty($metrics['overflow']) || !empty($metrics['combined']) || !empty($metrics['missing'])) {
            return $metrics;
        }

        // Never change the report used for event counts or the arrival rate used for demand.
        $ignoreManual = config('conductor.ignore_explicit_releases', false);
        $deferred = config('conductor.deferred_jobs', []);
        $threshold = min(100, (float) config('conductor.retry_tolerance_percent', 0));
        $jobs = [];
        foreach ($metrics['groups']['jobs'] ?? [] as $label => $job) {
            if (empty($job['released'])) {
                continue;
            }
            $parts = explode(' / ', $label, 3);
            if (count($parts) === 3) {
                $jobs[$parts[0].' / '.$parts[1]][$label] = $parts[2];
            }
        }

        foreach ($metrics['groups']['queues'] ?? [] as $queue => $stats) {
            if (empty($stats['released']) || empty($stats['release_reason'])) {
                continue;
            }
            $attempts = $stats['started'] ?? 0;
            $retries = $stats['release_reason']['exception_retry'] ?? 0;
            $tolerate = $threshold > 0 && $attempts >= 30 && $retries * 100 < $attempts * $threshold;
            $adjusted = $stats;
            $updates = [];
            $seen = 0;
            $reasons = [];
            foreach ($jobs[$queue] ?? [] as $label => $class) {
                $job = $metrics['groups']['jobs'][$label];
                $seen += $job['released'];
                foreach ($job['release_reason'] ?? [] as $reason => $value) {
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + $value;
                    if ($value < 0 || $reasons[$reason] > ($stats['release_reason'][$reason] ?? 0)) {
                        continue 3;
                    }
                }
                $manual = $job['release_reason']['explicit_release'] ?? 0;
                $retry = $job['release_reason']['exception_retry'] ?? 0;
                if ($manual < 0 || $retry < 0 || array_sum($job['release_reason'] ?? []) > $job['released']) {
                    continue 2;
                }
                $discounts = [
                    'explicit_release' => ($ignoreManual || in_array($class, $deferred, true)) ? $manual : 0,
                    'exception_retry' => $tolerate ? $retry : 0,
                ];
                foreach ($discounts as $reason => $count) {
                    if (!$count) {
                        continue;
                    }
                    if (($adjusted['release_reason'][$reason] ?? 0) < $count) {
                        continue 3;
                    }
                    $job['release_reason'][$reason] -= $count;
                    $job['released'] -= $count;
                    $adjusted['release_reason'][$reason] -= $count;
                    $adjusted['released'] -= $count;
                    $updates[$label] = $job;
                }
            }
            if (!$updates || $seen !== $stats['released']
                || array_sum($adjusted['release_reason']) > $adjusted['released']) {
                continue;
            }
            $metrics['groups']['queues'][$queue] = $adjusted;
            foreach ($updates as $label => $job) {
                $metrics['groups']['jobs'][$label] = $job;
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
                $current['automatic_time'] = $point['time'];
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
