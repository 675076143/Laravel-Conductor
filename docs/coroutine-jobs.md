# Independent Redis jobs with CoroutineSafe

This experiment is restricted to a dedicated Laravel testing process. It is separate from the production worker and from `CoroutineIoJob`, which runs multiple operations inside one delivery.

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

## Reproduce

Use a disposable Linux container with networking disabled except for loopback, the package dependencies, SQLite, PhpRedis, Swoole 6 with native cURL hooks, pcntl and POSIX. Use only the isolated Redis socket described in the [integration guide](../README.md#tests). Never point the crash test at an application Redis instance.

```sh
PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:18771 tests/fixtures/store-http.php
```

In another shell inside the same container run the following command with the isolated socket path.

```sh
CONDUCTOR_TEST_SOCKET="$dir/redis.sock" php tests/integration.php --coroutine-jobs
```

The suite compares serial and four-slot processing, checks individual UUIDs, retries and terminal failure, and kills a disposable worker after one sibling has acknowledged its message. It advances the Laravel test clock to recover the remaining reservation.

## Boundaries

- Only native cURL calls yield in this experiment. Never enable all runtime hooks on a shared Laravel application.
- Each marked message has a fresh handler resolver. Global helpers, facades, event listeners and PHP statics remain process-wide. Avoid shared mutable request, transaction, auth or tenant state. Process CPU and heap deltas are suppressed during coroutine execution.
- The worker calls Laravel's process method. It does not implement daemon signals, independent hard timeouts, lease renewal or per-slot memory recycling. Keep HTTP timeouts and the whole processing window below Redis retry_after. A crash after an external write can replay it, so require idempotency.
- Do not mark an existing job for deployment until the real HTTP middleware, database usage and downstream retry behavior have passed isolation tests.
