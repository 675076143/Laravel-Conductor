# Independent Redis jobs with CoroutineSafe

**English** · [简体中文](coroutine-jobs.zh-CN.md)

> [!IMPORTANT]
> This experiment is off by default. Use a package revision that includes `CoroutineSafe` in an isolated testing process. The production `conductor:work` command does not start this worker.

## Why can one process drain the queue faster?

Imagine four stores waiting for status checks. Each job makes one HTTP request and waits 200 ms for a reply. Ignore local work for a moment.

![One slot waits 800 ms in total. Four slots overlap the same waits in about 200 ms.](coroutine-timeline.svg)

With **one slot**, the process starts B after A receives its response. The four waits add up to 800 ms.

With **four slots**, Swoole suspends A while its `curl_exec()` waits for the network. The same PHP process can send B, C and D. As each response arrives, the corresponding coroutine can resume. The four waits overlap, so the batch takes about 200 ms.

Each API request still takes 200 ms. The gain comes from sending D about 600 ms earlier. Statements within each `handle()` still execute in order. Jobs can finish in a different order.

### Measured throughput

The [integration test](../tests/coroutine-jobs.php) enqueues 12 messages before starting the timer. Each job makes four sequential requests to a local HTTP server that waits 30 ms per request. Both runs use one PHP consumer process.

| Slots per batch | Time to drain 12 jobs | Throughput |
| --- | ---: | ---: |
| 1 | 1,640.3 ms | 7.3 jobs/s |
| 4 | 625.5 ms | 19.2 jobs/s |

This local run delivered **2.62× the throughput**. The timer excludes dispatch, so these figures cannot predict production end-to-end P99. If a producer sends ten jobs every ten seconds and the worker already drains each batch before the next arrives, extra slots will leave long-term throughput unchanged.

### When more slots stop helping

Only native cURL waits yield here. PHP computation, synchronous PDO calls and Redis commands still occupy the process. A slow request also holds up the next batch. If A, B and C finish in 100 ms but D takes two seconds, all four slots must wait until the batch ends before accepting more work.

Try one, two and four slots against the same backlog. Compare successful jobs per second, queue wait and end-to-end P99. Prefer the smaller setting when throughput levels off.

## Choose the retry boundary

| Requirement | API | On failure |
| --- | --- | --- |
| Confirm and retry each store independently | One `CoroutineSafe` job per store | Only the failed message follows its retry policy |
| Combine several requests into one result | Extend `CoroutineIoJob` | Laravel retries the whole job |
| Preserve the order of updates to a record | `Conductor::dispatchOrdered()` | Ordered queue rules apply and the worker processes these jobs serially |

## Mark an eligible job

Check the handler, middleware and dependencies for shared mutable state before adding the marker.

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Robin6750\LaravelConductor\CoroutineSafe;

class CheckStatus implements ShouldQueue, CoroutineSafe
{
    use \Illuminate\Bus\Queueable;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        // Existing synchronous HTTP code with explicit timeouts.
    }
}
```

With `conductor.coroutine_jobs` enabled in the testing environment, Conductor routes marked jobs to `io` unless a queue was supplied. Run `Experimental\CoroutineWorker::runOnce(4)` on a dedicated nonblocking Redis queue to consume up to four messages. The test runner wires this up. Each message goes through Laravel's worker separately. Ordinary, ordered and encrypted messages run serially. No daemon or production activation is registered.

### Run a single batch

Use a fresh Laravel test application configured with a dedicated Redis database and `block_for` set to `null`. Keep other consumers off this test queue.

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
