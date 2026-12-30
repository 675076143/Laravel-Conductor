# 🎛️ Laravel Conductor

[![Packagist](https://img.shields.io/packagist/v/robin6750/laravel-conductor?include_prereleases&color=6756cf&logo=packagist)](https://packagist.org/packages/robin6750/laravel-conductor)
![PHP](https://img.shields.io/badge/PHP-%5E8.1-5865a5?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-%5E8.83.29-ff4438?logo=laravel&logoColor=white)
![Redis](https://img.shields.io/badge/Redis-PhpRedis-bb3244?logo=redis&logoColor=white)

**English** · [简体中文](README.zh-CN.md)

**Share workers across jobs. Keep updates to the same record in order.**

Laravel Conductor routes Redis jobs by runtime and memory use, coordinates ordered work across pods, and shows queue demand alongside worker capacity. It runs Laravel’s native `queue:work` processes and works without Horizon.

![Job routing from dispatch to shared worker pools](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/dispatch.png)

**Get started** · [Why not Horizon?](#why-not-horizon) · [Installation](#installation) · [Dispatching](#dispatching) · [Dashboard](#dashboard)<br>
**How it works** · [Shared queues](#queues) · [Job profiles](#profiles) · [Ordered jobs](#ordered) · [Coroutine throughput](docs/coroutine-jobs.md)<br>
**Operations** · [Kubernetes](#scaling) · [CPU spikes](#cpu) · [Retries](#failures) · [Migration](#migration) · [Tests](#tests) · [Roadmap](ROADMAP.md)

## 💡 Introduction

A report that takes minutes to generate can leave receipts waiting behind it. Giving every job its own queue solves that problem at first. As a monolith grows, dozens of idle PHP workers can end up holding a copy of the application in memory.

Let Conductor route short jobs automatically. If you already know a job needs a longer timeout, choose its queue when you dispatch it.

```php
use Robin6750\LaravelConductor\Conductor;

Conductor::dispatch(new SendReceipt($order));
Conductor::dispatch(new ExportReport($report), 'long-running');
```

## Why not Horizon?

[Horizon](https://laravel.com/docs/8.x/horizon) supports multiple servers, shared queues, process balancing and a dashboard. It’s a good fit when your queue layout is stable and you want Laravel to manage workers. Two questions led us to build Conductor for a large Kubernetes deployment.

### Why did a spike in exports also add notification workers?

Horizon balances processes within each supervisor. Kubernetes scales entire pods. With one notification worker per pod, scaling from three pods to eight adds five notification workers even if no one sends another notification.

You can split deployments with either tool. Conductor also uses [job profiles](#profiles) to group similar workloads at dispatch time, records the actual routes and publishes a [replica target](#scaling) for each pool. Kubernetes controls replicas. Optionally, `conductor:work` adjusts process counts inside each pod.

### Why can two workers update the same order?

A limit of one worker per pod still allows three workers across three pods. With [ordered dispatch](#ordered), Redis makes only the first job for each key eligible to run. Other orders can use the remaining workers.

<a id="queues"></a>

## 🧩 Shared queues

Imagine three export queues for orders, products and inventory, each with two workers. If only orders have a backlog, four workers sit idle. When all three exports have similar runtimes, memory needs and downstream limits, route them to `long-running`. All six workers can now pick up orders. You can also reduce capacity when total demand falls.

The dashboard still reports throughput, latency and failures by job. Keep a dedicated Laravel queue for workloads that need tenant isolation or separate concurrency limits.

### Built-in queues

Automatic routing checks the first four rows in order. You can select any of the six queues explicitly.

| Queue | Typical work | Routing rule |
| --- | --- | --- |
| 🚨 `critical` | Time-sensitive alerts | Identifier matches `critical_patterns` |
| 🧠 `high-memory` | Large images or spreadsheets | Weighted peak memory exceeds 300 MiB |
| ⏳ `long-running` | Exports and reports | Weighted runtime exceeds 20 seconds |
| ⚡ `smart-default` | Short or unfamiliar jobs | No eligible profile or earlier match |
| ⚙️ `high-cpu` | Transcoding | Explicit only |
| 🌐 `io` | API calls or file transfers | Explicit only |

The manager launches `high-cpu` workers with `nice -n 10` to lower their scheduling priority. This does not impose a CPU quota. Reserve workers for `critical` to isolate alerts. Limit concurrent `high-memory` workers to control memory use.

<a id="installation"></a>

## 📦 Installation

Requires PHP `^8.1`, Laravel `^8.83.29`, PhpRedis, a relational database, a queue connection named `redis` and a cache store named `redis`. Give each application and environment a separate prefix.

> [!IMPORTANT]
> Laravel 8 has reached end of security support. The tested setup uses PHP 8.3, Laravel 8.83.29, Redis 7 and SQLite. Use a single Redis primary, optionally with replicas. Ordered jobs use multi-key Lua scripts that cannot span Redis Cluster slots.

Install from [Packagist](https://packagist.org/packages/robin6750/laravel-conductor) and commit `composer.lock` so every node runs the same version.

```bash
composer require robin6750/laravel-conductor:^1.0
php artisan vendor:publish --tag=conductor-config
```

### Enable the queue driver

Conductor is disabled by default. Enabling it registers a Redis queue connector. If you run Horizon, read the [migration guide](#migration) first. Apply the following setting to producers, workers, schedulers and web servers.

```dotenv
CONDUCTOR_ENABLED=true
```

Refresh configuration, create the profile table and restart long-lived workers.

```bash
php artisan config:clear
php artisan migrate
```

### Start a worker

For local development, one process can listen to all six queues.

```bash
php artisan queue:work redis --queue=critical,smart-default,io,high-cpu,high-memory,long-running
```

This worker runs one job at a time. In production, run separate workers where isolation matters. Set Redis `retry_after` above the longest worker timeout and allow enough time for graceful shutdown to prevent duplicate processing.

### Configure the dashboard

Define the `viewConductor` and `retryConductor` gates in `AuthServiceProvider`. Viewing requires authentication and authorization by default. Restrict retries to trusted operators.

With `conductor:work`, set `CONDUCTOR_MANAGED_SNAPSHOTS=true` on all managers and remove the scheduled snapshot below. Managers sharing a Redis cache and panel prefix compete once per minute. The winner starts a separate Artisan process within the first 15 seconds of the minute. It times out after 40 seconds. A failed sample is retried next minute. Keep at least one manager running. Existing installations default to scheduler mode.

For scheduler mode, schedule snapshots in `App\Console\Kernel::schedule`. Share a cache that supports atomic locks across scheduler nodes so the cluster takes one snapshot per minute.

```php
$schedule->command('conductor:snapshot')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5);
```

Run `php artisan conductor:snapshot` for an immediate sample, then open `/conductor`.

<a id="dispatching"></a>

## 🚀 Dispatching jobs

Use application jobs that implement `ShouldQueue` and use `Illuminate\Bus\Queueable`.

```php
use Robin6750\LaravelConductor\Conductor;

Conductor::dispatch(new IndexDocument($id));
Conductor::dispatch(new ExportReport($id), 'long-running')->delay(now()->addMinute());
Conductor::dispatch(new RenderPreview($id), 'high-memory')->afterCommit();
```

An explicit [queue name](#queues) overrides routing for this dispatch. Conductor still collects profile samples.

<a id="profiles"></a>

## 📊 Job profiles

`Conductor::dispatch` attaches `ProfileJob` middleware. It records runtime, peak memory, successes and failures in `conductor_job_profiles`. Explicit releases do not contribute samples. Pods sharing this table learn from each other.

### How the next queue is selected

1. A new `ExportReport` starts on `smart-default`.
2. Two successful runs take 18 and 30 seconds. The weighted runtime becomes `18 × 0.7 + 30 × 0.3 = 21.6` seconds.
3. Once the routing cache expires, new reports go to `long-running` unless a critical pattern or memory rule takes precedence. Pending reports stay on their original queue.

The first sample initializes each average. Later samples, including failures, contribute 30% of the new value. Routing requires an enabled profile with at least one success. Runtime measures execution only.

> [!NOTE]
> PHP’s `memory_get_peak_usage(true)` may include a previous job’s peak in a long-lived process. It cannot tell you how much memory a specific job added. Profiles do not measure CPU time or I/O wait, so select `high-cpu` and `io` explicitly.

### Identifiers and routing cache

Jobs use their fully qualified class names, listeners use the listener class and notifications use the display name. Command wrappers implementing `Robin6750\LaravelConductor\CommandLabel` use identifiers such as `artisan:reports:export` without trailing arguments.

For one job class with two distinct workloads, define a stable identifier for each.

```php
public function getProfileIdentifier(): string
{
    return self::class.($this->large ? ':large' : ':small');
}
```

Keep the set small. Exclude personal data, tokens and request IDs. The default case-sensitive `critical_patterns` are `Critical`, `Urgent`, `Emergency`, `Alert` and `RealTime`.

Automatic routes are cached per identifier for ten minutes, including the initial `smart-default` decision. Compare predicted and cached routes at `/conductor/profiles` with actual dispatches at `/conductor/routing`.

<a id="ordered"></a>

## 🔗 Ordered jobs

Parse, index and publish a document as a group. Queue a separate preview refresh under the same key.

```php
use Robin6750\LaravelConductor\Conductor;

$key = 'document:'.$id;
Conductor::dispatchOrdered([
    new ParseDocument($id),
    new BuildIndex($id),
    new PublishIndex($id),
], key: $key);
Conductor::dispatchOrdered(new RefreshPreview($id), key: $key);
```

Redis orders jobs by atomic enqueue order. While the head runs, retries or waits for redelivery, later jobs for that key wait. Workers remain free to handle other keys and ordinary jobs.

**The key controls concurrency. The array defines which jobs fail together.** If `BuildIndex` exhausts its attempts, Conductor skips `PublishIndex` and releases `RefreshPreview`. A manual retry appends the failed step and its unfinished group members to the current tail. Successful steps stay complete. Recovery data follows `conductor.failed_minutes`.

Use a single job or a nonempty list. Delays, unique jobs, custom `queue` methods and existing chains are unsupported. Make handlers idempotent. Drain ordered work before removing the driver. Clearing Redis queues directly can strand waiting jobs.

### Parallel batches

For independent work, use `Conductor::batch($jobs)->allowFailures()->dispatch()`. Laravel’s `Batchable` trait and `job_batches` table are required. One batch shares a destination queue.

<a id="scaling"></a>

## ☸️ Scaling on Kubernetes

Suppose exports need eight workers instead of three, while 19 short job types still need only three workers in total. Assume one worker per queue per pod for this example.

| Deployment layout | Before | Peak | Extra workers |
| --- | ---: | ---: | ---: |
| 20 dedicated queues together | 3 × 20 = 60 | 8 × 20 = 160 | 100 |
| Shared short queue alongside exports | 3 × 2 = 6 | 8 × 2 = 16 | 10 |
| Separate short and export deployments | 3 + 3 = 6 | 3 + 8 = 11 | 5 |

In the first layout, 95 of the new workers boot Laravel without helping exports. Starting them together can spike CPU usage. Sharing queues reduces the baseline. Separate deployments allow independent scaling.

Run each command in its own deployment to scale these two queues separately.

```bash
php artisan queue:work redis --queue=smart-default
php artisan queue:work redis --queue=long-running
```

Provide workers for every other possible destination. When migrating, switch producers first and drain ready, delayed and reserved jobs before removing old workers.

### Estimating replicas

Conductor combines worker heartbeats, 15 minutes of arrivals, execution P90 and backlog. For 60 arrivals per minute at three seconds each, new work needs 180 worker-seconds per minute. Clearing 100 pending jobs in ten minutes adds 30 more. At 45 usable seconds per worker per minute, 210 seconds require five workers, or three pods with two workers each.

Queues in one pool scale together, so the largest replica shortfall determines the increase. Elastic pools use a 15-minute peak for scale-down. Fixed pools use 60 minutes. A transient ready or overdue job holds the current elastic sample. Persistent backlog, failures, releases and expired reservations can delay scale-down. Recommendations remove at most one pod at a time and retain at least two.

The default pool is `smart-worker`. For separate deployments, give each a distinct `CONDUCTOR_POOL`. For example, set `CONDUCTOR_POOL=exports` and describe that pool in the collector’s `config/conductor.php`. Here `maxProcesses` describes a per-pod limit. It does not launch workers.

```php
'pools' => [
    'exports' => [
        ['connection' => 'redis', 'queue' => ['long-running'], 'maxProcesses' => 1],
    ],
],
```

### Prometheus and HPA

Protect `/conductor/metrics` with `metrics_middleware` and distinguish environments with `CONDUCTOR_SCOPE`.

| Metric | Meaning |
| --- | --- |
| `conductor_queue_length` | Ready jobs plus overdue delayed jobs. Excludes future jobs, reservations and ordered followers |
| `conductor_queue_pending_jobs` | Ready, delayed and reserved jobs |
| `conductor_queue_snapshot_timestamp_seconds` | Snapshot time in Unix seconds |
| `conductor_queue_recommended_pods` | Total target replicas per pool, including temporary floors |
| `conductor_queue_recommendation_timestamp_seconds` | Time of the recommendation, including retained values |

A target of five with three running pods means add two. Filter by cluster and environment, then use `max` across identical web replicas to avoid counting the same recommendation twice. Configure a metrics adapter and HPA or another controller to act on the metric.

Missing, incomplete or stale snapshots older than 90 seconds suppress queue lengths. During sampling gaps, a valid replica target can persist for ten minutes. With fresh complete samples but insufficient traffic or overlapping rollout heartbeats, it can persist for 45 minutes. Rollout overlap does not inflate demand, and real load can still trigger scale-up. Scrapes and temporary floors do not refresh the original timestamp. Without a valid snapshot, retained target or active floor, the endpoint returns HTTP 503.

### Temporary capacity

Grant `scaleConductor` to operators and retain session authentication, CSRF protection and `viewConductor`. Choose a pool and a floor for 10, 15, 30 or 60 minutes. `conductor.manual_pod_max` defaults to 30.

A floor of eight raises an automatic target of four to eight. If demand grows to ten, the target follows. Cancel the floor or let it expire to return to automatic recommendations.

### Elastic worker pools

Enable `CONDUCTOR_ELASTIC=true` on collectors and workers. Enable dashboard sampling and choose managed snapshots or the scheduler. Share Redis cache and queue prefixes across the cluster. Assign a unique hostname per pod and name the container `smart-worker`. Stop the previous worker groups before starting the manager.

```shell
php artisan conductor:work
```

Run one manager per container. It needs Linux CLI, `pcntl`, `proc_open`, `nice` and writable `storage/framework`.

- The six `process_preview` ranges default to seven workers at startup and 24 at maximum. The manager starts up to two processes every three seconds.
- During bursts, live reservations and execution P90 estimate the concurrency needed within `target_wait_seconds`. Defaults include 15 seconds for `smart-default`, 120 for `long-running` and 60 for `high-memory`. Without enough samples, each waiting job can request a slot. Pods use the same sorted roster to distribute remainders.
- Stale snapshots, overlapping rollouts and unavailable Redis preserve existing targets. New pods begin at their minimum. CPU at 85% of quota or memory at 75% pauses extra growth. At 85% memory the manager steps back toward minimums.
- On shutdown or scale-down, child processes receive `SIGTERM` and finish their current jobs. Allow enough termination grace for the longest job. For fixed capacity, use `php artisan conductor:work --fixed`. If using Supervisor, supervise only the manager with `autorestart=true` and sufficient `stopwaitsecs`.

### How many workers start in each pod?

Elastic mode starts at seven workers and can grow to 24 with the default configuration. Each pod also runs one manager. `--fixed` starts workers in stages until every queue reaches its maximum, 24 workers in total by default. Include overlapping pods in your memory budget during rollouts.

| Queue | Workers per pod | Idle sleep (s) | Tries | Timeout (s) | Memory threshold (MiB) |
| --- | ---: | ---: | ---: | ---: | ---: |
| `smart-default` | 2–15 | 1 | 2 | 120 | 128* |
| `long-running` | 1–4 | 1 | 1 | 900 | 1024 |
| `high-memory` | 1–2 | 1 | 2 | 600 | 4096 |
| `critical` | 1 | 3 | 3 | 60 | 512 |
| `high-cpu` | 1 | 1 | 2 | 300 | 512 |
| `io` | 1 | 1 | 3 | 180 | 256 |

\* These are the Laravel worker options passed by `conductor:work`. For `smart-default`, `--memory` uses `recycle_mb` clamped to 128–512 MiB. Laravel checks this exit threshold between jobs. A running job can exceed it. With the default 900-second timeout for `long-running`, set the Redis connection’s `retry_after` above 900 seconds and check for longer job-level overrides.

[Worker options](src/Services/WorkerPlan.php) · [Process manager](src/Console/Work.php)

### Optional resource controls and I/O concurrency

These features default to off. Merge new keys into published `config/conductor.php`, refresh configuration and restart workers. Enable sampling first and test each control separately in staging.

| Environment variable | Behavior |
| --- | --- |
| `CONDUCTOR_RESOURCE_PROFILES=true` | Shows one sample from the last hour per identifier. Each process writes at most once per minute per identifier to Redis. Requires `getrusage`. CPU includes nested calls, off-CPU time includes scheduling delays, and memory is the signed PHP heap change. |
| `CONDUCTOR_RESOURCE_BUDGET=true` | Staggers elastic managers by 0–2 seconds. Estimates new slots using 0.1 cores and 128 MiB per worker below 85% CPU and 75% memory. Keeps minimums and adds 30 seconds of warm retention before normal scale-down. |
| `CONDUCTOR_ISOLATE_HIGH_MEMORY=true` | Adds `--max-jobs=1` to managed `high-memory` workers. Reduces retained memory at the cost of more starts. |
| `CONDUCTOR_IO_CONCURRENCY=4` | Allows four concurrent operations inside each `CoroutineIoJob` on `io`, capped at 32. |
| `CONDUCTOR_COROUTINE_BUDGET=true` | Defaults to the worker budget switch. For both coroutine modes, each extra slot reserves 0.01 cores and 16 MiB below 85% CPU and 75% memory. Tune `CONDUCTOR_COROUTINE_RESERVE_CORES` and `CONDUCTOR_COROUTINE_RESERVE_MB`. Missing usage for a known quota forces serial execution. The dashboard distinguishes missing samples from CPU and memory pressure for independent jobs. |

Tune `worker_reserve_cores`, `worker_reserve_mb` and `shrink_grace_seconds` in configuration. Dimensions without quotas are skipped. Admission estimates cannot prevent OOMs. Embedded middleware can wrap execution with `JobResources::start()` and `JobResources::finish($start, $identifier)`.

#### Concurrent I/O inside one job

Extend `Robin6750\LaravelConductor\CoroutineIoJob`. Return a list of closures created at runtime from `protected function operations(): array`. Implement `protected function complete(array $results): void` to receive results in input order. `Conductor::dispatch` chooses `io` unless you specify another queue.

This experimental executor uses the Swoole coroutine scheduler. Without Swoole, inside an existing coroutine or at concurrency one, operations run serially. Provide a serial fallback and independent coroutine-aware clients with timeouts. Avoid shared transactions, connections and request state. Blocking calls do not automatically become asynchronous. On failure the executor stops taking new operations, drains those in flight and rethrows. Laravel retries the whole job, so side effects must be idempotent. Ordinary Laravel jobs still run one at a time per process.

#### Concurrent delivery of independent jobs

[Eloquent and Redis pools](docs/coroutine-jobs.md#connection-pools) allow audited jobs to yield during MySQL I/O and release idle sessions before HTTP requests.

[Why can a mixed job keep its existing `handle()` method?](docs/coroutine-jobs.md#why-can-a-mixed-job-keep-its-existing-handle-method) Follow two jobs as they read from SQL, wait for HTTP and write their results.

While A waits for an HTTP response, the same PHP process can start B, C and D. Four independent 200 ms waits can overlap in about 200 ms instead of adding up to 800 ms, ignoring local work. In a separate [12-job benchmark](docs/coroutine-jobs.md#measured-throughput), four slots raised throughput from **7.3 to 19.2 jobs/s**.

![Overlapping HTTP waits in one PHP process](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/coroutine-timeline.svg)

When each HTTP request needs its own retry policy, dispatch one job per request. Implement `Robin6750\LaravelConductor\CoroutineSafe` on each eligible job and keep its synchronous `handle()` method. Each message retains its own UUID, reservation and retry count.

With Conductor enabled, the [daemon](docs/coroutine-jobs.md) accepts up to four matching marked jobs per `io` process by default. Set `CONDUCTOR_COROUTINE_SLOTS` to adjust the cap. Use `Robin6750\LaravelConductor\Services\QueueSmartDispatch` for profile routing, chains, batches and staggered dispatch.

### Preview process changes

Elastic scheduling is off by default. With three pods, a `redis / smart-default` range of `[2, 15]` gives a cluster range of 6–45. Adjust `process_preview` to reflect your deployment. Set it to `[]` to disable simulation when running without the elastic manager.

Each minute the simulation uses 15 minutes of arrivals, execution P90 and a ten-minute backlog clearance goal while allowing for reservations. It shows reclaimable capacity after three low-load minutes. Missing heartbeats, shared processes, gaps and errors can suspend estimates. Simulation alone only writes short-lived observations. It neither starts workers nor changes HPA metrics.

<a id="dashboard"></a>

## 📈 Dashboard

Open `/conductor` to compare arrivals, completions, backlog and latency. The sidebar groups operations, job analysis, resources and task management. Charts cover completed minutes over 5, 15, 30 or 60 minutes. Capacity estimates always use a 15-minute load window.

### Cluster scheduling

Since v1.7.3, each row represents a queue and each column a pod. The number inside a cell shows **online workers / configured maximum**. The fill shows that ratio. A dashed line marks the pod’s share of the cluster target. Orange stripes indicate missing heartbeats. Select a cell to inspect container memory.

A full cell can still have idle workers. Check estimated utilization and pending jobs alongside it. Utilization uses Redis reservations as a proxy. Long jobs may outlive their heartbeat. CPU and memory come from Linux cgroups. Missing samples mean unknown usage.

![Queue water levels across five pods with simulated workloads](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/cluster.png)

In this example, all five `high-cpu` cells show `1/1`, yet only one worker has a reservation. Estimated utilization is 20%. Meanwhile all 14 `long-running` workers are busy and 26 jobs are waiting. Five pods can host up to 20 export workers, so the process target can rise from 14 to 18 while the pod target stays at five.

<a id="cpu"></a>

### Diagnosing CPU spikes

1. **Align timestamps.** Compare container CPU with pod creation times, image revisions and worker counts in the same time zone. If fresh pods spike together with few jobs, measure Laravel boot cost. Starting new children in existing pods also incurs that cost.
2. **Check demand by queue.** Compare arrivals, reservations, runtime P90 and end-to-end P99. Short bursts can finish between snapshots. In application logs, count job starts and distinct active workers by pod and PID in ten-second intervals.
3. **Separate synchronous calls from Redis deliveries.** A Redis batch job that invokes `dispatchSync` for 100 items occupies one worker. Count those calls separately to avoid inflating backlog or adding child runtimes to a parent duration that already includes them.
4. **Verify the bottleneck.** Check CPU quota, throttling and process samples. Wall time includes database and network waits. If profiling confirms a CPU-heavy batch, cap its concurrency in staging and compare peak CPU, time to drain and end-to-end P99 for other queues.

### Queue overview

Execution latency starts when a worker begins processing. End-to-end latency starts at first enqueue and includes waiting, delays and automatic retries. Percentiles are histogram estimates. The screenshots below use simulated workloads from an earlier dashboard release.

![Queue throughput and latency in the Conductor dashboard](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/panel.png)

### Dispatch routes

Compare automatic choices with explicit destinations for each job.

![Jobs routed to shared queues](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/routing.png)

### Job profiles

Compare weighted runtime and peak memory with cached routing decisions.

![Job profiles and cached routes](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/profiles.png)

| Path | What you can inspect |
| --- | --- |
| `/conductor` | Backlog, throughput, latency, memory, pods and scaling |
| `/conductor/routing` | Actual dispatch routes |
| `/conductor/profiles` | Profiles, predicted routes and cached routes |
| `/conductor/failed` | Failed jobs, exceptions and retries |
| `/conductor/ordered` | Head status, waiting count and blocked time by key |
| `/conductor/metrics` | Prometheus exposition |

Ordered keys appear as digests by default. Enable `ordered_labels` only for keys free of sensitive data. Labels persist for seven days.

<a id="failures"></a>

## 🔄 Failures and retries

Conductor listens for Laravel’s `JobFailed` event and records Redis jobs with UUIDs on the `redis` connection, even when dashboard sampling is disabled. Queue Redis stores failure and ordered recovery data for 10,080 minutes (seven days) by default. Plan capacity for large payloads and restrict access.

The list sends summaries only. Operators with retry permission can select a job to inspect saved arguments without loading job classes or fetching models. Common secrets are masked, but custom fields may still contain sensitive data. Encrypted, unsupported or oversized payloads above 512 KiB cannot be expanded.

Inspect arguments before retrying. A confirmed retry removes the original payload. Manual retries use a fresh UUID and reset attempts while preserving the absolute `retryUntil` deadline. Expired jobs cannot be retried. Each record permits one retry claim. If delivery is uncertain, check the new UUID before intervening.

Laravel’s `failed_jobs` store operates independently. Avoid replaying the same failure through `queue:retry` because the two paths do not share deduplication state.

<a id="migration"></a>

## 🔌 Integrating an existing Redis driver

Embedded mode is available from 1.1 for hosts that already use the same ordered protocol and profile schema.

```php
// config/conductor.php
return [
    'enabled' => true,
    'embedded' => true,
    'ordered_prefix' => 'smart_ordered',
    'profile_table' => 'job_profiles',
    'decision_prefix' => 'job_queue_decision',
    'panel_prefix' => 'queue-panel',
    'metrics_connection' => 'queue-panel',
    'route_name' => 'smart-queue',
];
```

By default the host owns routes, authorization, sampling, queue events, custom tables and failure storage. Keep one retry entry point. Implement `OrderedQueue`, use `InteractsWithOrderedQueue` and call `retryOrdered` to preserve UUIDs, groups and reservation tokens. Changing prefixes alone cannot convert an incompatible message format.

Test both directions of a rolling upgrade on isolated Redis. Keep connections, prefixes, queues, key digests and serialized classes compatible. Drain old messages first if compatibility is uncertain.

## Upgrading from 1.2

Update Composer dependencies, refresh configuration and view caches, and restart workers. No new migration is required. Merge optional changes into published configuration.

### Rollouts and retired queues

Since 1.4.1 the dashboard marks overlapping pod generations as a rollout. If nine pods are visible during replacement and the previous target was six, it retains six unless load calls for growth. Elastic pools require five stable minutes with the same pods, or ten with fewer than 30 successful runtime samples. Fixed pools require 15 or 30 minutes. Process count changes alone do not reset the elastic observation window.

After removing a queue from worker configuration, keep observing its old name by connection.

```php
'retired_queues' => ['redis' => ['old-import']],
```

The dashboard expands retired queues with delayed, unacknowledged or ordered work, or sampling errors. This setting never moves or deletes messages.

### Explicit releases

For jobs that deliberately wait on upstream data, list their exact class names.

```php
'deferred_jobs' => [App\Jobs\WaitForReport::class],
```

The default list is empty. Matching explicit releases remain visible but are excluded from capacity calculations. Failures, exception retries, expired reservations, backlog and incomplete details still protect against scale-down.

From 1.4, applications can also configure a queue-wide tolerance.

```php
'ignore_explicit_releases' => true,
'retry_tolerance_percent' => 1,
```

Defaults are `false` and `0`. When enabled, explicit releases alone no longer block scale-down. Exception retries must be strictly below the configured percentage with at least 30 starts. At 1%, one retry in 100 starts still blocks scale-down, while one in 101 passes this check. Unknown releases, missing details, final failures and backlog retain protection. Raw counts remain unchanged.

### Container and process memory

```dotenv
CONDUCTOR_MEMORY_DETAILS=true
CONDUCTOR_RECYCLE_MB=512
```

Defaults are `false` and `0`. On Linux, select container usage for up to an hour of minute samples, working set, OOM kills and the top ten processes by RSS. Job correlation needs readable cgroups and `/proc` plus writable `/dev/shm`. RSS includes memory from earlier work.

The recycle threshold measures PHP allocated memory in MiB per process. Between jobs the worker collects cycles and releases allocator caches. If usage remains above threshold, it exits. Enable recycling only with automatic restart. For a temporary PHP limit, use `Robin6750\LaravelConductor\Services\QueueMemoryLimit::run(1024, $callback)`.

### Embedded dashboard

Set `embedded_panel` to `true` for the full sidebar, capacity and memory views. Configure `panel_title`, `scale_ability` and `retry_ability`. Enforce authorization and rate limits on POST routes independently of button visibility.

Use `CommandLabel` for commands or `ObservationMetadata` for `probe_run_id`. A host `redis_observer` can implement `redis(string $connection, string $queue, string $raw, bool $released): void` to avoid duplicate events.

## Upgrading from 1.1

Run `composer update robin6750/laravel-conductor` and restart long-lived workers. Keep existing tables and Redis prefixes. MySQL uses atomic profile updates and requires a unique `job_class` index. Other databases retain transactions. Embedded hosts register their own routes and permissions. `conductor.capacity_pools` limits which pools accept manual floors. The default includes configured pools and `smart-worker`.

## 🧭 Migrating from Horizon

1. Provide native workers for each destination. Only one package can own the Redis queue connector. Pause ordered dispatch, drain in-flight work and keep the Redis database and prefix unchanged.
2. Deploy matching producer and consumer versions. Refresh route and configuration caches and restart workers. No additional migration is needed for this upgrade.
3. Legacy failures are hidden by default. For Horizon 5 in the same Redis database, set `legacy_failure_prefix` to the full old prefix to read the last seven days in place. Disable the old retry UI first.
4. Only shared queues on `redis` are eligible for legacy retries. Map retired queues explicitly with `'legacy_queue_map' => ['default' => 'smart-default']`. Ordered retries cannot change queues. Use `legacy_retry_defaults` for missing `maxTries` and `timeout`. Verify idempotency and timeouts. Retries record a fresh UUID on the old entry. Remove the prefix after expiry.

<a id="tests"></a>

## 🧪 Integration tests

Install the PHP SQLite extension and use a dedicated Redis 7 instance. Run these commands from the package root. Never point tests at production Redis.

```bash
composer install
dir=$(mktemp -d)
touch "$dir/isolated-test"
redis-server --port 0 --unixsocket "$dir/redis.sock" --dir "$dir" --daemonize yes
CONDUCTOR_TEST_SOCKET="$dir/redis.sock" composer test
redis-cli -s "$dir/redis.sock" shutdown nosave
```
