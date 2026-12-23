<?php

namespace Robin6750\LaravelConductor\Pool;

use Illuminate\Redis\Connections\PhpRedisConnection;

final class RedisSession extends PhpRedisConnection
{
    private bool $dirty = false;

    public function __construct(private ConnectionPool $pool, callable $open)
    {
        parent::__construct($pool->borrow($open));
    }

    public function client()
    {
        // Raw clients permit WATCH, SELECT and option changes invisible to the wrapper.
        $this->dirty = true;
        return parent::client();
    }

    public function command($method, array $parameters = [])
    {
        if (in_array(strtolower($method), ['watch', 'select', 'auth', 'client', 'rawcommand', 'setoption',
            'multi', 'subscribe', 'psubscribe', 'readonly', 'readwrite'], true)) {
            $this->dirty = true;
        }
        try {
            return parent::command($method, $parameters);
        } catch (\Throwable $error) {
            $this->dirty = true;
            throw $error;
        }
    }

    public function finish(): void
    {
        $client = $this->client;
        $this->client = null;
        try {
            if (!$this->dirty && $client->isConnected() && $client->getMode() === \Redis::ATOMIC) {
                $this->pool->giveBack($client);
                return;
            }
            $client->close();
        } catch (\Throwable) {
            // A broken socket must never re-enter the idle list.
        }
        $this->pool->giveBack(null);
    }
}
