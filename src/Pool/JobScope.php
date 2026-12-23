<?php

namespace Robin6750\LaravelConductor\Pool;

use Illuminate\Database\DatabaseTransactionsManager;
use Swoole\Coroutine;

final class JobScope
{
    private static array $pools = [];
    private static bool $batch = false;
    public array $databases = [];
    public array $redis = [];
    public ?string $defaultConnection = null;
    public DatabaseTransactionsManager $transactions;

    private function __construct()
    {
        $this->transactions = new DatabaseTransactionsManager();
    }

    public static function current(): ?self
    {
        if (!self::$batch) {
            return null;
        }
        return Coroutine::getContext()[self::class]
            ?? throw new \LogicException('Nested coroutines need a separate Conductor job scope');
    }

    public static function batch(callable $run): void
    {
        self::$batch = true;
        try {
            $run();
        } finally {
            self::$batch = false;
        }
    }

    public static function run(callable $run): void
    {
        $context = Coroutine::getContext();
        $scope = $context[self::class] = new self();
        try {
            $run();
        } finally {
            foreach ($scope->databases as $connection) {
                $connection->finish();
            }
            foreach ($scope->redis as $connection) {
                $connection->finish();
            }
            unset($context[self::class]);
        }
    }

    public static function releaseIdle(): void
    {
        foreach (self::current()?->databases ?? [] as $connection) {
            $connection->releaseIdle();
        }
    }

    public static function pool(string $type, string $name): ConnectionPool
    {
        return self::$pools["$type / $name"] ??= new ConnectionPool(
            max(1, min(32, (int) config('conductor.connection_pools.'.($type === 'mysql' ? 'mysql' : 'redis'), 4))),
            max(.01, min(10, (float) config('conductor.connection_pools.wait_seconds', 2))),
            max(1, (int) config('conductor.connection_pools.idle_seconds', 60))
        );
    }

    public static function prune(): void
    {
        foreach (self::$pools as $pool) {
            $pool->prune();
        }
    }

    public static function stats(): array
    {
        return array_map(static fn ($pool) => $pool->stats(), self::$pools);
    }
}
