<?php

namespace Robin6750\LaravelConductor\Services;

/** Estimate a single replica reduction across all queues served by the same Pods. */
final class QueueScaleDown
{
    private const WINDOW = 60;

    /** Keep one bounded history per pool, including minute and Pod identity to detect gaps and rollouts. */
    public function apply(array &$fleet, array $rows, ?array $metrics, array $plans, array $smart, string $key): void
    {
        $minute = intdiv(time(), 60);
        $inventory = [];
        foreach ($rows as $row) {
            $inventory[$row['connection'].' / '.$row['queue']] = $row;
        }
        foreach ($smart as $connection => $queues) {
            foreach ($queues as $queue) {
                $plan = ['connection' => $connection, 'queue' => [$queue]];
                if (config('conductor.elastic_workers', false)) {
                    $plan['maxProcesses'] = config('conductor.process_preview', [])["$connection / $queue"][1] ?? null;
                }
                $plans['smart-worker'][] = $plan;
            }
        }
        $cache = cache()->store('redis');
        foreach ($fleet['pools'] as $role => &$pool) {
            $pods = array_filter($fleet['instances'], static fn ($i) => $i['role'] === $role);
            $historyKey = "$key:scale:v1:$role";
            $history = $cache->get($historyKey, []);
            $sample = $this->sample($pods, $plans[$role] ?? [], $inventory, $metrics, $minute);
            if ($fleet['containers'] === null) {
                $sample['block'] = '容器身份不完整';
            }
            $pool['elastic'] = $role === 'smart-worker' && config('conductor.elastic_workers', false);
            $pool += $this->recommend($pool, $sample, $history, $minute);
            // Expose demand even when a recent hold short-circuited the recommendation.
            if ($role === 'smart-worker') {
                $trend = [];
                $window = $pool['elastic'] ? 15 : self::WINDOW;
                for ($t = $minute - $window + 1; $t <= $minute; ++$t) {
                    $point = $history[$t % self::WINDOW] ?? [];
                    $trend[$t] = ($point['minute'] ?? null) === $t && empty($point['block'])
                        ? [$point['need'], $point['peak'] ?? ''] : null;
                }
                $fleet['demand_trend'] = $trend;
            }
            $cache->put($historyKey, $history, 7200);
        }
    }

    /** Model shared Supervisor capacity once. For cross-pool queues charge the full load to each pool. */
    public function sample(array $pods, array $plans, array $rows, ?array $metrics, int $minute): array
    {
        $result = ['identity' => sha1(json_encode(array_keys($pods))), 'need' => 0, 'block' => null, 'peak' => ''];
        if (!$pods || !$plans || ($metrics['end'] ?? null) !== $minute || !empty($metrics['overflow'])
            || !empty($metrics['combined']) || !empty($metrics['missing'])) {
            return ['block' => '采样不完整'] + $result;
        }
        $samples = 0;
        foreach ($plans as $plan) {
            $demand = 0;
            foreach ($plan['queue'] as $queue) {
                $label = $plan['connection'].' / '.$queue;
                $row = $rows[$label] ?? [];
                $stats = $metrics['groups']['queues'][$label] ?? [];
                $counts = array_map(static fn ($pod) => $pod['queues'][$label] ?? 0, $pods);
                if (min($counts) < 1 || ($row['data_status'] ?? null) !== 'ok' || !isset($row['reserved_count'])) {
                    return ['block' => "$queue 心跳或快照不完整"] + $result;
                }
                if (!empty($row['ordered_failed'])) {
                    $result['ordered_failed'] = true;
                    $result['hold'] ??= "$queue 顺序任务失败阻塞";
                }
                // Only discount a fresh burst on a dedicated queue. Keep it in demand below.
                $fresh = count($plan['queue']) === 1 && $row['ready_count'] > 0
                    && $row['ready_count'] <= array_sum($counts) - $row['reserved_count']
                    && ($row['head_blocked_ms'] ?? null) === 0 && ($row['head_wait_ms'] ?? INF) <= 5000
                    && ($stats['queue_wait_ms']['n'] ?? 0) >= 15 && ($stats['queue_wait_ms'][99] ?? INF) <= 5000;
                if ($row['expired_reserved_count'] || ($row['ready_count'] && !$fresh) || $row['due_delayed_count']
                    || !empty($stats['failed']) || !empty($stats['released'])) {
                    // Older collectors read hold as a string during a rolling upgrade.
                    $result['hold'] ??= "$queue 暂缓缩容";
                    $result['causes'][$label] = [
                        'ready' => $row['ready_count'], 'due' => $row['due_delayed_count'],
                        'expired' => $row['expired_reserved_count'], 'failed' => $stats['failed'] ?? 0,
                        'released' => $stats['released'] ?? 0, 'reasons' => $stats['release_reason'] ?? [],
                    ];
                }
                $n = $stats['runtime_ms']['n'] ?? 0;
                $samples += $n;
                $arrivals = max($stats['in'] ?? 0, $stats['started'] ?? 0);
                $duration = $stats['runtime_ms'][90] ?? 0;
                if ($arrivals && !isset($stats['runtime_ms'][90])) {
                    return ['block' => "$queue 缺少耗时样本"] + $result;
                }
                $perMinute = $arrivals / 15 + ($row['ready_count'] + $row['due_delayed_count']) / 10;
                $demand += max($row['reserved_count'] / 0.75, $perMinute * $duration / 45000);
            }
            $capacity = $plan['maxProcesses'] ?? min($counts);
            $need = (int) ceil($demand / max(1, $capacity));
            if ($need > $result['need']) {
                $result['need'] = $need;
                $result['peak'] = implode(', ', $plan['queue']);
            }
        }
        $result['samples'] = $samples;
        if (!empty($result['causes'])) {
            foreach ($metrics['groups']['jobs'] ?? [] as $name => $counts) {
                $parts = explode(' / ', $name, 3);
                if (count($parts) !== 3 || (empty($counts['failed']) && empty($counts['released']))) {
                    continue;
                }
                $label = $parts[0].' / '.$parts[1];
                if (isset($result['causes'][$label])) {
                    $result['causes'][$label]['jobs'][$parts[2]] = [
                        'failed' => $counts['failed'] ?? 0, 'released' => $counts['released'] ?? 0,
                    ];
                }
            }
            foreach ($result['causes'] as &$issue) {
                if (!empty($issue['jobs'])) {
                    uasort($issue['jobs'], static fn ($a, $b) => array_sum($b) <=> array_sum($a));
                    $issue['jobs'] = array_slice($issue['jobs'], 0, 3, true);
                }
            }
            unset($issue);
        }
        return $result;
    }

    private function recovery(int $stable, int $required): array
    {
        return ['recovery' => compact('stable', 'required')];
    }

    /** Never sum queue savings. An increase takes priority over a reduction. */
    public function recommend(array $pool, array $sample, array &$history, int $minute): array
    {
        $history[$minute % self::WINDOW] = ['minute' => $minute] + $sample;
        // Only the last five samples can veto a reduction. Keep the 60-minute demand history compact.
        $expired = ($minute + self::WINDOW - 5) % self::WINDOW;
        unset($history[$expired]['hold'], $history[$expired]['causes']);
        $pods = $pool['pods'];
        $extra = $pool['extra'] ?? 0;
        if ($extra > 0) {
            return ['target' => $pods + $extra, 'reason' => '按最大队列缺口扩容'];
        }
        $hold = ['target' => $pods];
        if (!$pods) {
            return ['target' => null, 'reason' => '没有可见 Pod'];
        }
        if ($pods <= 2) {
            return $hold + ['reason' => '至少保留 2 个 Pod'];
        }
        if ($pool['processes'] > 0) {
            return $hold + ['reason' => '先增加 Pod 内进程'];
        }
        // Separate recent stability from demand. Keep known peaks across rollouts and gaps.
        $peak = $sample;
        $valid = 0;
        $stable = 0;
        $low = ($sample['samples'] ?? 0) < 30;
        $elastic = !empty($pool['elastic']);
        $window = $elastic ? 15 : self::WINDOW;
        $required = $elastic ? ($low ? 10 : 5) : ($low ? 30 : 15);
        for ($i = 0; $i < $window; ++$i) {
            $point = $history[($minute - $i) % self::WINDOW] ?? [];
            $present = ($point['minute'] ?? null) === $minute - $i;
            if ($present && $i < $required && $point['block']) {
                return ['target' => null, 'reason' => $point['block']."（{$i} 分钟前）"]
                    + $this->recovery($stable, $required);
            }
            if (!$present || $point['block']) {
                continue;
            }
            ++$valid;
            if ($stable === $i && $point['identity'] === $sample['identity']) {
                ++$stable;
            }
            // A cleared ready/due queue should not block the entire fleet for five minutes.
            // Keep the full veto for failures, retries, expired leases and ordered failures.
            $transient = $elastic && !empty($point['causes']) && empty($point['ordered_failed']);
            foreach ($point['causes'] ?? [] as $issue) {
                if (!empty($issue['failed']) || !empty($issue['released']) || !empty($issue['expired'])) {
                    $transient = false;
                }
            }
            $holdMinutes = $transient ? 1 : 5;
            if ($i < $holdMinutes && isset($point['hold'])) {
                $when = $i ? date('H:i', $point['minute'] * 60)." 采样（{$i} 分钟前）" : '本次采样';
                if (empty($point['causes'])) {
                    return $hold + ['reason' => $when.' · '.$point['hold']];
                }
                return $hold + ['reason' => $when.' · 暂缓缩容', 'hold' => $point['causes'], 'hold_minute' => $point['minute'], 'hold_minutes' => $holdMinutes];
            }
            if ($point['need'] > $peak['need']) {
                $peak = $point;
            }
        }
        $basis = $low ? '低流量 · ' : '';
        if ($stable < $required) {
            return ['target' => null, 'reason' => $basis.'已观测峰值需 '.$peak['need'].' Pod']
                + $this->recovery($stable, $required);
        }
        $reason = $basis.($peak['peak'] ?: '无占用')." · 近 $window 分钟有效 $valid 次，峰值需 ".$peak['need'].' Pod';
        if ($peak['need'] >= $pods) {
            return $hold + ['reason' => $reason];
        }
        return ['target' => $pods - 1, 'reason' => $reason];
    }
}
