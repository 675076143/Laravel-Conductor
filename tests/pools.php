<?php

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Robin6750\LaravelConductor\CoroutineSafe;
use Robin6750\LaravelConductor\Pool\JobScope;
use Robin6750\LaravelConductor\Pool\PoolRuntime;
use Swoole\Coroutine;

class PoolRow extends Model
{
    protected $table = 'pool_rows';
}

final class PoolProbe implements CoroutineSafe, ShouldQueue
{
    use Queueable, InteractsWithQueue;
    public int $timeout = 10;
    public static array $commits = [];
    public static array $done = [];
    public static array $attemptsById = [];
    public static array $mysql = [];
    public static array $clients = [];

    public function __construct(public int $id) {}

    public function handle(): void
    {
        $id = $this->id;
        self::$attemptsById[$id][] = $this->attempts();
        checkOrder(JobScope::current() && DB::transactionLevel() === 0, 'scope exists and clean');
        $cache = Redis::connection('cache');
        $raw = (new ReflectionProperty($cache, 'client'))->getValue($cache);
        checkOrder(!$raw->getPersistentID(), 'no persistent Redis socket');
        $cache->setex("probe-$id", 30, $id);
        self::$clients[] = $raw->client('ID');
        $builder = PoolRow::query()->whereKey($id);
        $builder->count();
        (new Illuminate\Http\Client\Factory(app('events')))->timeout(2)->get('http://127.0.0.1:18771/fixture')->throw();
        checkOrder(DB::connection()->getRawPdo() instanceof Closure, 'idle socket released before HTTP');
        checkOrder(DB::getDefaultConnection() === 'mysql', 'default database isolation');
        DB::beginTransaction();
        if ($id === 5) {
            checkOrder(DB::selectOne('select @conductor_test as probe')->probe === null, 'no session state bleed');
        }
        $cid = DB::selectOne('SELECT CONNECTION_ID() id')->id;
        self::$mysql[] = $cid;
        app('db.transactions')->addCallback(static function () use ($id) {
            self::$commits[] = $id;
        });
        DB::table('pool_rows')->insert(['id' => $id]);
        JobScope::releaseIdle();
        $row = $builder->selectRaw('id, CONNECTION_ID() cid, SLEEP(0.05) as waited')->first();
        checkOrder($row->cid == $cid && $row->id === $id, 'builder and transaction use one session');
        checkOrder((int) $cache->get("probe-$id") === $id, 'Redis state');
        if ($id === 2 && $this->attempts() === 1) {
            Redis::connection()->multi();
            throw new LogicException('retry fixture');
        }
        if ($id === 1) {
            DB::statement('SET @conductor_test = 1');
        }
        if ($id === 3) {
            DB::rollBack();
        } else {
            DB::commit();
        }
        self::$done[] = $id;
    }
}

checkOrder(PoolRuntime::supports(PoolProbe::class), 'pool runtime installed');
checkOrder(!PoolRuntime::supports(ExampleTask::class), 'non-listed classes opted out');
$app->instance('log', new class extends Psr\Log\NullLogger {
    public function driver() { return $this; }
});
$app->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, new class($app) extends Illuminate\Foundation\Exceptions\Handler {
    public function report(Throwable $e)
    {
        if ($e->getMessage() !== 'retry fixture') {
            throw $e;
        }
    }
});
DB::setDefaultConnection('mysql');
DB::statement('CREATE TABLE pool_rows (id INT PRIMARY KEY)');
$daemon = $app['queue.worker'];
$daemon->setCache($cache->store());
foreach (range(1, 7) as $id) {
    $q->push(new PoolProbe($id), '', 'io');
}
$app['events']->listen(Illuminate\Queue\Events\Looping::class, function () use ($daemon, $q) {
    if (!$q->size('io')) {
        $daemon->shouldQuit = true;
    }
});
$daemon->daemon('redis', 'io', new Illuminate\Queue\WorkerOptions(sleep: 0, maxTries: 3, maxTime: 8));
sort(PoolProbe::$commits);
sort(PoolProbe::$done);
checkOrder(PoolProbe::$done === range(1, 7) && PoolProbe::$attemptsById[2] === [1, 2], 'independent retry');
checkOrder(PoolProbe::$commits === [1, 2, 4, 5, 6, 7] && PoolRow::count() === 6, 'transaction callbacks and rollback');
$stats = JobScope::stats();
echo json_encode($stats), "\n";
checkOrder($stats['mysql / mysql']['peak'] === 2 && $stats['mysql / mysql']['busy'] === 0, 'bounded MySQL');
checkOrder(count(array_unique(PoolProbe::$clients)) === 4, 'physical Redis reuse');
checkOrder($stats['redis / default']['discarded'] === 1 && $q->size('io') === 0, 'MULTI isolated from ACK');
$fleet = new Robin6750\LaravelConductor\Services\QueueFleet();
config(['conductor.panel_metrics' => true, 'conductor.metrics_connection' => 'default']);
$event = new Illuminate\Queue\Events\Looping('redis', 'io');
// Simulate the next heartbeat interval without sleeping through the idle TTL.
(new ReflectionProperty($fleet, 'next'))->setValue(null, 0);
$fleet::heartbeat($event);
$snapshot = $fleet->snapshot([], []);
checkOrder($snapshot['connection_pools']['mysql / mysql']['peak'] === 2, 'dashboard snapshot');

$pool = new Robin6750\LaravelConductor\Pool\ConnectionPool(1, .02, 2);
$scheduler = new Coroutine\Scheduler();
$scheduler->add(static function () use ($pool) {
    $object = $pool->borrow(static fn () => new stdClass);
    try {
        $pool->borrow(static fn () => new stdClass);
        throw new LogicException('missing pool timeout');
    } catch (RuntimeException $error) {
        checkOrder($pool->stats()['timeouts'] === 1, 'wait timeout');
    }
    $pool->giveBack(null);
    try {
        $pool->borrow(static fn () => throw new LogicException('connect failure'));
    } catch (LogicException) {
        checkOrder($pool->stats()['busy'] === 0, 'failed open does not leak capacity');
    }
});
$scheduler->start();
sleep(2);
JobScope::prune();
checkOrder(!array_sum(array_column(JobScope::stats(), 'idle')), 'idle cleanup');
echo "Connection pools passed\n";
