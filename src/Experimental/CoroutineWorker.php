<?php

namespace Robin6750\LaravelConductor\Experimental;

use Illuminate\Bus\Dispatcher;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Robin6750\LaravelConductor\CoroutineSafe;
use Swoole\Coroutine;
use Swoole\Coroutine\Scheduler;

/**
 * Bounded test consumer for a dedicated non-blocking Redis connection.
 * No production registration. Only native cURL may suspend, never Redis or PDO.
 */
final class CoroutineWorker
{
    public function __construct(private RedisQueue $queue, private Worker $worker)
    {
    }

    public function runOnce(int $limit): int
    {
        if (!app()->environment('testing') || !config('conductor.coroutine_jobs')
            || !extension_loaded('swoole') || !defined('SWOOLE_HOOK_NATIVE_CURL')
            || Coroutine::getCid() >= 0 || $limit < 1 || $limit > 32) {
            throw new \LogicException('Requires a dedicated Swoole test process and 1–32 slots');
        }

        $eligible = [];
        $serial = null;
        for ($i = 0; $i < $limit; ++$i) {
            $job = $this->queue->pop('io');
            if (!$job) {
                break;
            }
            $payload = $job->payload();
            $class = $payload['data']['commandName'] ?? '';
            if ($job->getName() !== CallQueuedHandler::class.'@call' || isset($payload['ordered_key'])
                || !is_string($class) || !is_a($class, CoroutineSafe::class, true)
                || !is_string($payload['data']['command'] ?? null)
                || !str_starts_with($payload['data']['command'] ?? '', 'O:'.strlen($class).':"'.$class.'":')) {
                $serial = $job;
                break;
            }
            // A fresh resolver for each handler. Facades and PHP globals remain process-wide.
            $scope = new Container();
            $scope->instance(EventDispatcher::class, app('events'));
            $scope->instance(CallQueuedHandler::class, new CallQueuedHandler(new Dispatcher($scope), $scope));
            $eligible[] = new RedisJob($scope, $this->queue, $job->getRawBody(), $job->getReservedJob(), 'redis', 'io');
        }

        $errors = [];
        $process = function ($job) use (&$errors) {
            try {
                $this->worker->process('redis', $job, new WorkerOptions(maxTries: 3));
            } catch (\Throwable $e) {
                // Worker::process has already released or failed this reservation.
                $errors[] = $e;
            }
        };
        if ($eligible) {
            $flags = \Swoole\Runtime::getHookFlags();
            $scheduler = new Scheduler();
            $scheduler->set(['hook_flags' => SWOOLE_HOOK_NATIVE_CURL]);
            foreach ($eligible as $job) {
                $scheduler->add($process, $job);
            }
            try {
                $scheduler->start();
            } finally {
                \Swoole\Runtime::setHookFlags($flags);
            }
        }
        if ($serial) {
            $process($serial);
        }
        foreach ($errors as $error) {
            report($error);
        }
        return count($eligible) + (int) (bool) $serial;
    }
}
