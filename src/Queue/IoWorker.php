<?php

namespace Robin6750\LaravelConductor\Queue;

use Robin6750\LaravelConductor\Services\QueueContainerUsage;
use Robin6750\LaravelConductor\Services\WorkerBudget;
use Robin6750\LaravelConductor\Services\QueuePanelMetrics;

use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\LuaScripts;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Robin6750\LaravelConductor\CoroutineSafe;
use Swoole\Coroutine;
use Swoole\Coroutine\Scheduler;
use Swoole\Runtime;
use Robin6750\LaravelConductor\Pool\JobScope;
use Robin6750\LaravelConductor\Pool\PoolRuntime;

final class IoWorker extends Worker
{
    public static function wrap(Worker $worker): Worker
    {
        if ($worker::class !== Worker::class) {
            return $worker;
        }

        return new self($worker->manager, $worker->events, $worker->exceptions,
            $worker->isDownForMaintenance, $worker->resetScope);
    }

    private bool $pool = false;

    public function daemon($connectionName, $queue, WorkerOptions $options)
    {
        $this->pool = $connectionName === 'redis' && $queue === 'io';
        try {
            return parent::daemon($connectionName, $queue, $options);
        } finally {
            $this->pool = false;
        }
    }

    protected function runJob($job, $connectionName, WorkerOptions $options)
    {
        if (!config('conductor.coroutine_jobs') || !$this->pool || $connectionName !== 'redis' || !$job instanceof RedisJob || $job->getQueue() !== 'io'
            || $options->maxJobs || $options->stopWhenEmpty || $this->shouldQuit
            || Coroutine::getCid() >= 0 || !$this->supportsAsyncSignals()
            || !self::eligible($job)) {
            return parent::runJob($job, $connectionName, $options);
        }

        $class = $job->payload()['data']['commandName'];
        $pooled = PoolRuntime::supports($class);
        $pending = [$job];
        $limit = max(1, min(32, (int) config('conductor.coroutine_slots', 4)));
        if ($pooled) {
            $limit = min($limit, max(1, (int) config('conductor.connection_pools.redis', 4)));
        }
        $configured = $limit;
        if (config('conductor.resource_budget')) {
            $limit = (new WorkerBudget())->ioLimit($limit, QueueContainerUsage::sample());
        }
        $reason = $limit < $configured ? 'budget' : 'limit';
        try {
            while (count($pending) < $limit && !$this->shouldQuit && ($peer = $this->reservePeer($job, $reason))) {
                $pending[] = $peer;
            }
        } catch (\Throwable $error) {
            $reason = 'reservation';
            report($error);
        }
        if (!$pooled && count($pending) === 1) {
            $this->observe($class, 1, 0, $limit, $reason);
            return parent::runJob($job, $connectionName, $options);
        }

        $size = count($pending);
        $active = $peak = 0;
        // All reservations share one process deadline. Never target an acknowledged job.
        $flags = Runtime::getHookFlags();
        $deadline = hrtime(true) + $job->timeout() * 1e9;
        $scheduler = new Scheduler();
        $scheduler->set(['hook_flags' => SWOOLE_HOOK_NATIVE_CURL | ($pooled ? SWOOLE_HOOK_TCP : 0)]);
        foreach ($pending as $index => $delivery) {
            $scheduler->add(function () use ($index, $delivery, &$pending, $deadline, $options, $pooled, &$active, &$peak) {
                $peak = max($peak, ++$active);
                try {
                    $run = fn () => parent::runJob($delivery, 'redis', $options);
                    $pooled ? JobScope::run($run) : $run();
                } finally {
                    --$active;
                    unset($pending[$index]);
                    if ($pending) {
                        $this->registerTimeoutHandler(reset($pending), $options);
                        pcntl_alarm(max(1, (int) ceil(($deadline - hrtime(true)) / 1e9)));
                    } else {
                        $this->resetTimeoutHandler();
                    }
                }
            });
        }
        try {
            if ($pooled) {
                JobScope::batch(fn () => $scheduler->start());
            } else {
                $scheduler->start();
            }
            if ($pending) {
                throw new \RuntimeException('Incomplete Swoole delivery, awaiting Redis reservation expiry');
            }
        } finally {
            Runtime::setHookFlags($flags);
        }
        $this->observe($class, $size, $peak, $limit, 'scheduled');
    }

    private function observe(string $class, int $size, int $peak, int $limit, string $reason): void
    {
        try {
            app(QueuePanelMetrics::class)->record('io_sample', [
                'mode' => 'async', 'connection' => 'redis', 'queue' => 'io', 'job_name' => $class,
                'event_at_ms' => (int) (microtime(true) * 1000),
                'sample' => "$reason,$size,$peak,$limit",
            ]);
        } catch (\Throwable) {
            // Telemetry must never change acknowledgement or retry behaviour.
        }
    }

    public static function eligible(RedisJob $job): bool
    {
        $payload = $job->payload();
        $class = $payload['data']['commandName'] ?? '';
        return $job->getName() === CallQueuedHandler::class.'@call'
            && !isset($payload['ordered_key']) && is_int($job->timeout()) && $job->timeout() > 0 && $job->timeout() <= 120
            && is_string($class) && is_a($class, CoroutineSafe::class, true)
            && str_starts_with($payload['data']['command'] ?? '', 'O:'.strlen($class).':"'.$class.'":');
    }

    private function reservePeer(RedisJob $first, string &$reason): ?RedisJob
    {
        // Check and reserve atomically. Never pop and release a non-matching head.
        $queue = $this->manager->connection('redis');
        if (!$queue instanceof ObservedRedisQueue) {
            $reason = 'driver';
            return null;
        }
        $key = $queue->getQueue('io');
        $class = $first->payload()['data']['commandName'];
        $guard = <<<'LUA'
local raw = redis.call('lindex', KEYS[1], 0)
if not raw then return {} end
local p = cjson.decode(raw)
if p.ordered_key or p.job ~= ARGV[2] or p.timeout ~= tonumber(ARGV[5]) or not p.data
    or p.data.commandName ~= ARGV[3] or type(p.data.command) ~= 'string'
    or string.sub(p.data.command, 1, #ARGV[4]) ~= ARGV[4] then return {'mismatch'} end

LUA;
        $pair = $queue->getConnection()->eval($guard.LuaScripts::pop(), 3,
            $key, $key.':reserved', $key.':notify', time() + 180, $first->getName(),
            $class, 'O:'.strlen($class).':"'.$class.'":', $first->timeout());
        if (!$pair || count($pair) === 1) {
            $reason = $pair ? 'mismatch' : 'empty';
            return null;
        }
        return new RedisJob(app(), $queue, $pair[0], $pair[1], 'redis', 'io');
    }
}
