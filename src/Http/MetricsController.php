<?php

namespace Robin6750\LaravelConductor\Http;

use Robin6750\LaravelConductor\Services\QueueBacklog;
use Robin6750\LaravelConductor\Services\QueueCapacity;
use Robin6750\LaravelConductor\Services\QueuePodRecommendations;
use Illuminate\Http\Response;

final class MetricsController
{
    public static string $key = 'conductor_queue_length';
    public static string $helpDesc = 'Ready jobs plus due delayed jobs in Conductor';
    public static string $type = 'gauge';

    public function __invoke(): Response
    {
        try {
            $body = $this->getMetrics();
        } catch (\Throwable) {
            // Missing observations must not become a scale-down signal.
            return response("Queue snapshot unavailable\n", 503, ['Cache-Control' => 'no-store']);
        }

        return response($body, 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function getMetrics(): string
    {
        $store = cache()->store('redis');
        $snapshot = $store->get(config('conductor.panel_prefix').':v1') ?? [];
        $now = time();
        $rows = QueuePodRecommendations::validRows($snapshot, $now);
        $targets = QueueCapacity::resolve($store, $rows ? $snapshot : [], $now);
        if (!$rows && !$targets) {
            throw new \RuntimeException('No valid observation or recommendation');
        }
        $app = self::escape(config('app.name'));
        $env = self::escape(config('app.env'));
        $host = self::escape($snapshot['collector'] ?? '');
        $labels = 'app_name="'.$app.'",app_env="'.$env.'"';
        $lines = [];
        if ($rows) {
            $lines[] = '# HELP conductor_queue_length '.self::$helpDesc;
            $lines[] = '# TYPE conductor_queue_length gauge';
            foreach ($rows as $name => $row) {
                if (in_array($name, \Robin6750\LaravelConductor\Conductor::SMART_QUEUES, true)) {
                    $lines[] = 'conductor_queue_length{queue_name="'.self::escape($name).'",'.$labels.',hostname="'.$host.'"} '.QueueBacklog::pending($row);
                }
            }
            $lines[] = '# HELP conductor_queue_pending_jobs Ready, delayed and reserved jobs';
            $lines[] = '# TYPE conductor_queue_pending_jobs gauge';
            foreach ($rows as $name => $row) {
                if (in_array($name, \Robin6750\LaravelConductor\Conductor::SMART_QUEUES, true)
                    && isset($row['delayed_count'], $row['reserved_count'])) {
                    $count = $row['ready_count'] + $row['delayed_count'] + $row['reserved_count'];
                    $lines[] = 'conductor_queue_pending_jobs{queue_name="'.self::escape($name).'",'.$labels.'} '.$count;
                }
            }
            $lines[] = '# HELP conductor_queue_snapshot_timestamp_seconds Unix time of the queue observation';
            $lines[] = '# TYPE conductor_queue_snapshot_timestamp_seconds gauge';
            $lines[] = 'conductor_queue_snapshot_timestamp_seconds{'.$labels.'} '.$snapshot['time'];
        }
        $lines[] = '# HELP conductor_queue_recommended_pods Absolute target from the panel, omitted when unknown';
        $lines[] = '# TYPE conductor_queue_recommended_pods gauge';
        foreach ($targets as $role => $point) {
            $target = $point['target'];
            if (is_int($target) && $target > 0) {
                $lines[] = 'conductor_queue_recommended_pods{pool="'.self::escape($role).'",'.$labels.'} '.$target;
            }
        }

        $lines[] = '# HELP conductor_queue_recommendation_timestamp_seconds Unix time of the effective recommendation';
        $lines[] = '# TYPE conductor_queue_recommendation_timestamp_seconds gauge';
        foreach ($targets as $role => $point) {
            if (isset($point['time'])) {
                $lines[] = 'conductor_queue_recommendation_timestamp_seconds{pool="'.self::escape($role).'",'.$labels.'} '.$point['time'];
            }
        }

        return implode("\n", $lines)."\n";
    }

    private static function escape(string $value): string
    {
        return strtr($value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\n']);
    }
}
