# Independent Redis jobs with CoroutineSafe

**English** · [简体中文](coroutine-jobs.zh-CN.md)

> [!IMPORTANT]
> With Conductor enabled, independent jobs marked `CoroutineSafe` opt into concurrent delivery by default. Audit dependencies and middleware for shared mutable state first.

## Why can one process drain the queue faster?

Imagine four stores waiting for status checks. Each job makes one HTTP request and waits 200 ms for a reply. Ignore local work for a moment.

![One slot waits 800 ms in total. Four slots overlap the same waits in about 200 ms.](coroutine-timeline.svg)

With **one slot**, the process starts B after A receives its response. The four waits add up to 800 ms.

With **four slots**, Swoole suspends A while its `curl_exec()` waits for the network. The same PHP process can send B, C and D. As each response arrives, the corresponding coroutine can resume. The four waits overlap, so the batch takes about 200 ms.

Each API request still takes 200 ms. The gain comes from sending D about 600 ms earlier. Statements within each `handle()` still execute in order. Jobs can finish in a different order.

## Measured throughput

The [integration test](../tests/coroutine-jobs.php) enqueues 12 messages before starting the timer. Each job makes four sequential requests to a local HTTP server that waits 30 ms per request. Both runs use one PHP consumer process.

| Slots per batch | Time to drain 12 jobs | Throughput |
| --- | ---: | ---: |
| 1 | 1,640.3 ms | 7.3 jobs/s |
| 4 | 625.5 ms | 19.2 jobs/s |

This local run delivered **2.62× the throughput**. The timer excludes dispatch, so these figures cannot predict production end-to-end P99. If a producer sends ten jobs every ten seconds and the worker already drains each batch before the next arrives, extra slots will leave long-term throughput unchanged.

### When more slots stop helping

Only native cURL waits yield here. PHP computation, synchronous PDO calls and Redis commands still occupy the process. A slow request also holds up the next batch. If A, B and C finish in 100 ms but D takes two seconds, all four slots must wait until the batch ends before accepting more work.

Try one, two and four slots against the same backlog. Compare successful jobs per second, queue wait and end-to-end P99. Prefer the smaller setting when throughput levels off.

## Why can a mixed job keep its existing handle() method?

**The worker can overlap HTTP waits with work from other jobs. It selects a transport hook, with no per-URL or per-line controls.** [CoroutineSafe](../src/CoroutineSafe.php) is an empty interface. It tells the consumer that this job may interleave with others. It never inspects or rewrites your PHP code.

Consider a job that reads a store, fetches its status through Laravel’s HTTP client, normalizes the response and writes it back. This example uses the local fixture below and assumes a `stores` table with `id` and `status` columns. Each message handles a different store. If your existing handler already looks like this, import and implement the marker to try it.

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Robin6750\LaravelConductor\CoroutineSafe;

class CheckStatus implements ShouldQueue, CoroutineSafe
{
    public int $timeout = 30;

    use \Illuminate\Bus\Queueable;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        $store = DB::table('stores')->where('id', $this->id)->first();
        if (!$store) {
            return;
        }

        $response = Http::timeout(3)
            ->get('http://127.0.0.1:18771/status', ['store' => $store->id])
            ->throw();

        $status = strtolower(trim($response->body()));
        DB::table('stores')->where('id', $store->id)->update(['status' => $status]);
    }
}
```

### Which steps yield?

Consider a hypothetical 500 ms job. These durations illustrate how to estimate the share of time spent waiting. They are separate from the benchmark above.

| Step | Duration | Can another job run in this process during the step? |
| --- | ---: | --- |
| Eloquent or synchronous PDO query | 20 ms | No |
| Network wait through a supported native cURL call | 450 ms | Yes |
| Parse the response and compute the result in PHP | 20 ms | No |
| Synchronous database write | 10 ms | No |

Four serial jobs take about two seconds. Suppose all four are ready and each sends its request immediately after its query. Their waits begin at 20, 40, 60 and 80 ms. The first response arrives at 470 ms. Each job then needs 30 ms to process and write its result. In this idealized case the batch finishes at about 590 ms. Network timing, synchronous work and scheduling overhead affect the actual duration.

```text
Http::get() / Http::post() / SDK
  → Guzzle CurlHandler
  → curl_exec()
  → SWOOLE_HOOK_NATIVE_CURL
  → suspend this job → run other ready jobs → resume at the original call
```

Direct native cURL calls can yield too. With Guzzle, check the selected handler. An SDK that uses PHP streams or a custom blocking transport bypasses this hook.

### Where does the request pause?

The [experimental worker](../src/Experimental/CoroutineWorker.php) runs each eligible delivery in its own coroutine. The scheduler enables only `SWOOLE_HOOK_NATIVE_CURL`. When Laravel’s HTTP client uses a supported native cURL call through Guzzle, Swoole can suspend the coroutine while it waits for the network. It preserves the call stack and local variables and lets another runnable coroutine proceed. When the response arrives, the original coroutine resumes at the suspended call and receives its own result. Your handler reads the return value as usual, without an explicit `await` or callback.

| Step | Store A | Store B |
| --- | --- | --- |
| 1 | Read the database, send the HTTP request and yield | Ready to run |
| 2 | Wait for the response | Read the database, send the HTTP request and yield |
| 3 | Still waiting | Suppose B replies first. Normalize, write and acknowledge B |
| 4 | Receive the response, normalize, write and acknowledge A | Done |

The process can run B’s SQL while A waits for HTTP. **Synchronous SQL still blocks the whole process.** If A’s response arrives during B’s query, A must wait for PHP to regain control.

**How do you verify overlap?** Log the start and finish of each store request on the local server. In a separate SQLite test of the mixed job above, we used one PHP consumer, four slots and four local fixture processes listening on ports 18771 through 18774, one per store. Each waited 150 ms before returning a distinct status for each store. All four requests reached the server before it sent the first response. The worker acknowledged all four messages and each row received the correct result. We also saw serial responses when retesting with one PHP development server port. Use separate ports to isolate the overlap check. This check is separate from the 12-job benchmark.

### Can I select individual HTTP calls?

- **Across jobs.** More than one message must be runnable in the process. Compatible cURL calls inside SDKs and middleware can also yield. Verify the actual transport. The `Http::` facade alone does not guarantee overlap with a custom handler, PHP streams or another blocking client.
- **Within one job.** Two consecutive calls to `get(A)` and `get(B)` still run in sequence. If they are independent and you need one combined result, explicitly list the operations in a [CoroutineIoJob](../src/CoroutineIoJob.php). For separate retries, dispatch two messages.
- **Only one section may interleave.** Extract that section into an independent job or keep the original job serial. There is no per-request switch. Avoid changing runtime hooks while coroutines share a process.

> [!WARNING]
> Never hold a transaction or row lock on a shared connection across an HTTP wait. If A sets a global tenant and yields, B can overwrite it. Local variables survive a suspension, but facades, singletons and static state remain shared. Review middleware and dependencies before opting in. Leave the job unmarked if you cannot isolate that state.

### Counterexample: waiting for HTTP while holding a row lock

Leave this job unmarked.

```php
DB::transaction(function () {
    $store = DB::table('stores')->where('id', $this->id)->lockForUpdate()->first();
    if (!$store) {
        return;
    }

    $response = Http::timeout(3)
        ->get('http://127.0.0.1:18771/status', ['store' => $store->id])
        ->throw();
    DB::table('stores')->where('id', $store->id)->update(['status' => $response->body()]);
});
```

The transaction stays open while the request is suspended. Another job could reuse the connection. If the business rules allow it, read the record and its version, perform HTTP outside the transaction, then update only if the version still matches. On a conflict, reload and decide whether to retry. If the lock must span the request, keep the job serial.

## Choose the retry boundary

| Requirement | API | On failure |
| --- | --- | --- |
| Confirm and retry each store independently | One `CoroutineSafe` job per store | Only the failed message follows its retry policy |
| Combine several requests into one result | Extend `CoroutineIoJob` | Laravel retries the whole job |
| Preserve the order of updates to a record | `Conductor::dispatchOrdered()` | Ordered queue rules apply and the worker processes these jobs serially |

## Continuous delivery and concurrency

Run `conductor:work` or `php artisan queue:work redis --queue=io`. Automatic routing sends marked jobs to `io`. Explicit destinations take precedence. Use the Conductor Redis connector, Swoole native cURL hooks and pcntl. Laravel processes jobs serially when the runtime lacks these capabilities. To roll back, set `CONDUCTOR_COROUTINE_JOBS=false`, refresh configuration and restart workers.

`CONDUCTOR_COROUTINE_SLOTS` caps each process at 4 jobs by default (1–32). With `CONDUCTOR_RESOURCE_BUDGET=true`, each batch uses WorkerBudget. It measures headroom below 85% of CPU quota and 75% of the memory limit. Each reserve unit defaults to 0.1 cores and 128 MiB. Two available units allow the full cap, one halves it and zero forces serial delivery. A missing sample for a known limit forces serial execution. Unbounded dimensions impose no constraint. Processes share headroom, so this is a per-process estimate.

[IoWorker](../src/Queue/IoWorker.php) reserves consecutive plaintext deliveries of the same class with the same explicit timeout (1–120 seconds). It stops at a different or ordered message without waiting to fill the batch. Each delivery has its own acknowledgement and retry. A process timeout interrupts all remaining jobs. Unacknowledged messages become eligible again when their 180-second reservations expire. Make external writes idempotent. At a fixed process count, compare successful throughput, P99, retries and memory at 1, 2, 4 and 8 slots. Choose the smallest cap that meets your target.

## Connection pools

The default hook covers native cURL. To overlap Eloquent queries, add the following to `config/conductor.php` for audited `CoroutineSafe` classes. Set `CONDUCTOR_CONNECTION_POOLS=true`, refresh configuration and restart workers. Test in isolation first. This integration targets Conductor's `--queue=io` daemon, Laravel 8, mysqlnd, single-endpoint MySQL and standalone PhpRedis. Incompatible runtimes or pre-resolved managers skip installation. Access to unlisted databases, read/write splitting or Redis Cluster inside pooled jobs throws an exception.

```php
'connection_pools' => [
    'enabled' => env('CONDUCTOR_CONNECTION_POOLS', false),
    'jobs' => [CheckStatus::class],
    'databases' => ['mysql'],
    'mysql' => 2,
    'redis' => 4,
    'wait_seconds' => 2,
    'idle_seconds' => 60,
],
```

Each process can open two connections per MySQL name. Each Redis name gets separate application and queue pools of up to four connections each. The Redis limit also caps coroutine width. Multiply by the maximum process count and rollout pod count, then allow for unpooled connections. A checkout timeout raises an exception subject to Laravel retries. Idle sockets expire on subsequent worker loops and checkouts.

Each message owns its Eloquent wrappers, transaction callbacks and Redis sessions. Laravel HTTP's `RequestSending` event returns idle MySQL sessions before the request. The next query borrows again. Other clients can call `Robin6750\LaravelConductor\Pool\JobScope::releaseIdle()` at a safe boundary. Active transactions stay pinned. Cleanup rolls back unfinished transactions and discards uncertain sessions. Queue acknowledgements use a separate Redis pool.

Select jobs with fixed connection settings, short transactions and ordinary queries. The TCP hook also affects other TCP clients in the process. Never retain clients, native PDO handles, statements, locks or cursors across jobs. Avoid session variables, temporary tables, stored routines, dynamic tenants and nested coroutines. The allowlist is an explicit safety contract. The worker cannot detect every kind of session state.

The cluster panel shows pool counters after a heartbeat. Wait P99 takes the maximum per-process P99 over the latest 256 successful checkouts. Timeouts are counted separately. Disable the pool flag, refresh config and restart to retain only cURL concurrency.

For the integration test, use disposable loopback-only Redis on port 6379 and MySQL with a fresh `conductor_test` database and the fixture credentials in `tests/integration.php`. Start the local HTTP fixture and create the isolated Redis socket marker as described below. Run `php tests/integration.php --pools --queue=io` with `CONDUCTOR_TEST_SOCKET` set.

## Run a single batch in isolation

With `conductor.coroutine_jobs` enabled in the testing environment, Conductor routes marked jobs to `io` unless a queue was supplied. Run `Experimental\CoroutineWorker::runOnce(4)` on a dedicated nonblocking Redis queue to consume up to four messages. The test runner wires this up. Each message goes through Laravel's worker separately. Ordinary, ordered and encrypted messages run serially.

Use the `CheckStatus` job defined above in a fresh Laravel test application configured with a dedicated Redis database and `block_for` set to `null`. Keep other consumers off this test queue.

```php
use Robin6750\LaravelConductor\Conductor;
use Robin6750\LaravelConductor\Experimental\CoroutineWorker;

config(['conductor.coroutine_jobs' => true]);

foreach (range(1, 4) as $id) {
    Conductor::dispatch(new CheckStatus($id));
}

$consumer = new CoroutineWorker(app('queue')->connection('redis'), app('queue.worker'));
$processed = $consumer->runOnce(4);
```

The worker reserves up to 32 messages per call. It stops reserving at the first ineligible message, drains outstanding coroutines, then processes that message serially. It returns the number of messages attempted. Only native cURL waits overlap. The next batch starts when you call `runOnce` again.

The [worker](../src/Experimental/CoroutineWorker.php) calls Laravel’s `Worker::process()` once per message. If B fails, A, C and D can acknowledge independently. A retry keeps B’s UUID and increments its attempt count. The return value includes failed attempts. The `CONDUCTOR_IO_CONCURRENCY` setting controls operations inside a `CoroutineIoJob` only.

## Reproduce

Use a disposable Linux container with networking disabled except for loopback, the package dependencies, SQLite, PhpRedis, Swoole 6 with native cURL hooks, pcntl and POSIX. Use only the isolated Redis socket described in the [integration guide](../README.md#tests). Leave the socket and marker in place until the test finishes, then shut down the disposable server. Never point the crash test at an application Redis instance.

```sh
PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:18771 tests/fixtures/store-http.php
```

In another shell inside the same container run the following command after setting `dir` to the same socket directory.

```sh
CONDUCTOR_TEST_SOCKET="$dir/redis.sock" php tests/integration.php --coroutine-jobs
```

The suite compares serial and four-slot processing, checks individual UUIDs, retries and terminal failure, and kills a disposable worker after one sibling has acknowledged its message. It advances the Laravel test clock to recover the remaining reservation.

## Boundaries

- Only native cURL calls yield in this experiment. Never enable all runtime hooks on a shared Laravel application.
- Each marked message has a fresh handler resolver. Global helpers, facades, event listeners and PHP statics remain process-wide. Avoid shared mutable request, transaction, auth or tenant state. Process CPU and heap deltas are suppressed during coroutine execution.
- The worker calls Laravel's process method. It does not implement daemon signals, independent hard timeouts, lease renewal or per-slot memory recycling. Keep HTTP timeouts and the whole processing window below Redis retry_after. A crash after an external write can replay it, so require idempotency.
- Do not mark an existing job for deployment until the real HTTP middleware, database usage and downstream retry behavior have passed isolation tests.

## Batch routing and observed concurrency

With coroutine jobs enabled, a nonempty flat batch of `CoroutineSafe` jobs goes to `io` when you omit the queue. Mixed batches and nested chains keep the default queue. An explicit queue always wins. Laravel still manages batch completion and per-job retries.

The cluster dashboard counts eligible attempts, including retries, in closed minutes. A scheduler hit means the job entered Swoole. An overlapping batch had at least two unfinished jobs in one process at the same time. Slot fill divides reserved jobs by available slots across decisions, including serial fallbacks. Check the fallback reasons before raising concurrency. A process that dies before reporting its scheduled batch leaves no sample.
