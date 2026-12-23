<?php

namespace Robin6750\LaravelConductor\Pool;

use Illuminate\Database\MySqlConnection;
use PDO;

/** A fresh logical connection per job. Only the underlying PDO can return to the pool. */
final class MySqlSession extends MySqlConnection
{
    private bool $dirty = false;
    private bool $closed = false;
    private int $executing = 0;
    private ?PDO $leased = null;

    public function __construct(private ConnectionPool $pool, private \Closure $open, array $config)
    {
        parent::__construct($this->checkout(...), $config['database'], $config['prefix'] ?? '', $config);
        $this->setReconnector(static function () {
            throw new \RuntimeException('Retry a lost database session through the queue');
        });
    }

    private function checkout(): PDO
    {
        if ($this->closed || $this->leased) {
            throw new \LogicException('Invalid pooled session lifetime');
        }
        return $this->leased = $this->pool->borrow($this->open);
    }

    public function getPdo()
    {
        // Native consumers can keep statements or change session state beyond Laravel's view.
        if (!$this->executing && !$this->transactionLevel()) {
            $this->dirty = true;
        }
        return parent::getPdo();
    }

    protected function createTransaction()
    {
        ++$this->executing;
        try {
            parent::createTransaction();
        } finally {
            --$this->executing;
        }
    }

    protected function run($query, $bindings, \Closure $callback)
    {
        // Session-changing statements and ambiguous SQL never go back to another job.
        if (!preg_match('/^\s*(select|update|insert|delete|replace)\b/i', $query)
            || preg_match('/[;@]|\b(get_lock|release_lock|last_insert_id|sql_calc_found_rows|into\s+outfile)\b/i', $query)) {
            $this->dirty = true;
        }
        ++$this->executing;
        try {
            return parent::run($query, $bindings, $callback);
        } catch (\Throwable $error) {
            $this->dirty = true;
            throw $error;
        } finally {
            --$this->executing;
        }
    }

    public function cursor($query, $bindings = [], $useReadPdo = true)
    {
        $this->dirty = true;
        yield from parent::cursor($query, $bindings, $useReadPdo);
    }

    public function releaseIdle(): void
    {
        if (!$this->leased || $this->executing || $this->dirty || $this->transactionLevel()) {
            return;
        }
        try {
            if (!$this->leased->inTransaction() && $this->getRawPdo() === $this->leased) {
                $this->setPdo($this->checkout(...));
                $this->pool->giveBack($this->leased);
                $this->leased = null;
            }
        } catch (\Throwable) {
            $this->dirty = true;
        }
    }

    public function finish(): void
    {
        $this->closed = true;
        if (!$this->leased) {
            $this->disconnect();
            return;
        }
        try {
            if ($this->transactionLevel() || $this->leased->inTransaction()) {
                $this->dirty = true;
                if ($this->leased->inTransaction()) {
                    $this->leased->rollBack();
                }
            }
        } catch (\Throwable) {
            $this->dirty = true;
        }
        $reuse = !$this->dirty && $this->getRawPdo() === $this->leased;
        $this->disconnect();
        $this->pool->giveBack($reuse ? $this->leased : null);
        $this->leased = null;
    }
}
