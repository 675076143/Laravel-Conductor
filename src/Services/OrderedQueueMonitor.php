<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Redis\Connections\Connection;

final class OrderedQueueMonitor
{
    private const TTL = 604800;
    public const PAGE_SIZE = 50;

    // Only the FIFO driver knows the original key. Never use it as the Redis key.
    public static function label(Connection $redis, string $key): void
    {
        $digest = hash('sha256', $key);
        $redis->setex(config('conductor.ordered_prefix').":panel:$digest:label", self::TTL, mb_substr($key, 0, 160));
    }

    public static function record(Connection $redis, array $job, string $state, ?int $until = null): void
    {
        if (!isset($job['ordered_key'], $job['uuid'])) {
            return;
        }
        try {
            $digest = $job['ordered_key'];
            $base = config('conductor.ordered_prefix');
            $now = time();
            $meta = json_encode([
                'name' => class_basename($job['displayName'] ?? '—'),
                'queue' => $job['ordered_queue'] ?? '—',
                'state' => $state, 'time' => $now, 'until' => $until,
                'attempt' => (int) ($job['attempts'] ?? 0),
                'pod' => $state === 'running' ? gethostname() : null,
            ], JSON_THROW_ON_ERROR);
            // The FIFO remains authoritative. A slow producer must not overwrite a newer claim.
            $redis->eval(<<<'LUA'
local head = redis.call('get', KEYS[1])
if not head then
    redis.call('zrem', KEYS[2], ARGV[1])
    redis.call('del', KEYS[3])
    return 0
end
if ARGV[3] == 'done' then
    redis.call('hdel', KEYS[3], ARGV[2])
elseif ARGV[3] == 'queued' then
    redis.call('hsetnx', KEYS[3], ARGV[2], ARGV[4])
elseif head == ARGV[2] then
    redis.call('hset', KEYS[3], ARGV[2], ARGV[4])
end
redis.call('expire', KEYS[3], ARGV[6])
redis.call('zadd', KEYS[2], ARGV[5], ARGV[1])
redis.call('zremrangebyscore', KEYS[2], '-inf', ARGV[5]-ARGV[6])
return 1
LUA, 3, "$base:$digest:head", "$base:panel:active", "$base:panel:$digest",
                $digest, $job['uuid'], $state, $meta, $now, self::TTL);
        } catch (\Throwable) {
            // A monitoring failure must not change the worker's acknowledgement.
        }
    }

    public static function page(Connection $redis, int $page): array
    {
        $base = config('conductor.ordered_prefix');
        $offset = ($page - 1) * self::PAGE_SIZE;
        $keys = $redis->zrevrange("$base:panel:active", $offset, $offset + self::PAGE_SIZE);
        $more = count($keys) > self::PAGE_SIZE;
        $rows = [];
        foreach (array_slice($keys, 0, self::PAGE_SIZE) as $digest) {
            // Return metadata only. Never transfer or unserialize a waiting job in the HTTP process.
            $data = $redis->eval(<<<'LUA'
local id = redis.call('get', KEYS[1])
if not id then return {} end
local first = redis.call('lindex', KEYS[2], 0)
local since = 0
if first and #first <= 524288 then
    local ok, payload = pcall(cjson.decode, first)
    if ok and payload.queue_observation then since = payload.queue_observation.first_enqueued_at_ms or 0 end
end
return {id, redis.call('llen', KEYS[2]), since, redis.call('hget',KEYS[3],id) or '{}', redis.call('get',KEYS[4]) or ''}
LUA, 4, "$base:$digest:head", "$base:$digest:waiting", "$base:panel:$digest", "$base:panel:$digest:label");
            if ($data === []) {
                continue;
            }
            [$id, $count, $since, $json, $label] = $data;
            $meta = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            $state = str_starts_with($id, 'failed:') ? 'blocked' : ($meta['state'] ?? 'unknown');
            if ($state === 'released' && time() >= $meta['until']) {
                $state = 'due';
            }
            $rows[] = [
                'key' => config('conductor.ordered_labels') && $label ? $label : substr($digest, 0, 16).'…', 'id' => $id,
                'state' => $state, 'count' => $count,
                'wait' => $since ? max(0, time() - intdiv($since, 1000)) : null,
            ] + $meta;
        }
        return compact('rows', 'more');
    }
}
