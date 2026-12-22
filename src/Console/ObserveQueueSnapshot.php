<?php

namespace Robin6750\LaravelConductor\Console;

use Robin6750\LaravelConductor\Services\QueueCapacity;
use Robin6750\LaravelConductor\Services\QueuePodRecommendations;
use Robin6750\LaravelConductor\Services\QueueSnapshotCollector;
use Robin6750\LaravelConductor\Services\QueuePanelMetrics;
use Illuminate\Console\Command;

class ObserveQueueSnapshot extends Command
{
    protected $signature = 'conductor:snapshot {--json : 输出完整的结构化采集结果}';
    protected $description = 'Collect Redis queue state and refresh the Conductor dashboard';

    public function handle(QueueSnapshotCollector $collector): int
    {
        $result = $collector->collect();
        $sampleAt = time();
        $metrics = $fleet = null;
        if (config('conductor.panel_metrics')) {
            try {
                foreach (app(QueuePanelMetrics::class)->reports(time()) as $minutes => $report) {
                    if ($minutes === 15) {
                        $metrics = $report;
                    } else {
                        try {
                            cache()->store("redis")->put(config('conductor.panel_prefix').":v1:{$report['end']}:$minutes", $report, 180);
                        } catch (\Throwable) {
                            // A missing optional window must not interrupt the default report.
                        }
                    }
                }
            } catch (\Throwable) {
                // Keep the independent inventory available if histogram collection fails.
            }
        }
        if (config('conductor.panel_metrics')) {
            try {
                $fleet = app(\Robin6750\LaravelConductor\Services\QueueFleet::class)->snapshot($result['snapshots'], QueueCapacity::scalingMetrics($metrics));
            } catch (\Throwable) {
                // No heartbeat data is distinct from zero consumers.
            }
        }
        try {
            // 面板只读取定时采样，不在 HTTP 请求里扫描队列或暴露任务内容。
            $columns = array_flip(['connection', 'queue', 'ready_count', 'ordered_waiting', 'ordered_failed', 'delayed_count', 'due_delayed_count',
                'reserved_count', 'expired_reserved_count', 'head_blocked_ms', 'head_wait_ms', 'oldest_due_delay_ms', 'data_status']);
            $store = cache()->store('redis');
            try {
                $previous = $store->get(config('conductor.panel_prefix').':v1') ?? [];
            } catch (\Throwable) {
                $previous = [];
            }
            $snapshot = [
                'backlog' => \Robin6750\LaravelConductor\Services\QueueBacklog::sample($result['snapshots'], $sampleAt, $previous['backlog'] ?? []),
                'collector' => config('conductor.pod_name'),
                'time' => $sampleAt, 'metrics' => $metrics, 'fleet' => $fleet ? QueuePodRecommendations::guardRollout($fleet) : null,
                'rows' => array_map(static fn (array $row) => array_intersect_key($row, $columns), $result['snapshots']),
            ];
            $history = $previous['last_targets'] ?? QueueCapacity::history($previous, [], $sampleAt);
            $snapshot['last_targets'] = QueueCapacity::history($snapshot, $history, $sampleAt);
            $store->put(config('conductor.panel_prefix').':v1', $snapshot, 180);
            QueuePodRecommendations::remember($store, $snapshot);
        } catch (\Throwable) {
            if (!$this->option('json')) {
                $this->warn('Queue panel cache unavailable');
            }
            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Connection', 'Queue', 'Ready', 'Ordered waiting', 'Failed heads', 'Due delayed', 'Reserved', 'Head observed ms', 'Status'],
                array_map(static fn (array $s) => [$s['connection'], $s['queue'], $s['ready_count'] ?? '?',
                    $s['ordered_waiting'] ?? '?', $s['ordered_failed'] ?? '?', $s['due_delayed_count'] ?? '?', $s['reserved_count'] ?? '?', $s['head_blocked_ms'] ?? '?', $s['data_status']],
                    $result['snapshots']));
        }

        return $result['observer']['data_status'] === 'ok' ? self::SUCCESS : self::FAILURE;
    }
}
