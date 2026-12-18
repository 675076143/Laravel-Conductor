<?php

namespace Robin6750\LaravelConductor\Queue;

use Robin6750\LaravelConductor\Conductor;
use Illuminate\Redis\Connections\Connection;

/** One active UUID per key. Only the current Laravel reservation can advance it. */
final class OrderedRedis
{
    /** Default key only. Use countsKey() when the prefix is configurable. */
    public const COUNTS = 'conductor:ordered:counts';

    public function __construct(private Connection $redis, private string $digest)
    {
    }

    public static function countsKey(): string
    {
        return config('conductor.ordered_prefix', 'conductor:ordered').':counts';
    }

    private function keys(): array
    {
        $base = config('conductor.ordered_prefix', 'conductor:ordered').':'.$this->digest;

        return [$base.':head', $base.':waiting', self::countsKey()];
    }

    private function retryKey(string $id): string
    {
        return config('conductor.ordered_prefix', 'conductor:ordered').':'.$this->digest.':retry:'.$id;
    }

    /** @param list<array{queue:string,payload:string,id:string}> $entries */
    public function enqueue(array $entries, ?string $retryOf = null): void
    {
        // KEYS[5..] corresponds to ARGV[3..], including repeated destinations.
        $keys = [...$this->keys(), $entries[0]['queue'].':notify', ...array_column($entries, 'queue')];
        $keys[] = $this->retryKey($retryOf ?? $entries[0]['id']);
        $args = [$entries[0]['id'], $retryOf ?? '', ...array_column($entries, 'payload')];
        $result = $this->redis->eval(<<<'LUA'
local head = redis.call('get', KEYS[1])
local id, retry = ARGV[1], ARGV[2]
local tail = {}
if retry ~= '' then
    if #ARGV ~= 3 then return 0 end
    if head == 'failed:' .. retry then
        redis.call('hincrby', KEYS[3], KEYS[5] .. ':failed', -1)
        head = nil
    else
        local receipt = redis.call('get', KEYS[#KEYS])
        if not receipt then return 0 end
        if receipt ~= '1' then
            local saved = cjson.decode(receipt)
            if saved.group ~= cjson.decode(ARGV[3]).ordered_group then return 0 end
            tail = saved.tail
        end
        redis.call('del', KEYS[#KEYS])
    end
end
local firstWaiting = 3
if not head then
    redis.call('set', KEYS[1], id)
    redis.call('rpush', KEYS[5], ARGV[3])
    redis.call('rpush', KEYS[4], 1)
    firstWaiting = 4
end
for i = firstWaiting, #ARGV do
    redis.call('rpush', KEYS[2], ARGV[i])
    redis.call('hincrby', KEYS[3], KEYS[i+2], 1)
end
-- The original submissions already recorded enqueue metrics. Restore their raw payloads.
for _, step in ipairs(tail) do
    redis.call('rpush', KEYS[2], step[2])
    redis.call('hincrby', KEYS[3], step[1], 1)
end
return 1
LUA, count($keys), ...[...$keys, ...$args]);
        if ((int) $result !== 1) {
            throw new \RuntimeException('Ordered job rejected: failure missing, expired or already retried');
        }
    }

    public function finish(string $queue, string $id, string $reserved, bool $failed, ?string $group): bool
    {
        // Pass every possible destination as KEYS so Redis client prefixes apply.
        $keys = [...$this->keys(), $queue.':reserved', $queue, $this->retryKey($id)];
        $targets = [];
        foreach (Conductor::SMART_QUEUES as $name) {
            $targets[$name] = count($keys) + 1;
            $keys[] = 'queues:'.$name;
            $keys[] = 'queues:'.$name.':notify';
        }

        $retention = \Robin6750\LaravelConductor\Services\QueueFailures::retention();
        $args = [$id, $reserved, (int) $failed, json_encode($targets), $group ?? '', $retention];
        $result = $this->redis->eval(<<<'LUA'
if redis.call('get', KEYS[1]) ~= ARGV[1] or not redis.call('zscore', KEYS[4], ARGV[2]) then return 0 end
local failed = ARGV[3] == '1'
-- Legacy payloads cannot distinguish independent calls from dependent steps.
if failed and ARGV[5] == '' then
    redis.call('zrem', KEYS[4], ARGV[2])
    redis.call('set', KEYS[1], 'failed:' .. ARGV[1])
    redis.call('hincrby', KEYS[3], KEYS[5] .. ':failed', 1)
    return 1
end

-- Atomic enqueue keeps each submission contiguous. Inspect only its remaining
-- steps and the next head, validating destinations before changing the FIFO.
local targets = cjson.decode(ARGV[4])
local skipped, tail = {}, {}
local offset = 0
local nextPayload, dest, nextId
while true do
    nextPayload = redis.call('lindex', KEYS[2], offset)
    if not nextPayload then break end
    local job = cjson.decode(nextPayload)
    dest = targets[job.ordered_queue]
    nextId = job.uuid
    if not dest or not nextId then return redis.error_reply('Invalid ordered successor') end
    if not failed or job.ordered_group ~= ARGV[5] then break end
    tail[#tail+1] = {KEYS[dest], nextPayload}
    skipped[dest] = (skipped[dest] or 0) + 1
    offset = offset + 1
end

if failed then
    local receipt = #tail == 0 and '1' or cjson.encode({group=ARGV[5], tail=tail})
    redis.call('set', KEYS[6], receipt, 'EX', ARGV[6])
end
redis.call('zrem', KEYS[4], ARGV[2])
for index, count in pairs(skipped) do
    redis.call('hincrby', KEYS[3], KEYS[index], -count)
end
if nextPayload then
    redis.call('set', KEYS[1], nextId)
    redis.call('hincrby', KEYS[3], KEYS[dest], -1)
    redis.call('rpush', KEYS[dest], nextPayload)
    redis.call('rpush', KEYS[dest+1], 1)
    offset = offset + 1
else
    redis.call('del', KEYS[1])
end
if offset > 0 then redis.call('ltrim', KEYS[2], offset, -1) end
return 1
LUA, count($keys), ...[...$keys, ...$args]);

        return (int) $result === 1;
    }
}
