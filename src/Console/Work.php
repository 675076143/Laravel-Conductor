<?php

namespace Robin6750\LaravelConductor\Console;

use Illuminate\Console\Command;
use Illuminate\Queue\Worker;
use Robin6750\LaravelConductor\Services\SnapshotProcess;
use Robin6750\LaravelConductor\Services\QueueFleet;
use Robin6750\LaravelConductor\Services\QueueContainerUsage;
use Robin6750\LaravelConductor\Services\WorkerPlan;
use Robin6750\LaravelConductor\Services\WorkerBudget;

final class Work extends Command
{
    protected $signature = 'conductor:work {--fixed : Keep all configured slots running}';
    protected $description = 'Run the six Redis worker pools with bounded, gradual concurrency';
    private ?WorkerBudget $budget = null;
    private bool $stopping = false;
    private array $children = [];
    private array $exited = [];
    private array $backoff = [];

    public function handle(): int
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('proc_open')) {
            $this->error('Conductor requires pcntl and proc_open.');
            return 1;
        }
        $limits = WorkerPlan::limits();
        $fixed = $this->option('fixed');
        $target = array_map(static fn ($range) => $range[(int) $fixed], $limits);
        if (!$fixed && !config('conductor.elastic_workers')) {
            $this->error('Enable conductor.elastic_workers on all roles or use --fixed.');
            return 1;
        }
        $instance = (config('conductor.pod_name') ?: gethostname()).'/'.config('conductor.container_name');
        $pidFile = storage_path('framework/conductor.pid');
        $lock = fopen($pidFile, 'c+e');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Cannot lock local Conductor PID file.');
            return 1;
        }
        ftruncate($lock, 0);
        fwrite($lock, (string) getmypid());
        fflush($lock);
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGQUIT] as $signal) {
            pcntl_signal($signal, function () { $this->stopping = true; });
        }
        $collector = config('conductor.managed_snapshots') ? new SnapshotProcess() : null;
        $heartbeat = $next = 0;
        if (!$fixed && config('conductor.resource_budget', false)) {
            $this->budget = new WorkerBudget();
            // Spread the first balance tick across pods. Signal handlers remain active.
            $next = time() + (abs(crc32($instance)) % 3);
        }
        $unavailable = false;
        try {
            while (!$this->stopping) {
                $now = time();
                $this->reap($now);
                if ($now >= $heartbeat || $this->exited) {
                    $this->heartbeat();
                    $heartbeat = $now + 15;
                }
                if (!$this->stopping && ($warning = $collector?->tick($now)) !== null) {
                    $this->warn($warning);
                }
                if ($now >= $next) {
                    $next = $now + 3;
                    if (!$fixed) {
                        try {
                            $snapshot = cache()->store('redis')->get(config('conductor.panel_prefix').':v1', []);
                            $redis = app('redis')->connection(config('queue.connections.redis.connection', 'default'));
                            $ready = $reserved = [];
                            foreach ($limits as $queue => [$min, $max]) {
                                $ready[$queue] = $min === $max ? 0 : $redis->llen('queues:'.$queue);
                                if ($ready[$queue] > 0) {
                                    $reserved[$queue] = $redis->zcard('queues:'.$queue.':reserved');
                                }
                                if (!is_int($ready[$queue]) || !is_int($reserved[$queue] ?? 0)) {
                                    throw new \RuntimeException('Unavailable Redis queue depth');
                                }
                            }
                            $target = WorkerPlan::allocate($snapshot, $instance, $limits, $target, $ready, $now, $reserved);
                            $unavailable = false;
                        } catch (\Throwable) {
                            if (!$unavailable) {
                                $this->warn('Queue observations unavailable. Keeping last worker limits.');
                                $unavailable = true;
                            }
                        }
                    }
                    $this->balance($limits, $target, $fixed ? [] : QueueContainerUsage::sample(), $now);
                }
                usleep(250000);
            }
        } finally {
            foreach (array_keys($this->children) as $pid) {
                $this->drain($pid);
            }
            $collector?->stop();
            while ($this->children) {
                $this->reap(time());
                usleep(250000);
            }
            $this->heartbeat();
            ftruncate($lock, 0);
            fclose($lock);
        }
        return 0;
    }

    private function heartbeat(): void
    {
        try {
            QueueFleet::managed(array_map(static fn ($child) => $child['queue'], $this->children), $this->exited);
        } catch (\Throwable) {
            // Expiry cleans up exited members if the telemetry connection is down.
        }
        $this->exited = [];
    }

    private function reap(int $now): void
    {
        foreach ($this->children as $pid => $child) {
            $status = proc_get_status($child['process']);
            if ($status['running']) {
                continue;
            }
            proc_close($child['process']);
            unset($this->children[$pid]);
            $queue = $this->exited[$pid] = $child['queue'];
            // Laravel returns 12 after a completed job when the memory limit is reached.
            // Routine recycling must never back off the entire pool.
            if (!$child['draining'] && !in_array($status['exitcode'], [Worker::EXIT_SUCCESS, Worker::EXIT_MEMORY_LIMIT], true)) {
                $delay = min(60, 2 * ($this->backoff[$queue]['delay'] ?? 1));
                $this->backoff[$queue] = ['until' => $now + $delay, 'delay' => $delay];
                $this->warn("$queue worker $pid exited unexpectedly. Retry in $delay seconds.");
            } elseif (!$child['draining']) {
                unset($this->backoff[$queue]);
            }
        }
    }

    private function drain(int $pid): void
    {
        if (!$this->children[$pid]['draining']) {
            // Laravel sets shouldQuit on SIGTERM and finishes the current job first.
            $this->children[$pid]['draining'] = proc_terminate($this->children[$pid]['process'], SIGTERM);
        }
    }

    private function balance(array $limits, array $target, array $usage, int $now): void
    {
        $counts = array_fill_keys(array_keys($limits), 0);
        $draining = false;
        foreach ($this->children as $child) {
            ++$counts[$child['queue']];
            $draining = $draining || $child['draining'];
        }
        $memory = !empty($usage['limit']) ? $usage['memory'] / $usage['limit'] : 0;
        $hot = $memory >= 0.75 || (!empty($usage['cores']) && $usage['cpu'] >= 0.85 * $usage['cores']);
        $slots = 2;
        if ($this->budget) {
            $slots = $this->budget->slots($usage);
            if (!$hot) {
                $target = $this->budget->keepWarm($counts, $target, $now);
            }
        }
        if (!$draining) {
            foreach (array_reverse($this->children, true) as $pid => $child) {
                $queue = $child['queue'];
                if ($counts[$queue] > ($memory >= 0.85 ? $limits[$queue][0] : $target[$queue])) {
                    $this->drain($pid);
                    return;
                }
            }
        }
        asort($counts);
        $started = 0;
        foreach ($counts as $queue => $count) {
            if ($this->stopping || $started >= 2) {
                break;
            }
            if ($count >= $target[$queue] || (($hot || $started >= $slots) && $count >= $limits[$queue][0])
                || ($this->backoff[$queue]['until'] ?? 0) > $now) {
                continue;
            }
            $env = getenv();
            unset($env['SMART_QUEUE_IDLE_POOL']);
            if (in_array($queue, ['high-cpu', 'io'], true)) {
                $env['SMART_QUEUE_IDLE_POOL'] = $queue;
            }
            $process = proc_open(WorkerPlan::command($queue), [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR],
                $pipes, base_path(), $env);
            if (!is_resource($process)) {
                $this->warn("Cannot start $queue");
                continue;
            }
            $pid = proc_get_status($process)['pid'];
            $this->children[$pid] = compact('process', 'queue') + ['draining' => false];
            ++$started;
        }
    }
}
