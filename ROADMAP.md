# Laravel Conductor roadmap

**English** · [简体中文](ROADMAP.zh-CN.md) · [Documentation](README.md)

This is a proposed order of work. It carries no release dates or compatibility promises. The baseline is [v1.7.3](https://github.com/675076143/Laravel-Conductor/tree/v1.7.3).

Today the dashboard shows process counts by pod, queue demand and replica recommendations. The next question is **what caused a change, and did it help jobs finish sooner?**

## 1. Explain bursts and scaling decisions

Start with a reproducible mixed workload. Run a steady stream of notifications, inject a batch of exports, then repeat during a rolling deployment. Keep pod limits, job inputs and Redis settings fixed.

| Proposed change | How to verify it |
| --- | --- |
| A timeline of pod starts, worker starts and exits, queue arrivals and CPU throttling | Distinguish an idle rollout from a batch on existing pods. Show gaps explicitly when cgroup data is unavailable. |
| Separate Redis deliveries from synchronous child calls | One queued parent with 100 synchronous children counts as one delivery. Never add inclusive parent duration to its child durations. |
| Explain each process and replica target | Show the sample time, bottleneck queue, demand estimate, active hold, manual floor and next evaluation. A retained target keeps its original timestamp. |

Measure CPU time separately from elapsed time. Start with per-process deltas and identify cases where nested calls make attribution ambiguous. Keep job IDs, order keys and raw arguments out of Prometheus labels.

## 2. Smooth worker starts and protect latency

Test staggered worker starts across pods and optional concurrency limits for expensive job classes. Keep the existing per-pod minimums and graceful shutdown behavior as the control. A per-pod cap must be clearly distinguished from a cluster-wide cap.

Compare peak CPU, throttled time, memory working set, notification wait P99, export throughput, backlog drain time and replica changes. Reject a lower CPU peak if it breaks the predefined latency or drain-time budget. Test both quiet periods and repeated bursts. Introduce changes behind opt-in settings with a documented rollback.

## 3. Test recovery across pods

Run two workers against the same ordered key. Enqueue a group A → B → C and a separate D. Interrupt B during execution, while waiting to retry and immediately after a side effect.

- Check that a pending retry keeps C and D waiting while unrelated keys continue.
- Exhaust B’s attempts. Verify C is skipped, D becomes eligible and manual retry appends B and C without replaying A.
- Measure recovery time and duplicate effects. Use an idempotent handler and a version check so a delayed retry cannot overwrite a newer update.

Include Redis interruptions, stale heartbeats and rolling upgrades in the same suite. Report duplicate deliveries separately from duplicate business effects. Ordered delivery alone cannot guarantee exactly-once external writes.

## 4. Expand framework support and dashboard access

The current Composer constraint is Laravel 8.83.29 through 8.x. Prioritize a compatibility run on maintained Laravel releases, including Laravel 13. Verify clean installs, connector registration, job serialization, failed-job replay, ordered recovery and upgrades before changing constraints. Publish the tested PHP, Laravel and Redis combinations.

Move dashboard strings into translation files. Verify English and Simplified Chinese layouts on narrow screens and with multiple pods, including missing heartbeats and long queue names. The English README is available today. Dashboard localization is proposed.

## Decisions that need evidence

- **Tenant fairness** — Compare a large import with a small tenant’s steady traffic. Introduce quotas only if shared queues violate the smaller tenant’s wait budget.
- **CPU-based routing** — Validate attribution on mixed CPU and network workloads before using it to choose a queue. Today `high-cpu` and `io` require explicit selection.

For comparisons with native Laravel workers or Horizon, publish the workload, worker bounds, resource limits, sampling interval and raw summary statistics. Report measured results separately from illustrative examples.
