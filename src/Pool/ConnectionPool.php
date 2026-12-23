<?php

namespace Robin6750\LaravelConductor\Pool;

use Swoole\Coroutine;

/** One named pool in a single CLI process. No channel survives a scheduler restart. */
final class ConnectionPool
{
    private array $idle = [];
    private int $busy = 0;
    private int $peak = 0;
    private int $created = 0;
    private int $discarded = 0;
    private int $timeouts = 0;
    private array $waits = [];
    private int $index = 0;

    public function __construct(private int $limit, private float $wait, private int $ttl)
    {
        if ($limit < 1 || $wait <= 0 || $ttl < 1) {
            throw new \InvalidArgumentException('Pool bounds must be positive');
        }
    }

    public function prune(): void
    {
        $cutoff = hrtime(true) - $this->ttl * 1e9;
        foreach ($this->idle as $i => [$time]) {
            if ($time <= $cutoff) {
                unset($this->idle[$i]);
                ++$this->discarded;
            }
        }
    }

    public function borrow(callable $open): object
    {
        $start = hrtime(true);
        $this->prune();
        while ($this->busy >= $this->limit) {
            $left = $this->wait - (hrtime(true) - $start) / 1e9;
            if ($left <= 0) {
                ++$this->timeouts;
                throw new \RuntimeException('Conductor connection pool wait timed out');
            }
            Coroutine::sleep(min(0.005, max(0.001, $left)));
            if (hrtime(true) - $start >= $this->wait * 1e9) {
                ++$this->timeouts;
                throw new \RuntimeException('Conductor connection pool wait timed out');
            }
        }
        // Reserve before opening the socket, which may yield.
        $this->peak = max($this->peak, ++$this->busy);
        $this->waits[$this->index++ % 256] = (hrtime(true) - $start) / 1e6;
        try {
            if ($this->idle) {
                return array_pop($this->idle)[1];
            }
            $resource = $open();
            ++$this->created;
            return $resource;
        } catch (\Throwable $error) {
            --$this->busy;
            throw $error;
        }
    }

    public function giveBack(?object $resource): void
    {
        --$this->busy;
        if ($resource) {
            $this->idle[] = [hrtime(true), $resource];
        } else {
            ++$this->discarded;
        }
    }

    public function stats(): array
    {
        $waits = $this->waits;
        sort($waits);
        return [
            'limit' => $this->limit, 'busy' => $this->busy, 'idle' => count($this->idle),
            'peak' => $this->peak, 'created' => $this->created, 'discarded' => $this->discarded,
            'timeouts' => $this->timeouts, 'wait_p99_ms' => round($waits[(int) ceil(count($waits) * .99) - 1] ?? 0, 2),
        ];
    }
}
