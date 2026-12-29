<?php

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Robin6750\LaravelConductor\Conductor;
use Robin6750\LaravelConductor\CoroutineSafe;
use Robin6750\LaravelConductor\Experimental\CoroutineWorker;

final class StoreStatusProbe implements ShouldQueue, CoroutineSafe
{
    use Queueable, InteractsWithQueue;
    public int $tries = 3;
    public ?int $timeout = null;
    public static array $history = [];
    public static array $done = [];
    public static array $failedStores = [];
    public static int $live = 0;
    public static int $peak = 0;

    public function __construct(public int $store, public int $failUntil = 0) {}

    public function handle(): void
    {
        $attempt = $this->attempts();
        if ($this->store === 92 && $attempt === 1) {
            // Wait for the sibling to ACK, then simulate a container crash.
            for ($i = 0; $i < 300; ++$i) {
                if (app('redis')->connection()->zcard('queues:io:reserved') === 1) {
                    posix_kill(getmypid(), SIGKILL);
                }
                Swoole\Coroutine::sleep(0.01);
            }
            throw new RuntimeException('Sibling did not ACK');
        }
        self::$history[$this->store][] = [$this->job->uuid(), $attempt];
        self::$peak = max(self::$peak, ++self::$live);
        try {
            // No coroutine calls in the job. Use the ordinary synchronous cURL API.
            foreach (['oauth', 'order', 'validate', 'status'] as $stage) {
                $request = curl_init('http://127.0.0.1:18771/'.$stage);
                curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '']);
                if (curl_exec($request) !== 'ok') {
                    throw new RuntimeException('Local HTTP fixture failed '.curl_error($request));
                }
                if ($stage === 'order' && $attempt <= $this->failUntil) {
                    throw new LogicException('Simulated store error');
                }
            }
            self::$done[] = $this->store;
        } finally {
            --self::$live;
        }
    }

    public function failed(Throwable $e): void
    {
        self::$failedStores[] = $this->store;
    }
}

final class OrdinaryJob implements ShouldQueue
{
    use Queueable;
    public static bool $serial = false;
    public function handle(): void
    {
        self::$serial = Swoole\Coroutine::getCid() < 0 && !StoreStatusProbe::$live;
    }
}

$app->instance('env', 'testing');
$handler = new class($app) extends Illuminate\Foundation\Exceptions\Handler {
    public array $reported = [];
    public function report(Throwable $e)
    {
        if (!$e instanceof LogicException || $e->getMessage() !== 'Simulated store error') {
            throw $e;
        }
        $this->reported[] = $e;
    }
};
$app->instance(ExceptionHandler::class, $handler);
config(['conductor.coroutine_jobs' => false]);
checkOrder(!Conductor::prefersIo(new StoreStatusProbe(1)), 'explicit opt-out');
config(['conductor.coroutine_jobs' => true]);
$worker = new CoroutineWorker($q, $app['queue.worker']);
$app->instance('env', 'production');
checkOrder(Conductor::prefersIo(new StoreStatusProbe(1)), 'production routing');
try {
    $worker->runOnce(4);
    throw new RuntimeException('Production consumed a test job');
} catch (LogicException $guarded) {
    checkOrder(str_contains($guarded->getMessage(), 'test process'), 'production guard');
}
$app->instance('env', 'testing');
// Run the crash on a new PHP process with its own socket and a shared isolated prefix.
if (in_array('--crash-child', $argv, true)) {
    $worker->runOnce(2);
    throw new RuntimeException('Crash fixture survived');
}

Conductor::dispatch(new StoreStatusProbe(91));
Conductor::dispatch(new StoreStatusProbe(92));
$child = proc_open([PHP_BINARY, __DIR__.'/integration.php', '--coroutine-jobs', '--crash-child'],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, ['CONDUCTOR_TEST_SOCKET' => $socket, 'TEST_QUEUE_PREFIX' => $prefix]);
checkOrder(is_resource($child), 'start isolated worker');
do {
    usleep(20000);
    $status = proc_get_status($child);
} while ($status['running']);
proc_close($child);
checkOrder($status['signaled'] && $status['termsig'] === SIGKILL, 'forced worker exit');
checkOrder($redis->zcard('queues:io:reserved') === 1, 'only unfinished job reserved');
Illuminate\Support\Carbon::setTestNow(now()->addSeconds(65));
$worker->runOnce(2);
Illuminate\Support\Carbon::setTestNow();
checkOrder(StoreStatusProbe::$done === [92] && StoreStatusProbe::$history[92][0][1] === 2
    && $q->size('io') === 0, 'recover only unacknowledged store');
echo "SIGKILL and Redis reservation recovery passed\n";

$probe = new StoreStatusProbe(0);
checkOrder(Conductor::prepareJob($probe, 'critical') === 'critical', 'explicit route wins');
foreach ([1, 4] as $parallel) {
    StoreStatusProbe::$peak = 0;
    foreach (range(1, 12) as $id) {
        Conductor::dispatch(new StoreStatusProbe($parallel * 100 + $id));
    }
    checkOrder($q->size('io') === 12, 'independent messages routed to io');
    $start = hrtime(true);
    for ($i = 0; $i < 12; $i += $parallel) {
        checkOrder($worker->runOnce($parallel) === $parallel, 'reserved expected count');
    }
    $time = (hrtime(true) - $start) / 1e6;
    $baseline ??= $time;
    printf("12 stores concurrency=%d peak=%d %.1fms %.2fx\n", $parallel, StoreStatusProbe::$peak, $time, $baseline/$time);
    checkOrder(StoreStatusProbe::$peak === $parallel && $q->size('io') === 0, 'real cURL overlap and ACK');
}

foreach ([1, 2, 3] as $id) {
    Conductor::dispatch(new StoreStatusProbe($id, $id === 2 ? 1 : 0));
}
Conductor::dispatch(new OrdinaryJob(), 'io');
$worker->runOnce(4);
checkOrder(OrdinaryJob::$serial && $q->size('io') === 1, 'only failed store remains');
$worker->runOnce(4);
$history = StoreStatusProbe::$history;
checkOrder(count($history[1]) === 1 && count($history[3]) === 1 && count($history[2]) === 2, 'independent retries');
checkOrder($history[2][0][0] === $history[2][1][0] && $history[2][1][1] === 2, 'UUID and attempts');
checkOrder(count(array_unique(array_column([$history[1][0], $history[2][0], $history[3][0]], 0))) === 3, 'independent UUIDs');
Conductor::dispatch(new StoreStatusProbe(4, 3));
Conductor::dispatch(new StoreStatusProbe(5));
for ($i = 0; $i < 3; ++$i) {
    $worker->runOnce(4);
}
checkOrder(StoreStatusProbe::$failedStores === [4] && count(StoreStatusProbe::$history[5]) === 1
    && count($handler->reported) === 4 && $q->size('io') === 0, 'terminal failure isolated');
echo "Independent Redis retries and failures passed\n";

// Exercise the registered daemon, including a non-matching head and a retry.
$app->instance('env', 'production');
$app->instance('log', new class extends Psr\Log\NullLogger {
    public function driver() { return $this; }
});
$daemon = $app['queue.worker'];
checkOrder($daemon instanceof Robin6750\LaravelConductor\Queue\IoWorker, 'registered daemon');
$daemon->setCache($cache->store());
config(['conductor.resource_budget' => false, 'conductor.coroutine_slots' => 4]);
StoreStatusProbe::$peak = 0;
OrdinaryJob::$serial = false;
foreach (range(21, 25) as $id) {
    $probe = new StoreStatusProbe($id, $id === 22 ? 1 : 0);
    $probe->timeout = 120;
    Robin6750\LaravelConductor\Services\QueueSmartDispatch::dispatch($probe);
}
Conductor::dispatch(new OrdinaryJob(), 'io');
$counts = Robin6750\LaravelConductor\Services\QueueSmartDispatch::reconcile();
checkOrder($counts['io']['real_length'] === 6, 'reconcile reads actual Redis depth');
$app['events']->listen(Illuminate\Queue\Events\Looping::class, function () use ($daemon, $q) {
    if (!$q->size('io')) {
        $daemon->shouldQuit = true;
    }
});
$daemon->daemon('redis', 'io', new Illuminate\Queue\WorkerOptions(sleep: 0, maxTries: 3, maxTime: 8));
checkOrder(StoreStatusProbe::$peak === 4 && OrdinaryJob::$serial && !$q->size('io'), 'bounded overlap');
foreach (range(21, 25) as $id) {
    checkOrder(count(StoreStatusProbe::$history[$id]) === ($id === 22 ? 2 : 1), 'independent daemon retry');
}
echo "Registered I/O daemon and smart dispatch passed\n";

$report = app(Robin6750\LaravelConductor\Services\QueuePanelMetrics::class)->report(time() + 60);
$row = $report['coroutines'][StoreStatusProbe::class];
checkOrder($row['peak'] === 4 && $row['parallel'] === 1 && $row['scheduled'] === 4, 'actual overlap');
checkOrder($row['serial'] === 2 && $row['reasons']['mismatch'] === 1
    && $row['reasons']['empty'] === 1, 'fallback reasons');
$html = view('conductor::queue-cluster', ['metrics' => $report, 'fleet' => [], 'minutes' => 15])->render();
checkOrder(str_contains($html, '66.7%') && str_contains($html, '队头不匹配'), 'coroutine panel');

$metrics = app(Robin6750\LaravelConductor\Services\QueuePanelMetrics::class);
foreach (['cpu_pressure', 'memory_pressure', 'cpu_missing', 'memory_missing', 'budget', 'unknown'] as $why) {
    $metrics->record('io_sample', [
        'mode' => 'async', 'connection' => 'redis', 'queue' => 'io', 'job_name' => 'BudgetProbe',
        'event_at_ms' => (int) (microtime(true) * 1000), 'sample' => "$why,1,0,1",
    ]);
}
$report = $metrics->report(time() + 60);
checkOrder($report['coroutines']['BudgetProbe']['serial'] === 5, 'bounded reasons incl legacy');
$html = view('conductor::queue-cluster', ['metrics' => $report, 'fleet' => [], 'minutes' => 15])->render();
foreach (['CPU 余量不足', '内存余量不足', 'CPU 采样缺失', '内存采样缺失', '资源限制（旧版）'] as $label) {
    checkOrder(str_contains($html, $label.' 1'), $label);
}

final class BatchProbe implements ShouldQueue, CoroutineSafe
{
    use Queueable, Illuminate\Bus\Batchable;
    public int $timeout = 20;
}
foreach ([Conductor::class, Robin6750\LaravelConductor\Services\QueueSmartDispatch::class] as $dispatcher) {
    $jobs = [new BatchProbe(), new BatchProbe()];
    $batch = $dispatcher::batch($jobs);
    checkOrder($batch->options['queue'] === 'io' && $jobs[1]->queue === 'io', 'marked batch');
    checkOrder($dispatcher::batch([new BatchProbe()], 'critical')->options['queue'] === 'critical', 'explicit');
    checkOrder($dispatcher::batch([new BatchProbe(), new ExampleTask('plain')])->options['queue'] === 'smart-default', 'mixed batch');
    config(['conductor.coroutine_jobs' => false]);
    checkOrder($dispatcher::batch([new BatchProbe()])->options['queue'] === 'smart-default', 'disabled');
    config(['conductor.coroutine_jobs' => true]);
}
checkOrder(Conductor::batchQueue([[new BatchProbe()]]) === 'smart-default', 'chain routing');
echo "Batch routing and coroutine panel passed\n";
