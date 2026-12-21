<?php

use Robin6750\LaravelConductor\Conductor;
use Robin6750\LaravelConductor\ConductorServiceProvider;
use Robin6750\LaravelConductor\Http\MetricsController;
use Robin6750\LaravelConductor\Models\JobProfile;
use Robin6750\LaravelConductor\Services\QueuePodRecommendations as Pods;
use Robin6750\LaravelConductor\Services\OrderedQueueMonitor;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Http\Request;

require dirname(__DIR__).'/vendor/autoload.php';

final class ExampleTask implements Illuminate\Contracts\Queue\ShouldQueue
{
    use Illuminate\Bus\Queueable, Illuminate\Bus\Batchable;

    public function __construct(public string $name) {}
    public function handle(): void {}
}

$socket = getenv('CONDUCTOR_TEST_SOCKET');
if (!$socket || !is_file(dirname($socket).'/isolated-test')) {
    throw new RuntimeException('Set CONDUCTOR_TEST_SOCKET to an isolated Redis socket with a sibling isolated-test marker.');
}
$prefix = 'test:'.bin2hex(random_bytes(8)).':';
$legacy = in_array('--legacy-storage', $argv, true);
$settings = $legacy ? [
    'ordered_prefix' => 'smart_ordered', 'profile_table' => 'job_profiles',
    'decision_prefix' => 'job_queue_decision', 'panel_prefix' => 'queue-panel',
    'failure_prefix' => 'previous:failures', 'path' => 'smart-queue', 'route_name' => 'smart-queue',
] : [];
$app = new Application(dirname(__DIR__));
Facade::setFacadeApplication($app);
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['name' => 'Demo', 'env' => 'testing', 'locale' => 'en', 'fallback_locale' => 'en'],
    'conductor' => ['enabled' => true, 'middleware' => []] + $settings,
    'database' => [
        'default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']],
        'redis' => ['client' => 'phpredis', 'options' => ['prefix' => $prefix],
            'default' => ['host' => $socket, 'port' => 0, 'database' => 0]],
    ],
    'queue' => ['default' => 'redis', 'connections' => ['redis' => [
        'driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 60,
    ]]],
    'cache' => ['default' => 'array', 'prefix' => 'test:', 'stores' => [
        'array' => ['driver' => 'array'], 'redis' => ['driver' => 'redis', 'connection' => 'default'],
    ]],
    'view' => ['paths' => [], 'compiled' => sys_get_temp_dir()],
    'session' => ['driver' => 'array', 'lifetime' => 60],
]));
$app->instance('request', Request::create('/conductor'));
$app->instance('log', new Psr\Log\NullLogger());
foreach ([
    Illuminate\Filesystem\FilesystemServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class,
    Illuminate\Redis\RedisServiceProvider::class,
    Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Queue\QueueServiceProvider::class,
    Illuminate\Bus\BusServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class,
    Illuminate\View\ViewServiceProvider::class,
    Illuminate\Session\SessionServiceProvider::class,
    Illuminate\Pagination\PaginationServiceProvider::class,
    ConductorServiceProvider::class,
] as $provider) {
    $app->register($provider);
}
$app->boot();
$app['router']->getRoutes()->refreshNameLookups();
(require glob(dirname(__DIR__).'/database/migrations/*.php')[0])->up();
if ($legacy) {
    Illuminate\Support\Facades\Schema::rename('conductor_job_profiles', 'job_profiles');
}
checkOrder(!class_exists('Laravel\\Horizon\\RedisQueue'), 'Run this suite without Horizon installed');
$failures = app(\Robin6750\LaravelConductor\Services\QueueFailures::class);
$q = $app['queue']->connection('redis');
$redis = $app['redis']->connection();
$cache = $app['cache'];
function checkOrder($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function take($q, $name, $queue = 'io') {
    $job = $q->pop($queue);
    checkOrder($job && unserialize($job->payload()['data']['command'])->name === $name, $name);
    return $job;
}
foreach (['a','b','c','order1','order2','d','e','f','order3','g'] as $name) {
    $command = new ExampleTask($name);
    if (str_starts_with($name, 'order')) {
        Conductor::dispatchOrdered($command, 'group', $name === 'order3' ? 'critical' : 'io');
    } else {
        $q->push($command, '', 'io');
    }
}
foreach (['a','b','c'] as $name) {
    take($q, $name)->delete();
}
$x = take($q, 'order1');
$active = OrderedQueueMonitor::page($redis, 1)['rows'][0];
checkOrder($active['state'] === 'running' && $active['count'] === 2 && $active['key'] !== 'group', 'ordered monitoring');
if ($settings) {
    $base = 'smart_ordered:'.hash('sha256', 'group');
    checkOrder($redis->get($base.':head') === $x->payload()['uuid'], 'legacy head');
    checkOrder($redis->llen($base.':waiting') === 2, 'legacy tail');
    checkOrder(!$redis->exists('conductor:ordered:counts'), 'no second FIFO');
}
foreach (['d','e','f','g'] as $name) {
    take($q, $name)->delete();
}
Conductor::dispatchOrdered(new ExampleTask('other'), 'other', 'io');
take($q, 'other')->delete();
checkOrder(!$q->pop('io') && !$q->pop('critical'), 'premature delivery');
$count = fn ($field) => (int) $redis->hget(\Robin6750\LaravelConductor\Queue\OrderedRedis::countsKey(), $prefix.'queues:'.$field);
checkOrder($count('io') === 1 && $count('critical') === 1, 'waiting counts');
$original = $x->payload()['queue_observation']['first_enqueued_at_ms'];
Illuminate\Support\Carbon::setTestNow(now()->addSeconds(15));
$x->release(0);
$x->delete();
$x = take($q, 'order1');
$after = \Robin6750\LaravelConductor\Services\QueueJobContext::describe($x, 'redis');
checkOrder($after['first_enqueued_at_ms'] === $original && $after['enqueued_at_ms'] >= $original + 15000, 'release reset first enqueue');
Illuminate\Support\Carbon::setTestNow();
checkOrder(!$q->pop('io'), 'stale ack');
$x->delete();
$x->delete();
$y = take($q, 'order2');
$y->fail(new RuntimeException('private error detail'));
$y->delete();
$independent = take($q, 'order3', 'critical');
checkOrder(!$count('io:failed'), 'independent failure must not block');
$failedId = $y->payload()['uuid'];
$retryId = $failures->retry($failedId);
checkOrder($retryId && $retryId !== $failedId && !$failures->retry($failedId), 'retry once with new UUID');
checkOrder(!$q->pop('io'), 'manual retry cannot jump ahead of a running successor');
$independent->delete();
take($q, 'order2')->delete();
checkOrder(!$q->pop('critical') && !$q->pop('io') && !$count('io:failed') && !$count('critical') && !$count('io'), 'cleanup');
// Failure cancels only the rest of this submission. Later groups stay intact.
foreach ([0, 1] as $failureIndex) {
    Conductor::dispatchOrdered([
        new ExampleTask('first'), new ExampleTask('second'), new ExampleTask('third'),
    ], 'chain', 'io');
    Conductor::dispatchOrdered([new ExampleTask('next1'), new ExampleTask('next2')], 'chain', 'critical');
    Conductor::dispatchOrdered(new ExampleTask('last'), 'chain', 'io');
    $head = take($q, 'first');
    if ($failureIndex) {
        $head->delete();
        $head = take($q, 'second');
    }
    $head->release(0);
    checkOrder(!$q->pop('critical'), 'release cannot cancel a group');
    $head = take($q, $failureIndex ? 'second' : 'first');
    $head->fail(new RuntimeException('private error detail'));
    $head->delete();
    $head->delete();
    checkOrder(!$q->pop('io') && $count('io') === 1 && $count('critical') === 1, 'cancel only same group');
    $next = take($q, 'next1', 'critical');
    $failedId = $head->payload()['uuid'];
    $retryId = $failures->retry($failedId);
    checkOrder($retryId && $retryId !== $failedId && !$failures->retry($failedId), 'retry once with new UUID');
    checkOrder(!$q->pop('io') && $count('io') === 4 - $failureIndex, 'restore behind existing groups');
    Conductor::dispatchOrdered(new ExampleTask('later'), 'chain', 'critical');
    $next->delete();
    take($q, 'next2', 'critical')->delete();
    take($q, 'last')->delete();
    if (!$failureIndex) {
        take($q, 'first')->delete();
    }
    $again = take($q, 'second');
    $again->fail(new RuntimeException('private error detail'));
    $again->delete();
    checkOrder(!$q->pop('io') && !$count('io'), 'tail paused again');
    take($q, 'later', 'critical')->delete();
    $failedId = $again->payload()['uuid'];
    $retryId = $failures->retry($failedId);
    checkOrder($retryId && $retryId !== $failedId && !$failures->retry($failedId), 'retry once with new UUID');
    $second = take($q, 'second');
    checkOrder(!$q->pop('io'), 'third must wait');
    $second->delete();
    take($q, 'third')->delete();
    checkOrder(!$q->pop('io') && !$q->pop('critical') && !$count('io') && !$count('critical'), 'chain cleanup');
}
Conductor::dispatchOrdered([new ExampleTask('bad'), new ExampleTask('skip')], 'tail', 'io');
$tail = take($q, 'bad');
$tail->markAsFailed();
$tail->delete();
checkOrder(!$count('io') && !$q->pop('io'), 'cancelled tail must drain');
Conductor::dispatchOrdered(new ExampleTask('fresh'), 'tail', 'io');
take($q, 'fresh')->delete();

// Simulate a pre-upgrade payload with no group boundary.
Conductor::dispatchOrdered(new ExampleTask('legacy'), 'legacy', 'io');
$legacy = json_decode($redis->lindex('queues:io', 0), true);
unset($legacy['ordered_group']);
$redis->lset('queues:io', 0, json_encode($legacy));
Conductor::dispatchOrdered(new ExampleTask('behind'), 'legacy', 'io');
$oldHead = take($q, 'legacy');
$oldHead->markAsFailed();
$oldHead->delete();
checkOrder(!$q->pop('io') && $count('io:failed') === 1, 'do not guess legacy group boundaries');
$q->pushRaw($oldHead->getRawBody(), 'io');
take($q, 'legacy')->delete();
take($q, 'behind')->delete();
checkOrder(!$count('io:failed') && !$count('io'), 'legacy recovery');

echo "Independent failure and group cancellation passed\n";

$cache->put(config('conductor.decision_prefix').':'.ExampleTask::class, 'high-memory', 60);
Conductor::dispatchOrdered(new ExampleTask('slow'), 'group');
Conductor::dispatchOrdered(new ExampleTask('next'), 'group', 'io');
$old = take($q, 'slow', 'high-memory');
$redis->zadd('queues:high-memory:reserved', time() - 1, $old->getReservedJob());
$current = take($q, 'slow', 'high-memory');
$old->delete();
$old->release(0);
checkOrder(!$q->pop('io') && !$q->pop('high-memory'), 'expired reservation advanced or requeued');
$current->delete();
take($q, 'next')->delete();
try {
    $q->pushRaw($old->getRawBody(), 'high-memory');
    throw new LogicException('stale raw replay');
} catch (RuntimeException $e) {
    checkOrder(str_contains($e->getMessage(), 'Ordered job rejected'), 'unexpected replay error');
}
echo "Ordered Redis passed\n";

config(['conductor.panel_metrics' => false]);
Conductor::dispatch(new ExampleTask('ordinary-failure'), 'io')->delay(0);
$failed = take($q, 'ordinary-failure');
$failed->fail(new RuntimeException('private error detail'));
$failedId = $failed->payload()['uuid'];
checkOrder($failedId === $failed->getJobId(), 'consistent native job id');
checkOrder($redis->ttl(config('conductor.failure_prefix').':'.$failedId) > 0, 'failure metadata expires');
$recent = $failures->recent(1);
checkOrder(in_array($failedId, array_column($recent['rows'], 'id'), true), 'failure captured without metrics');
checkOrder(!str_contains(json_encode($recent), 'private error detail'), 'redacted failure');
$newId = $failures->retry($failedId);
$replayed = take($q, 'ordinary-failure');
checkOrder($newId && $replayed->payload()['uuid'] === $newId && $replayed->attempts() === 1, 'ordinary retry');
checkOrder(!$failures->retry($failedId) && !$q->pop('io'), 'no duplicate ordinary retry');
$replayed->delete();
$expired = new ExampleTask('expired');
$q->push($expired, '', 'io');
$expiredItem = take($q, 'expired');
$expiredItem->fail(new RuntimeException('expired'));
$redis->del(config('conductor.failure_prefix').':'.$expiredItem->getJobId());
checkOrder(!$failures->retry($expiredItem->getJobId()) && !$q->pop('io'), 'expired failures cannot be retried');
config(['conductor.panel_metrics' => true]);
Conductor::dispatch(new ExampleTask('delayed'), 'io')->delay(45);
checkOrder(!$q->pop('io'), 'delayed task cannot run early');
Illuminate\Support\Carbon::setTestNow(now()->addMinute());
$delayed = take($q, 'delayed');
$observation = $delayed->payload()['queue_observation'];
checkOrder($observation['ready_at_ms'] >= $observation['first_enqueued_at_ms'] + 44000, 'delay timestamps');
$delayed->delete();
Illuminate\Support\Carbon::setTestNow();

$cache->forget(config('conductor.decision_prefix').':'.ExampleTask::class);
Conductor::dispatch(new ExampleTask('ordinary'));
$item = take($q, 'ordinary', 'smart-default');
checkOrder($item->payload()['queue_observation']['smart_route'] === 'auto', 'automatic routing');
$app['events']->dispatch(new Illuminate\Queue\Events\JobProcessing('redis', $item));
$item->fire();
$app['events']->dispatch(new Illuminate\Queue\Events\JobProcessed('redis', $item));
checkOrder(JobProfile::firstOrFail()->success_count === 1, 'profile');
$report = app(\Robin6750\LaravelConductor\Services\QueuePanelMetrics::class)->report(time() + 60);
$summary = $report['groups']['queues']['redis / smart-default'] ?? [];
checkOrder(($summary['done'] ?? 0) === 1 && $summary['runtime_ms']['n'] === 1
    && $summary['end_to_end_ms']['n'] === 1, 'execution and end-to-end histograms');
checkOrder(($report['routes'][ExampleTask::class]['redis / smart-default']['auto'] ?? null) === 1, 'routing map');
$app['events']->dispatch(new Illuminate\Queue\Events\Looping('redis', 'smart-default'));
$batch = Conductor::batch([new ExampleTask('first'), new ExampleTask('second')])->finally(static function () {});
checkOrder($batch->options['queue'] === 'smart-default' && count($batch->options['finally']) === 1, 'batch');
$q->bulk($batch->jobs->all(), '', $batch->options['queue']);
take($q, 'first', 'smart-default')->delete();
take($q, 'second', 'smart-default')->delete();
checkOrder(!$q->pop('smart-default'), 'batch members published once');
$metrics = new MetricsController();
checkOrder($metrics()->status() === 503, 'no snapshot');
$command = $app->make(\Robin6750\LaravelConductor\Console\ObserveQueueSnapshot::class);
$command->setLaravel($app);
$tester = new Symfony\Component\Console\Tester\CommandTester($command);
checkOrder($tester->execute([]) === 0, $tester->getDisplay());
checkOrder(substr_count($metrics()->getContent(), 'conductor_queue_length{') === 6, 'metrics');
$snapshot = cache()->store('redis')->get(config('conductor.panel_prefix').':v1');
checkOrder(is_array($snapshot['metrics']) && is_array($snapshot['fleet']), 'snapshot reports');
checkOrder($snapshot['fleet']['workers'] === 1, 'worker heartbeat');
$snapshot['metrics'] = $report;
cache()->store('redis')->put(config('conductor.panel_prefix').':v1', $snapshot, 180);
foreach (['', '/routing', '/profiles', '/ordered', '/failed'] as $path) {
    $request = Request::create('/'.config('conductor.path').$path);
    $app->instance('request', $request);
    $response = $app['router']->dispatch($request);
    if ($path === '/failed') {
        checkOrder(str_contains($response->getContent(), 'RuntimeException')
            && !str_contains($response->getContent(), 'private error detail'), 'redacted failure page');
    }
    checkOrder($response->status() === 200 && str_contains($response->getContent(), '</html>'), 'dashboard '.$path);
}
$store = cache()->store('redis');
$controls = view('conductor::queue-capacity', ['targets' => [], 'pools' => ['smart-worker' => ['pods' => 2]]])->render();
checkOrder(str_contains($controls, '/capacity/smart-worker'), 'capacity form route');
$capacity = $app['router']->getRoutes()->getByName(config('conductor.route_name').'.capacity');
checkOrder(in_array('can:scaleConductor', $capacity->middleware(), true) && $capacity->methods() === ['POST'], 'protected capacity route');
$pool = 'smart-worker';
$snapshot['fleet']['pools'][$pool]['target'] = 4;
$snapshot['fleet']['pools'][$pool]['extra'] = 0;
Pods::remember($store, $snapshot);
$snapshot['fleet']['instances'] = [
    ['role' => $pool, 'pod' => 'worker-abcd12345-abcde'],
    ['role' => $pool, 'pod' => 'worker-12345abcd-abcde'],
];
$snapshot['fleet'] = Pods::guardRollout($snapshot['fleet']);
checkOrder($snapshot['fleet']['pools'][$pool]['target'] === null, 'suppress rollout overlap');
Pods::remember($store, $snapshot);
checkOrder(Pods::resolve($store, $snapshot, time())[$pool]['target'] === 4, 'hold previous target');
Pods::setFloor($store, $pool, 2, 10, 'qa');
checkOrder(Pods::resolve($store, $snapshot, time())[$pool]['target'] === 4, 'never cap automatic growth');
Pods::setFloor($store, $pool, 7, 15, 'qa');
checkOrder(Pods::resolve($store, [], time() + 901) === [], 'expire both targets');
$snapshot['time'] -= 100;
cache()->store('redis')->put(config('conductor.panel_prefix').':v1', $snapshot, 180);
$body = $metrics()->getContent();
checkOrder(str_contains($body, 'conductor_queue_recommended_pods{') && str_contains($body, '} 7')
    && !str_contains($body, 'conductor_queue_length{'), 'floor without stale queue lengths');
Pods::clearFloor($store, $pool);
checkOrder(str_contains($metrics()->getContent(), '} 4'), 'clear restores fallback');
$store->forget(config('conductor.panel_prefix').':v1:last-target:'.$pool);
checkOrder($metrics()->status() === 503, 'stale metrics');
$cache->forget(config('conductor.decision_prefix').':'.ExampleTask::class);
JobProfile::query()->update(['avg_memory_peak' => 400 * 1024 * 1024]);
Conductor::dispatch(new ExampleTask('memory'));
take($q, 'memory', 'high-memory')->delete();
$cache->forget(config('conductor.decision_prefix').':'.ExampleTask::class);
JobProfile::query()->update(['avg_memory_peak' => 1024, 'avg_duration' => 30]);
Conductor::dispatch(new ExampleTask('slow'));
take($q, 'slow', 'long-running')->delete();
config(['conductor.enabled' => false]);
try {
    Conductor::dispatch(new ExampleTask('disabled'));
    throw new RuntimeException('Disabled dispatch was allowed');
} catch (LogicException $e) {
    checkOrder(str_contains($e->getMessage(), 'Enable Conductor'), 'disabled guard');
}
echo "Conductor integration passed\n";
