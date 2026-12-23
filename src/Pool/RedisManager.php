<?php

namespace Robin6750\LaravelConductor\Pool;

use Illuminate\Redis\RedisManager as LaravelManager;

final class RedisManager extends LaravelManager
{
    public function connection($name = null)
    {
        return $this->lease('redis', $name);
    }

    public function queueConnection($name)
    {
        return $this->lease('queue', $name);
    }

    private function lease(string $role, $name)
    {
        if (!($scope = JobScope::current())) {
            return parent::connection($name);
        }
        $name = $name ?: 'default';
        $key = "$role:$name";
        if (isset($scope->redis[$key])) {
            return $scope->redis[$key];
        }
        if (!isset($this->config[$name]) || $this->driver !== 'phpredis') {
            throw new \LogicException('Pooled jobs require standalone PhpRedis connections');
        }
        $session = new RedisSession(JobScope::pool($role, $name), function () use ($name) {
            $config = $this->parseConnectionConfiguration($this->config[$name]);
            $options = $this->config['options'] ?? [];
            $options['persistent'] = $config['persistent'] = $config['options']['persistent'] = false;
            $config['timeout'] ??= 3;
            $config['read_timeout'] ??= 5;
            return $this->connector()->connect($config, $options)->client();
        });
        return $scope->redis[$key] = $this->configure($session, $name);
    }

    public function purge($name = null)
    {
        if (!($scope = JobScope::current())) {
            return parent::purge($name);
        }
        $key = 'redis:'.($name ?: 'default');
        if (isset($scope->redis[$key])) {
            $scope->redis[$key]->finish();
            unset($scope->redis[$key]);
        }
    }

    public function connections()
    {
        return JobScope::current()?->redis ?? parent::connections();
    }
}
