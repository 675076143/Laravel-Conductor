<?php

namespace Robin6750\LaravelConductor\Services;

use Illuminate\Contracts\Queue\Factory;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Str;

/** 独立读取队列事实状态，仅在独立前缀保存队头观测，不修改真实任务。 */
class QueueSnapshotCollector
{
    private Factory $queues;
    private ?RedisManager $redis = null;

    protected function setting(string $key, mixed $default): mixed
    {
        return config('conductor.'.$key, $default);
    }

    public function __construct(Factory $queues)
    {
        $this->queues = $queues;
    }

    /** 合并已配置的消费组和 Redis 默认队列，空队列也在预期清单中。 */
    public function inventory(): array
    {
        $inventory = $this->setting('queues', []);
        foreach ($this->setting('retired_queues', []) as $connection => $queues) {
            $inventory[$connection] = array_merge($inventory[$connection] ?? [], $queues);
        }
        foreach (config('conductor.pools', []) as $defaults) {
            foreach ($defaults as $supervisor) {
                $connection = $supervisor['connection'] ?? config('queue.default');
                foreach ((array) ($supervisor['queue'] ?? []) as $queue) {
                    $inventory[$connection][] = $queue;
                }
            }
        }
        foreach (config('queue.connections', []) as $connection => $settings) {
            if (($settings['driver'] ?? null) === 'redis') {
                $inventory[$connection][] = $settings['queue'] ?? 'default';
            }
        }
        foreach ($inventory as $connection => $queues) {
            $inventory[$connection] = array_values(array_unique(array_filter($queues,
                static fn ($queue) => is_string($queue) && $queue !== '')));
        }

        return $inventory;
    }

    /** 复制连接配置并限定观测 I/O 超时，避免改变同进程业务 Redis 连接的参数。 */
    protected function redisConnection(string $name)
    {
        if ($this->redis === null) {
            $config = config('database.redis', []);
            $timeout = $this->setting('redis_timeout_seconds', 2);
            foreach ($config as $key => &$node) {
                if (is_array($node) && !in_array($key, ['options', 'clusters'], true)) {
                    $node['timeout'] = $timeout;
                    $node['read_timeout'] = $timeout;
                }
            }
            unset($node);
            foreach ($config['clusters'] ?? [] as $cluster => $nodes) {
                foreach ($nodes as $i => $node) {
                    $config['clusters'][$cluster][$i]['timeout'] = $timeout;
                    $config['clusters'][$cluster][$i]['read_timeout'] = $timeout;
                }
            }
            $this->redis = new RedisManager(app(), $config['client'] ?? 'phpredis', $config);
        }

        return $this->redis->connection($name);
    }

    public function collect(): array
    {
        $started = hrtime(true);
        $budget = $this->setting('max_cost_seconds', 10);
        $snapshotId = (string) Str::uuid();
        $snapshots = [];
        $observed = 0;
        foreach ($this->inventory() as $connection => $queues) {
            foreach ($queues as $queue) {
                $at = QueueJobContext::nowMs();
                $fields = array_replace(QueueJobContext::fromPayload([], $connection, $queue), [
                    'event' => 'queue_snapshot', 'event_at_ms' => $at,
                    'snapshot_at_ms' => $at, 'snapshot_id' => $snapshotId,
                    'ordered_waiting' => null, 'ordered_failed' => null, 'ready_count' => null, 'delayed_count' => null, 'due_delayed_count' => null,
                    'reserved_count' => null, 'expired_reserved_count' => null,
                    'oldest_due_delay_ms' => null, 'head_job_id' => null, 'head_job_name' => null,
                    'head_attempt' => null, 'head_blocked_ms' => null,
                    'data_status' => 'unavailable', 'snapshot_complete' => 0,
                ]);
                $exception = null;
                $redis = null;
                $stateKey = config('conductor.head_prefix', 'conductor:observe:v2:head:') . hash('sha256', $fields['queue_scope'] . ':' . $queue);
                try {
                    $settings = config('queue.connections', [])[$connection] ?? [];
                    if (($settings['driver'] ?? null) !== 'redis') {
                        $fields['data_status'] = 'unsupported';
                    } elseif ((hrtime(true) - $started) / 1000000000 >= $budget) {
                        $fields['reason'] = 'collection_budget_exceeded';
                    } else {
                        $redis = $this->redisConnection($settings['connection'] ?? 'default');
                        $key = $this->queues->connection($connection)->getQueue($queue);
                        // 一次有界只读 Lua 避免计数与队头在不同网络往返间出现自相矛盾。
                        $values = $redis->eval(<<<'LUA'
local first = redis.call('ZRANGE', KEYS[2], 0, 0, 'WITHSCORES')
return {redis.call('LLEN', KEYS[1]), redis.call('ZCARD', KEYS[2]),
    redis.call('ZCOUNT', KEYS[2], '-inf', ARGV[1]), redis.call('ZCARD', KEYS[3]),
    redis.call('ZCOUNT', KEYS[3], '-inf', ARGV[1]),
    redis.call('LINDEX', KEYS[1], 0) or '', first[2] or '',
    redis.call('HGET', KEYS[4], KEYS[1]) or 0,
    redis.call('HGET', KEYS[4], KEYS[1] .. ':failed') or 0}
LUA, 4, $key, $key . ':delayed', $key . ':reserved', \Robin6750\LaravelConductor\Queue\OrderedRedis::countsKey(), intdiv($at, 1000));
                        if (!is_array($values) || count($values) !== 9) {
                            throw new \UnexpectedValueException('Invalid queue snapshot response');
                        }
                        $fields['ordered_waiting'] = (int) $values[7];
                        $fields['ordered_failed'] = (int) $values[8];
                        foreach (['ready_count', 'delayed_count', 'due_delayed_count', 'reserved_count', 'expired_reserved_count'] as $i => $field) {
                            $fields[$field] = (int) $values[$i];
                        }
                        $fields['oldest_due_delay_ms'] = $fields['due_delayed_count'] > 0
                            ? max(0, $at - (int) round((float) $values[6] * 1000)) : 0;
                        if ($fields['ready_count'] === 0) {
                            $redis->del($stateKey);
                            $fields['head_blocked_ms'] = 0;
                        } else {
                            $head = json_decode($values[5], true);
                            $id = $head['uuid'] ?? $head['id'] ?? null;
                            $attempt = filter_var($head['attempts'] ?? null, FILTER_VALIDATE_INT);
                            if ((!is_string($id) && !is_int($id)) || (string) $id === '' || $attempt === false || $attempt < 0) {
                                throw new \UnexpectedValueException('Queue head has no reliable id/attempt');
                            }
                            $timing = $head['queue_observation'] ?? [];
                            $readyAt = $timing['ready_at_ms'] ?? null;
                            if (($timing['timing_attempt'] ?? null) === $attempt && is_int($readyAt) && $readyAt <= $at) {
                                $fields['head_wait_ms'] = $at - $readyAt;
                            }
                            $fields['head_job_id'] = (string) $id;
                            $name = $head['displayName'] ?? $head['data']['commandName'] ?? null;
                            $fields['head_job_name'] = is_string($name) ? $name : null;
                            $fields['head_attempt'] = $attempt;
                            $previous = json_decode($redis->get($stateKey) ?? '', true);
                            $same = is_array($previous) && ($previous['id'] ?? null) === (string) $id
                                && ($previous['attempt'] ?? null) === $attempt
                                && isset($previous['since'], $previous['seen'])
                                && $previous['since'] <= $previous['seen'] && $previous['seen'] <= $at
                                && $at - $previous['seen'] <= $this->setting('head_max_gap_seconds', 90) * 1000;
                            $since = $same ? $previous['since'] : $at;
                            $redis->setex($stateKey, $this->setting('head_ttl_seconds', 300),
                                json_encode(['id' => (string) $id, 'attempt' => $attempt, 'since' => $since, 'seen' => $at], JSON_THROW_ON_ERROR));
                            $fields['head_blocked_ms'] = $at - $since;
                        }
                        $fields['data_status'] = 'ok';
                        $fields['snapshot_complete'] = 1;
                        ++$observed;
                    }
                } catch (\Throwable $caught) {
                    $exception = $caught;
                    $fields['data_status'] = $fields['ready_count'] === null ? 'unavailable' : 'partial';
                    $fields['reason'] = 'collection_failed';
                    try {
                        $redis?->del($stateKey);
                    } catch (\Throwable) {
                        // 后端也无法清理时由 TTL 和采样间隔上限淘汰旧观测。
                    }
                }
                $this->write('queue_snapshot', $fields, $exception);
                $snapshots[] = $fields;
            }
        }
        $observer = [
            'schema_version' => 2, 'event' => 'queue_observer_snapshot', 'event_at_ms' => QueueJobContext::nowMs(),
            'snapshot_id' => $snapshotId, 'expected_queues' => count($snapshots), 'observed_queues' => $observed,
            'data_status' => $snapshots && $observed === count($snapshots) ? 'ok' : 'partial',
            'duration_ms' => (int) round((hrtime(true) - $started) / 1000000),
        ];
        $this->write('queue_observer_snapshot', $observer);

        return ['snapshots' => $snapshots, 'observer' => $observer];
    }

    protected function write(string $event, array $fields, ?\Throwable $exception = null): void
    {
        // Optional host telemetry sink.
    }
}
