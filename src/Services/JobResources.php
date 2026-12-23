<?php

namespace Robin6750\LaravelConductor\Services;

/** Inclusive process CPU and signed PHP heap change. Never reset the process peak. */
final class JobResources
{
    private static array $nextSample = [];

    private static function cpu(): ?int
    {
        if (!function_exists('getrusage') || !($r = getrusage())) {
            return null;
        }
        return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000000
            + $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'];
    }

    private static function key(string $name): string
    {
        return config('conductor.panel_prefix').':resource:v1:'.hash('sha256', $name);
    }

    public static function start(): ?array
    {
        try {
            // Concurrent jobs share process counters, so per-job attribution would be misleading.
            if (extension_loaded('swoole') && \Swoole\Coroutine::getCid() >= 0) {
                return null;
            }
            if (config('conductor.resource_profiles', false) && ($cpu = self::cpu()) !== null) {
                return [hrtime(true), $cpu, memory_get_usage()];
            }
        } catch (\Throwable) {
        }
        return null;
    }

    public static function finish(?array $start, string $name): void
    {
        if (!$start) {
            return;
        }
        try {
            $delta = memory_get_usage() - $start[2];
            $elapsed = (hrtime(true) - $start[0]) / 1e6;
            $end = self::cpu();
            if ($end === null || $end < $start[1]) {
                return;
            }
            $cpu = ($end - $start[1]) / 1000;
            $sample = [
                'time' => time(), 'cpu_ms' => round($cpu, 2),
                'other_ms' => round(max(0, $elapsed - $cpu), 2), 'heap_bytes' => $delta,
            ];
            // Bound both local state and Redis traffic during large batches.
            $key = self::key($name);
            if ((self::$nextSample[$key] ?? 0) > $sample['time']) {
                return;
            }
            if (count(self::$nextSample) >= 512) {
                self::$nextSample = [];
            }
            self::$nextSample[$key] = $sample['time'] + 60;
            cache()->store('redis')->put($key, $sample, 3600);
        } catch (\Throwable) {
            // Telemetry must never replay a completed job.
        }
    }

    public static function recent(array $names): array
    {
        if (!$names || !config('conductor.resource_profiles', false)) {
            return [];
        }
        try {
            $keys = array_map([self::class, 'key'], $names);
            $samples = cache()->store('redis')->many($keys);
            $result = [];
            foreach ($names as $i => $name) {
                if (is_array($samples[$keys[$i]] ?? null)) {
                    $result[$name] = $samples[$keys[$i]];
                }
            }
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }
}
