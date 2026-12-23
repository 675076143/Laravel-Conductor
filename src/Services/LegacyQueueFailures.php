<?php

namespace Robin6750\LaravelConductor\Services;

use Robin6750\LaravelConductor\Conductor;
use Illuminate\Contracts\Queue\Factory;

use Illuminate\Redis\RedisManager;
use Illuminate\Support\Str;

/** Read Horizon 5.x records in place until the last rolling-deployment failure expires. */
class LegacyQueueFailures
{
    private $redis;

    public function __construct(private Factory $queues)
    {
        $config = config('database.redis');
        $prefix = config('conductor.legacy_failure_prefix');
        if (!is_string($prefix) || $prefix === '') {
            throw new \LogicException('Legacy history is disabled.');
        }
        $config['options']['prefix'] = $prefix;
        $connection = config('queue.connections.redis.connection', 'default');
        $config['default'] = $config[$connection];
        $config['default']['persistent'] = false;
        $config['default']['timeout'] = $config['default']['read_timeout'] = 2;
        $this->redis = (new RedisManager(app(), 'phpredis', $config))->connection('default');
    }

    private function cutoff(): int
    {
        return config('conductor.failed_minutes', 10080) * 60 - time();
    }

    public function getFailed(int $offset): array
    {
        $ids = $this->redis->zrangebyscore('failed_jobs', '-inf', $this->cutoff(), ['limit' => [$offset, 50]]);
        $ids = array_values(array_filter($ids, [Str::class, 'isUuid']));
        if (!$ids) {
            return [];
        }
        $records = $this->redis->pipeline(function ($pipe) use ($ids) {
            foreach ($ids as $id) {
                $pipe->hgetall($id);
            }
        });
        $jobs = [];
        foreach ($records as $index => $record) {
            if ($job = $this->validRecord($ids[$index], (object) $record)) {
                $jobs[] = $job;
            }
        }
        return $jobs;
    }

    public function totalFailed(): int
    {
        return $this->redis->zcount('failed_jobs', '-inf', $this->cutoff());
    }

    public function findFailed(string $id): ?object
    {
        if (!Str::isUuid($id)) {
            return null;
        }
        return $this->validRecord($id, (object) $this->redis->hgetall($id));
    }

    private function validRecord(string $id, object $job): ?object
    {
        return ($job->status ?? null) === 'failed' && ($job->id ?? null) === $id
            && !empty($job->payload) && ($job->failed_at ?? 0) >= -$this->cutoff() ? $job : null;
    }

    private function claim(string $id, string $next): bool
    {
        // A timeout after push is ambiguous. Keep the claim until the original hash expires.
        return (bool) $this->redis->eval(<<<'LUA'
local score = redis.call('zscore', KEYS[1], ARGV[1])
if not score or tonumber(score) > tonumber(ARGV[2]) then return 0 end
if redis.call('hget', KEYS[2], 'status') ~= 'failed' then return 0 end
local history = redis.call('hget', KEYS[2], 'retried_by')
if history and history ~= '' and history ~= '[]' then return 0 end
redis.call('hset', KEYS[2], 'retried_by', ARGV[3])
return 1
LUA, 2, 'failed_jobs', $id, $id, $this->cutoff(), self::history($next, '待核实'));
    }

    private function confirm(string $id, string $next): void
    {
        $this->redis->eval(<<<'LUA'
if redis.call('hget', KEYS[1], 'retried_by') == ARGV[1] then
    redis.call('hset', KEYS[1], 'retried_by', ARGV[2])
end
return 1
LUA, 1, $id, self::history($next, '待核实'), self::history($next, '已入队'));
    }

    private static function history(string $id, string $status): string
    {
        return json_encode([compact('id', 'status')], JSON_THROW_ON_ERROR);
    }

    private function destination(object $job, array $payload): ?string
    {
        if (($job->status ?? null) !== 'failed' || ($job->connection ?? '') !== 'redis' || ($payload['uuid'] ?? null) !== $job->id
            || (!empty($payload['retryUntil']) && $payload['retryUntil'] <= time())
            || !in_array($job->retried_by ?? '', ['', '[]'], true)) {
            return null;
        }
        $queue = $job->queue ?? '';
        $target = config('conductor.legacy_queue_map', [])[$queue] ?? $queue;
        if (isset($payload['ordered_key']) && $target !== $queue) {
            return null;
        }
        return in_array($target, Conductor::SMART_QUEUES, true) ? $target : null;
    }

    public function parameters(string $id): array
    {
        $job = $this->findFailed($id);
        return $job ? FailureParameters::inspect($job->payload, $id) : ['notice' => '失败记录已过期'];
    }

    public function recent(int $page): array
    {
        $rows = [];
        foreach ($this->getFailed((max(1, $page) - 1) * 50) as $job) {
            $payload = json_decode($job->payload, true) ?: [];
            $history = json_decode($job->retried_by ?? '[]', true) ?: [];
            $name = $payload['data']['commandName'] ?? $job->name ?? 'Job';
            preg_match('/^([a-zA-Z0-9_\\\\]+)/', $job->exception ?? '', $error);
            $command = $payload['queue_observation']['command'] ?? null;
            $short = is_string($command) && preg_match('/^[a-zA-Z][a-zA-Z0-9_:.-]{0,119}$/D', $command)
                ? $command : class_basename($name);
            $tags = array_filter((array) ($payload['tags'] ?? []), static fn ($tag) =>
                is_string($tag) && preg_match('/^[a-zA-Z0-9_:.\\\\-]{1,120}$/D', $tag));
            $rows[] = [
                'id' => $job->id, 'short' => $short, 'name' => $name, 'tags' => implode(', ', $tags),
                'connection' => $job->connection, 'queue' => $job->queue,
                'failed' => (int) $job->failed_at, 'attempts' => $payload['attempts'] ?? null,
                'runtime' => is_numeric($job->reserved_at ?? null) && $job->failed_at >= $job->reserved_at
                    ? round($job->failed_at - $job->reserved_at, 2) : null,
                'error' => $error[1] ?? '—', 'retry' => end($history) ?: null,
                'eligible' => $this->destination($job, $payload) !== null,
            ];
        }
        return ['rows' => $rows, 'more' => $this->totalFailed() > $page * 50];
    }

    public function retry(string $id): ?string
    {
        $job = $this->findFailed($id);
        if (!$job || !($queue = $this->destination($job, json_decode($job->payload, true) ?: []))) {
            return null;
        }
        $next = (string) Str::uuid();
        $defaults = config('conductor.legacy_retry_defaults', [])[$job->queue] ?? [];
        $raw = self::retryPayload($job->payload, $next, $defaults);
        if (!$this->claim($id, $next)) {
            return null;
        }
        $this->queues->connection('redis')->pushRaw($raw, $queue);
        $this->confirm($id, $next);
        return $next;
    }

    public static function retryPayload(string $raw, string $next, array $defaults = []): string
    {
        $payload = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        foreach (['maxTries', 'timeout'] as $field) {
            if (isset($defaults[$field])) {
                $payload->$field ??= $defaults[$field];
            }
        }
        $payload->retry_of = $payload->uuid;
        $payload->uuid = $payload->id = $next;
        $payload->attempts = 0;
        return json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
