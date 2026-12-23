<?php

namespace Robin6750\LaravelConductor\Pool;

use Illuminate\Database\DatabaseManager as LaravelManager;
use PDO;

final class DatabaseManager extends LaravelManager
{
    public function connection($name = null)
    {
        if (!($scope = JobScope::current())) {
            return parent::connection($name);
        }
        [$key, $role] = $this->parseConnectionName($name);
        if ($role || !in_array($key, config('conductor.connection_pools.databases', []), true)) {
            throw new \LogicException("Unsupported coroutine database [$name]");
        }
        if (isset($scope->databases[$key])) {
            return $scope->databases[$key];
        }
        $config = $this->configuration($key);
        if ($config['driver'] !== 'mysql' || isset($config['read']) || isset($config['write'])
            || isset($this->extensions[$key]) || isset($this->extensions['mysql'])) {
            throw new \LogicException('Pooled jobs require a single MySQL endpoint');
        }
        $config['name'] = $key;
        $config['options'][PDO::ATTR_PERSISTENT] = false;
        $config['options'][PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
        $config['options'][PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
        $config['options'][PDO::ATTR_TIMEOUT] ??= 3;
        $session = new MySqlSession(JobScope::pool('mysql', $key),
            fn () => $this->factory->make($config, $key)->getPdo(), $config);
        $session->setTransactionManager($scope->transactions);
        $session->setEventDispatcher($this->app['events']);
        return $scope->databases[$key] = $session;
    }

    public function usingConnection($name, callable $callback)
    {
        $previous = $this->getDefaultConnection();
        $this->setDefaultConnection($name);
        try {
            return $callback();
        } finally {
            $this->setDefaultConnection($previous);
        }
    }

    public function getDefaultConnection()
    {
        return JobScope::current()?->defaultConnection ?? parent::getDefaultConnection();
    }

    public function setDefaultConnection($name)
    {
        if ($scope = JobScope::current()) {
            $scope->defaultConnection = $name;
        } else {
            parent::setDefaultConnection($name);
        }
    }

    public function getConnections()
    {
        return JobScope::current()?->databases ?? parent::getConnections();
    }

    public function purge($name = null)
    {
        if (!($scope = JobScope::current())) {
            return parent::purge($name);
        }
        $key = $name ?: $this->getDefaultConnection();
        if (isset($scope->databases[$key])) {
            $connection = $scope->databases[$key];
            if ($connection->transactionLevel()) {
                throw new \LogicException('Cannot purge an active transaction');
            }
            $connection->disconnect();
            $connection->finish();
            unset($scope->databases[$key]);
        }
    }

    public function disconnect($name = null)
    {
        if (JobScope::current()) {
            return $this->purge($name);
        }
        return parent::disconnect($name);
    }

    public function reconnect($name = null)
    {
        if (!JobScope::current()) {
            return parent::reconnect($name);
        }
        $this->purge($name);
        return $this->connection($name);
    }
}
