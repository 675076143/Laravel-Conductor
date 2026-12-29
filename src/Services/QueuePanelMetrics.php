<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Support\Facades\Redis;

final class QueuePanelMetrics
{
    public const WINDOWS = [5, 15, 30, 60];
    private const EVENTS = [
        'io_sample' => 'io_sample',
        'queue_job_enqueued' => 'in', 'queue_job_started' => 'started',
        'queue_job_finished' => 'done', 'queue_job_failed' => 'failed', 'queue_job_released' => 'released',
    ];
    private const EMPTY = ['in' => 0, 'started' => 0, 'done' => 0, 'failed' => 0, 'released' => 0];
    private static int $retryAt = 0;

    private function key(int $minute): string
    {
        return config('conductor.panel_prefix', 'conductor:panel').':v2:' . config('conductor.scope') . ':' . $minute;
    }

    /** One atomic update per event. Cap dimensions and mark truncated minutes explicitly. */
    public function record(string $event, array $fields): void
    {
        $type = self::EVENTS[$event] ?? null;
        if (!$type || ($fields['mode'] ?? null) !== 'async' || time() < self::$retryAt) {
            return;
        }
        try {
            $name = $fields['job_name'] ?? '';
            // Keep class names only. Custom display names can contain user data or unique IDs.
            $job = is_string($name) && strlen($name) <= 180 && preg_match('/^[a-zA-Z_][a-zA-Z0-9_\\\\]*$/D', $name)
                ? $name : '(其他)';
            if (is_string($fields['command'] ?? null)) {
                $command = preg_split('/\s+/', trim($fields['command']), 2)[0];
                if (preg_match('/^[a-zA-Z][a-zA-Z0-9_:.-]{0,119}$/D', $command)) {
                    $job = 'ArtisanCommandJob · ' . $command;
                }
            }
            $queue = $fields['queue'] ?? '';
            if (!is_string($queue) || !preg_match('/^[a-zA-Z0-9_.:{}-]{1,128}$/D', $queue)) {
                $queue = '(其他)';
            }
            $connection = $fields['connection'] ?? '';
            if (!is_string($connection) || !preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $connection)) {
                return;
            }
            $prefix = $connection . '|' . $queue . '|' . $job . '|';
            $keys = [$prefix . $type];
            if ($type === 'io_sample') {
                $sample = $fields['sample'] ?? '';
                if (!preg_match('/^(scheduled|empty|mismatch|budget|cpu_missing|memory_missing|cpu_pressure|memory_pressure|limit|reservation|driver),[0-9]{1,2},[0-9]{1,2},[0-9]{1,2}$/D', $sample)) {
                    return;
                }
                $keys = [$prefix.'io_sample:'.$sample];
            }
            if ($type === 'in' && in_array($fields['smart_route'] ?? null, ['auto', 'explicit'], true)) {
                $keys[] = $prefix.'smart_route:'.$fields['smart_route'];
            }
            if ($type === 'released' && in_array($fields['reason'] ?? null, ['explicit_release', 'exception_retry'], true)) {
                $keys[] = $prefix.'release_reason:'.$fields['reason'];
            }
            $ready = $fields['ready_at_ms'] ?? null;
            $start = $fields['started_at_ms'] ?? null;
            $end = $fields['event_at_ms'] ?? null;
            $fields['ready_to_done_ms'] = is_int($ready) && is_int($start) && is_int($end)
                && $ready > 0 && $ready <= $start && $start <= $end ? $end - $ready : null;
            $metrics = match ($type) {
                'done' => ['runtime_ms', 'end_to_end_ms', 'ready_to_done_ms'], 'started' => ['queue_wait_ms'], default => [],
            };
            foreach ($metrics as $metric) {
                $ms = $fields[$metric] ?? null;
                if (!is_int($ms) || $ms < 0) {
                    continue;
                }
                // Mergeable histogram. Small values stay exact, larger buckets round up by < 5%.
                $bound = $ms <= 20 ? $ms : (int) floor(1.05 ** ceil(log($ms, 1.05)));
                $keys[] = $prefix . $metric . ':' . $bound;
            }
            $minuteKey = $this->key(intdiv($fields['event_at_ms'], 60000));
            $memoryField = $sample = '';
            $pod = $fields['worker_pod_name'] ?? '';
            $container = config('conductor.container_name') ?: '';
            $net = $fields['memory_growth_mb'] ?? null;
            if (in_array($type, ['done', 'failed', 'released'], true) && is_numeric($net)
                && preg_match('/^[a-zA-Z0-9_.-]{1,253}$/D', $pod)
                && preg_match('/^[a-zA-Z0-9_.-]{0,128}$/D', $container)) {
                $peak = $fields['job_peak_growth_mb'] ?? null;
                // Older PHP can only provide a lower bound from the process high-water mark.
                $growth = $peak ?? max(0, $net, $fields['peak_growth_mb'] ?? 0);
                $memoryField = "$pod/$container|$connection|$queue|$job";
                $sample = implode('|', [$growth, $net, (int) ($fields['worker_pid'] ?? 0),
                    intdiv($fields['event_at_ms'], 1000), (int) ($peak !== null), $type]);
            }
            Redis::connection(config('conductor.metrics_connection'))->eval(<<<'LUA'
if ARGV[1] ~= '' then
    local old = redis.call('HGET', KEYS[2], ARGV[1])
    local function score(value) return tonumber(string.match(value, '^[^|]+')) end
    if not old and redis.call('HLEN', KEYS[2]) >= 2000 then
        redis.call('HSET', KEYS[2], 'overflow', 1)
    elseif not old or score(ARGV[2]) > score(old) then
        redis.call('HSET', KEYS[2], ARGV[1], ARGV[2])
        if not old then redis.call('EXPIRE', KEYS[2], 3900) end
    end
end
local size = redis.call('HLEN', KEYS[1])
if size >= 6000 then
    redis.call('HINCRBY', KEYS[1], 'overflow', 1)
    return 0
end
for i = 3, #ARGV do redis.call('HINCRBY', KEYS[1], ARGV[i], 1) end
if size == 0 then redis.call('EXPIRE', KEYS[1], 3900) end
return 1
LUA, 2, $minuteKey, $minuteKey . ':memory', $memoryField, $sample, ...$keys);
        } catch (\Throwable) {
            // Never retry on the job path when the observation store is unavailable.
            self::$retryAt = time() + 30;
        }
    }

    /** Read only closed minutes. Merge histogram counts across pods before taking quantiles. */
    public function report(int $now): array
    {
        return $this->reports($now, [15])->current();
    }

    /** Visit each closed bucket once, newest first. Finalize percentiles only on copies. */
    public function reports(int $now, array $windows = self::WINDOWS): \Generator
    {
        $end = intdiv($now, 60);
        $leaders = [];
        $partial = false;
        $missing = 0;
        $groups = $trend = $routes = $coroutines = [];
        $overflow = 0;
        $combined = false;
        $redis = Redis::connection(config('conductor.metrics_connection'));
        for ($age = 1; $age <= max($windows); ++$age) {
            $minute = $end - $age;
            $trend[$minute] = self::EMPTY;
            $data = $redis->hgetall($this->key($minute));
            if (!is_array($data)) {
                throw new \RuntimeException('Queue metrics unavailable');
            }
            if (!$data) {
                ++$missing;
            }
            $overflow += (int) ($data['overflow'] ?? 0);
            unset($data['overflow']);
            foreach ($data as $field => $count) {
                [$connection, $queue, $job, $column] = explode('|', $field, 4);
                $scope = "$connection / $queue";
                // Bound the report size even when queue or job names vary with each message.
                if (!isset($groups['queues'][$scope]) && count($groups['queues'] ?? []) >= 200) {
                    $scope = '(其余队列)';
                    $combined = true;
                }
                $labelJob = "$scope / $job";
                if (!isset($groups['jobs'][$labelJob]) && count($groups['jobs'] ?? []) >= 500) {
                    $labelJob = '(其余 Job)';
                    $combined = true;
                }
                $dimension = explode(':', $column, 2);
                if ($dimension[0] === 'io_sample') {
                    self::mergeSample($coroutines, $job, $dimension[1], (int) $count);
                    continue;
                }
                if ($dimension[0] === 'smart_route') {
                    if ($scope !== '(其余队列)' && $labelJob !== '(其余 Job)') {
                        $routes[$job][$scope] ??= ['auto' => 0, 'explicit' => 0];
                        $routes[$job][$scope][$dimension[1]] += (int) $count;
                        $routes[$job][$scope]['minute'] ??= $minute;
                    }
                    continue;
                }
                foreach (['all' => '全部', 'queues' => $scope, 'jobs' => $labelJob] as $level => $label) {
                    $groups[$level][$label] ??= self::EMPTY;
                    if (isset($dimension[1])) {
                        [$metric, $bound] = $dimension;
                        $groups[$level][$label][$metric][$bound] = ($groups[$level][$label][$metric][$bound] ?? 0) + $count;
                    } else {
                        $groups[$level][$label][$column] += (int) $count;
                    }
                }
                if (!isset($dimension[1])) {
                    $trend[$minute][$column] += (int) $count;
                }
            }
            if ($leaders !== null) {
                try {
                    $this->mergeMemory($minute, $leaders, $partial);
                } catch (\Throwable) {
                    $leaders = null;
                }
            }
            if (in_array($age, $windows, true)) {
                yield $age => compact('coroutines', 'routes', 'overflow', 'combined', 'end', 'missing') + [
                    'tail' => self::tail($groups),
                    'groups' => self::summarize($groups),
                    'trend' => array_reverse($trend, true),
                    'memory' => $leaders === null ? null : compact('leaders', 'partial'),
                ];
            }
        }
    }

    private static function mergeSample(array &$rows, string $job, string $sample, int $count): void
    {
        if (!isset($rows[$job]) && count($rows) >= 100) {
            $job = '(其他)';
        }
        [$reason, $size, $peak, $slots] = explode(',', $sample);
        $rows[$job] ??= ['scheduled' => 0, 'serial' => 0, 'batches' => 0, 'parallel' => 0,
            'slots' => 0, 'peak' => 0, 'reasons' => []];
        $row = &$rows[$job];
        $row['slots'] += $slots * $count;
        if ($reason === 'scheduled') {
            $row['scheduled'] += $size * $count;
            $row['batches'] += $count;
            $row['parallel'] += $peak > 1 ? $count : 0;
            $row['peak'] = max($row['peak'], (int) $peak);
        } else {
            $row['serial'] += $count;
            $row['reasons'][$reason] = ($row['reasons'][$reason] ?? 0) + $count;
        }
    }

    private static function tail(array $groups): array
    {
        $threshold = self::percentiles($groups['all']['全部']['end_to_end_ms'] ?? [])[99] ?? null;
        $hits = $boundary = [];
        if ($threshold !== null) {
            foreach ($groups['jobs'] as $name => $row) {
                foreach ($row['end_to_end_ms'] ?? [] as $bound => $count) {
                    if ($bound >= $threshold) {
                        $hits[$name] = ($hits[$name] ?? 0) + $count;
                    }
                    if ($bound === $threshold) {
                        $boundary[$name] = $count;
                    }
                }
            }
        }
        arsort($hits);
        arsort($boundary);
        return ['total' => array_sum($hits), 'boundary' => $boundary, 'top' => array_slice($hits, 0, 5, true)];
    }

    private static function summarize(array $groups): array
    {
        foreach ($groups as &$rows) {
            foreach ($rows as &$row) {
                foreach (['runtime_ms', 'queue_wait_ms', 'end_to_end_ms', 'ready_to_done_ms'] as $metric) {
                    $row[$metric] = self::percentiles($row[$metric] ?? []);
                }
            }
            unset($row);
            uasort($rows, static fn ($a, $b) => $b['started'] <=> $a['started']);
        }
        return $groups;
    }

    private function mergeMemory(int $minute, array &$leaders, bool &$partial): void
    {
        $redis = Redis::connection(config('conductor.metrics_connection'));
        $data = $redis->hgetall($this->key($minute) . ':memory');
        if (!is_array($data)) {
            throw new \RuntimeException('Queue memory metrics unavailable');
        }
        $partial = $partial || isset($data['overflow']);
        unset($data['overflow']);
        foreach ($data as $key => $value) {
            [$instance, $connection, $queue, $job] = explode('|', $key, 4);
            [$peak, $net, $pid, $time, $exact, $type] = explode('|', $value);
            foreach (['all', $instance] as $scope) {
                if (!isset($leaders[$scope]) && count($leaders) >= 201) {
                    $partial = true;
                    continue;
                }
                if ($peak <= ($leaders[$scope][$job]['peak'] ?? -1)) {
                    continue;
                }
                $leaders[$scope][$job] = compact('instance', 'connection', 'queue', 'job', 'peak',
                    'net', 'pid', 'time', 'exact', 'type');
                uasort($leaders[$scope], static fn ($a, $b) => $b['peak'] <=> $a['peak']);
                if (count($leaders[$scope]) > 5) {
                    array_pop($leaders[$scope]);
                }
            }
        }
    }

    private static function percentiles(array $bins): array
    {
        ksort($bins, SORT_NUMERIC);
        $total = array_sum($bins);
        $result = ['n' => $total];
        $seen = 0;
        foreach ($bins as $bound => $count) {
            $seen += $count;
            foreach ([90, 95, 99] as $p) {
                if ($seen * 100 >= $total * $p) {
                    $result[$p] ??= $bound;
                }
            }
        }
        return $result;
    }
}
