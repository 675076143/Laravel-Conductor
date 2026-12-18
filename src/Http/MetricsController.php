<?php

namespace Robin6750\LaravelConductor\Http;

use Robin6750\LaravelConductor\Services\QueueBacklog;
use Robin6750\LaravelConductor\Conductor;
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
        $snapshot = cache()->store('redis')->get(config('conductor.panel_prefix').':v1');
        $time = $snapshot['time'] ?? null;
        $now = time();
        if (!is_int($time) || $time > $now || $now - $time > 90) {
            throw new \RuntimeException('Missing or stale queue snapshot');
        }

        $rows = [];
        foreach ($snapshot['rows'] ?? [] as $row) {
            if ($row['connection'] === 'redis') {
                $rows[$row['queue']] = $row;
            }
        }
        $app = self::escape(config('app.name'));
        $env = self::escape(config('app.env'));
        $host = self::escape($snapshot['collector'] ?? '');
        $labels = 'app_name="'.$app.'",app_env="'.$env.'"';
        $lines = ['# HELP conductor_queue_length '.self::$helpDesc, '# TYPE conductor_queue_length gauge'];
        foreach (Conductor::SMART_QUEUES as $name) {
            $row = $rows[$name] ?? [];
            if (($row['data_status'] ?? null) !== 'ok' || !isset($row['ready_count'], $row['due_delayed_count'])) {
                throw new \RuntimeException('Incomplete Conductor snapshot');
            }
            $lines[] = 'conductor_queue_length{queue_name="'.$name.'",'.$labels.',hostname="'.$host.'"} '.QueueBacklog::pending($row);
        }

        $lines[] = '# HELP conductor_queue_snapshot_timestamp_seconds Unix time of the queue observation';
        $lines[] = '# TYPE conductor_queue_snapshot_timestamp_seconds gauge';
        $lines[] = 'conductor_queue_snapshot_timestamp_seconds{'.$labels.'} '.$time;
        $lines[] = '# HELP conductor_queue_recommended_pods Absolute target from the panel, omitted when unknown';
        $lines[] = '# TYPE conductor_queue_recommended_pods gauge';
        foreach (array_keys($snapshot['fleet']['pools'] ?? []) as $role) {
            $target = $snapshot['fleet']['pools'][$role]['target'] ?? null;
            if (is_int($target) && $target > 0) {
                $lines[] = 'conductor_queue_recommended_pods{pool="'.self::escape($role).'",'.$labels.'} '.$target;
            }
        }

        return implode("\n", $lines)."\n";
    }

    private static function escape(string $value): string
    {
        return strtr($value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\n']);
    }
}
