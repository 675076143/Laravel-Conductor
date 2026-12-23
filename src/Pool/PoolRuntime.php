<?php

namespace Robin6750\LaravelConductor\Pool;

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Queue\Events\Looping;

final class PoolRuntime
{
    public static function register($app): void
    {
        if (!$app->runningInConsole() || !config('conductor.enabled') || !config('conductor.coroutine_jobs')
            || !config('conductor.connection_pools.enabled') || !in_array('--queue=io', $_SERVER['argv'] ?? [], true)
            || !extension_loaded('swoole') || !defined('SWOOLE_HOOK_TCP') || !defined('SWOOLE_HOOK_NATIVE_CURL') || !extension_loaded('mysqlnd')
            || !extension_loaded('pdo_mysql') || !extension_loaded('redis')
            || config('database.redis.client', 'phpredis') !== 'phpredis'
            || $app->resolved('db') || $app->resolved('redis') || $app->resolved('db.transactions')) {
            return;
        }

        $app->extend('db', static function ($original, $app) {
            return $original::class === \Illuminate\Database\DatabaseManager::class
                ? new DatabaseManager($app, $app['db.factory']) : $original;
        });
        $app->extend('redis', static function ($original, $app) {
            return $original::class === \Illuminate\Redis\RedisManager::class
                ? new RedisManager($app, 'phpredis', config('database.redis')) : $original;
        });
        $fallback = new DatabaseTransactionsManager();
        $app->bind('db.transactions', static fn () => JobScope::current()?->transactions ?? $fallback);
        $app['events']->listen(RequestSending::class, static function () {
            JobScope::releaseIdle();
        });
        $app['events']->listen(Looping::class, static function () {
            JobScope::prune();
        });
        $app->instance(self::class, new self());
    }

    public static function supports(string $job): bool
    {
        return app()->bound(self::class)
            && in_array($job, config('conductor.connection_pools.jobs', []), true)
            && app('db') instanceof DatabaseManager && app('redis') instanceof RedisManager
            && \Illuminate\Database\Eloquent\Model::getConnectionResolver() === app('db');
    }
}
