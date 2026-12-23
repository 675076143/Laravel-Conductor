<?php

namespace Robin6750\LaravelConductor\Services;

/** Read-only cluster sizing. Never feed these targets into Pod recommendations. */
final class QueueProcessPreview
{
    public static function sample(array $fleet, array $rows, ?array $metrics, array $limits, array $previous, int $minute): array
    {
        $pods = array_filter($fleet['instances'], static fn ($pod) => $pod['role'] === 'smart-worker');
        $complete = $pods && $fleet['containers'] !== null && ($metrics['end'] ?? null) === $minute
            && empty($metrics['missing']) && empty($metrics['combined']) && empty($metrics['overflow'])
            && empty($fleet['pools']['smart-worker']['rollout']);
        $output = [];
        foreach ($rows as $row) {
            $label = $row['connection'].' / '.$row['queue'];
            $item = $fleet['capacity'][$label] ?? null;
            if (!$item || $item['role'] !== 'smart-worker' || !isset($limits[$label])) {
                continue;
            }
            [$min, $max] = $limits[$label];
            $counts = array_map(static fn ($pod) => $pod['queues'][$label] ?? 0, $pods);
            $workers = array_sum($counts);
            $busy = $row['reserved_count'] ?? null;
            $base = compact('workers', 'min', 'max');
            if (!$complete || $item['shared'] || $item['backlog'] === null || $busy === null
                || $busy > $workers || $min < 1 || $max < $min || min($counts) < 1 || max($counts) > $max) {
                $output[$label] = $base + ['reason' => '检查采样、心跳或进程范围'];
                continue;
            }
            $stats = $metrics['groups']['queues'][$label] ?? [];
            if ($row['expired_reserved_count'] || !empty($row['ordered_failed']) || !empty($stats['failed']) || !empty($stats['released'])) {
                $output[$label] = $base + ['reason' => '异常保护'];
                continue;
            }
            $base += ['busy' => $busy, 'idle' => $workers - $busy];
            $p90 = $stats['runtime_ms'][90] ?? 0;
            $pending = $item['backlog'];
            if (($stats || $pending) && (($stats['runtime_ms']['n'] ?? 0) < 30 || !$p90)) {
                $output[$label] = $base + ['reason' => '耗时样本不足'];
                continue;
            }
            $load = (($stats['in'] ?? 0) / 15 + $pending / 10) * $p90 / 45000;
            $need = max(count($pods) * $min, (int) ceil(max($busy / 0.75, $load)));
            // Changing slot counts is the expected result of a decision, not a new fleet.
            ksort($counts);
            $identity = sha1(json_encode([array_keys($counts), $min, $max]));
            $base['runtime_p90_ms'] = $p90;
            $history = $previous[$label] ?? [];
            $recent = ($history['identity'] ?? null) === $identity ? ($history['samples'] ?? []) : [];
            // Keep actual demand in history. An instantaneous queue depth only vetoes
            // this minute; sustained pressure continues to protect every sample.
            $samples = [$minute => max($need, min($workers, $busy + $pending))];
            for ($i = 1; $i <= 3 && isset($recent[$minute - $i]); ++$i) {
                $samples[$minute - $i] = $recent[$minute - $i];
            }
            $peak = max($samples);
            $target = min(count($pods) * $max, max($need, count($samples) === 4 ? min($workers, $peak) : $workers));
            if ($pending) {
                $target = max($workers, $target);
            }
            $reason = match (true) {
                $need > count($pods) * $max => '达到进程上限',
                $pending && $need < $workers => '有积压，暂停回收',
                $need < $workers && $target === $workers => '等待连续低负载',
                $target < $workers => '可回收 '.($workers - $target).' 个',
                $target > $workers => '可增加 '.($target - $workers).' 个',
                default => '维持',
            };
            $output[$label] = $base + compact('identity', 'samples', 'target', 'reason');
        }
        return $output;
    }
}
