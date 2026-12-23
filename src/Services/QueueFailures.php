<?php

namespace Robin6750\LaravelConductor\Services;

use Robin6750\LaravelConductor\Queue\ObservedRedisQueue;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Support\Str;

final class QueueFailures
{
    private function index(): string
    {
        return config('conductor.failure_prefix', 'conductor:failures');
    }

    public function __construct(private Factory $queues) {}

    private function driver(): ObservedRedisQueue
    {
        return $this->queues->connection('redis');
    }

    public static function retention(): int
    {
        return max(1, (int) config('conductor.failed_minutes', 10080)) * 60;
    }

    private function key(string $id): string
    {
        return $this->index().':'.$id;
    }

    /** Keep the replay payload separate from the metadata read by the dashboard. */
    public function capture(JobFailed $event): void
    {
        $job = $event->job;
        if (!$job instanceof RedisJob || $event->connectionName !== 'redis') {
            return;
        }
        $payload = $job->payload();
        $id = $payload['uuid'] ?? null;
        if (!$id || !Str::isUuid($id)) {
            return;
        }
        $name = $payload['data']['commandName'] ?? $payload['displayName'] ?? 'Job';
        $command = $payload['queue_observation']['command'] ?? '';
        $short = is_string($command) && preg_match('/^[a-zA-Z][a-zA-Z0-9_:.-]{0,119}$/D', $command)
            ? $command : class_basename($name);
        $runtime = QueueJobContext::metrics(spl_object_id($job))['runtime_ms'];
        $now = microtime(true);
        $row = [
            'id' => $id, 'name' => $name, 'short' => $short, 'queue' => $job->getQueue(),
            'connection' => 'redis', 'attempts' => $job->attempts(), 'failed' => (int) $now,
            'runtime' => $runtime === null ? null : round($runtime / 1000, 2),
            'error' => get_class($event->exception), 'until' => $payload['retryUntil'] ?? null,
        ];
        $ttl = self::retention();
        $this->driver()->getConnection()->eval(<<<'LUA'
if redis.call('exists', KEYS[2]) == 1 then return 0 end
redis.call('hset', KEYS[2], 'meta', ARGV[1], 'payload', ARGV[2])
redis.call('expire', KEYS[2], ARGV[3])
redis.call('zremrangebyscore', KEYS[1], '-inf', ARGV[4])
redis.call('zadd', KEYS[1], ARGV[5], ARGV[6])
redis.call('expire', KEYS[1], ARGV[3])
return 1
LUA, 2, $this->index(), $this->key($id), json_encode($row, JSON_THROW_ON_ERROR),
            $job->getRawBody(), $ttl, $now - $ttl, $now, $id);
    }

    public function recent(int $page): array
    {
        $redis = $this->driver()->getConnection();
        $ids = $redis->zrevrangebyscore($this->index(), '+inf', '('.(microtime(true) - self::retention()),
            ['limit' => [(max(1, $page) - 1) * 50, 51]]);
        if (!$ids) {
            return ['rows' => [], 'more' => false];
        }
        $records = $redis->pipeline(function ($pipe) use ($ids) {
            foreach (array_slice($ids, 0, 50) as $id) {
                $pipe->hmget($this->key($id), ['meta', 'retry', 'status']);
            }
        });
        $rows = [];
        foreach ($records as $record) {
            if (empty($record['meta'])) {
                continue;
            }
            $row = json_decode($record['meta'], true, 512, JSON_THROW_ON_ERROR);
            $retry = $record['retry'];
            $row['retry'] = $retry ? ['id' => $retry, 'status' => $record['status']] : null;
            $row['eligible'] = !$retry && $this->eligible($row);
            $rows[] = $row;
        }
        return ['rows' => $rows, 'more' => count($ids) > 50];
    }

    public function parameters(string $id): array
    {
        if (!Str::isUuid($id)) {
            return ['notice' => '无效任务 ID'];
        }
        $raw = $this->driver()->getConnection()->hget($this->key($id), 'payload');
        return $raw ? FailureParameters::inspect($raw, $id) : ['notice' => '消息已清理或已重试'];
    }

    private function eligible(array $row): bool
    {
        return !empty($row['queue']) && (!$row['until'] || $row['until'] > time());
    }

    /** Claim before the push. A lost acknowledgement leaves a visible, non-replayable claim. */
    public function retry(string $id): ?string
    {
        if (!Str::isUuid($id)) {
            return null;
        }
        $driver = $this->driver();
        $redis = $driver->getConnection();
        $key = $this->key($id);
        $record = $redis->hgetall($key);
        if (empty($record['payload']) || isset($record['retry'])) {
            return null;
        }
        $row = json_decode($record['meta'], true, 512, JSON_THROW_ON_ERROR);
        $payload = json_decode($record['payload'], false, 512, JSON_THROW_ON_ERROR);
        if ($payload->uuid !== $id || !$this->eligible($row)) {
            return null;
        }
        $next = (string) Str::uuid();
        $payload->retry_of = $id;
        $payload->uuid = $payload->id = $next;
        $payload->attempts = 0;
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $claimed = $redis->eval(<<<'LUA'
if redis.call('hexists', KEYS[1], 'payload') == 0 or redis.call('hexists', KEYS[1], 'retry') == 1 then return 0 end
redis.call('hset', KEYS[1], 'retry', ARGV[1], 'status', '待核实')
return 1
LUA, 1, $key, $next);
        if (!$claimed) {
            return null;
        }
        $driver->pushRaw($raw, $row['queue']);
        $redis->eval(<<<'LUA'
if redis.call('hget', KEYS[1], 'retry') == ARGV[1] then
    redis.call('hset', KEYS[1], 'status', '已入队')
    redis.call('hdel', KEYS[1], 'payload')
end
return 1
LUA, 1, $key, $next);
        return $next;
    }
}
