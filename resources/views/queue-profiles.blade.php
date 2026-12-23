<!doctype html>
<html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>任务画像 · Conductor</title>
<style>
*{box-sizing:border-box}
:root{--ink:#202127;--muted:#737681;--line:#e4e5e9;--violet:#6355d9;--teal:#188579}
body{margin:0;background:#f6f6f8;color:var(--ink);font:14px/1.55 system-ui,"PingFang SC",sans-serif;font-variant-numeric:tabular-nums}
main{max-width:1320px;padding:23px 34px 56px;margin:auto}h1{font-size:19px;margin:0}
h2{font-size:16px;margin:26px 0 12px}h3{font-size:14px}p,small,summary{color:var(--muted)}p{font-size:13px}small{font-size:12px;font-weight:400}
nav,.toolbar,.actions,.periods{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
nav,.toolbar{justify-content:space-between;margin-bottom:18px}.actions a,.periods a{font-size:13px;color:inherit;text-decoration:none;padding:6px 12px;border-radius:8px}
.actions a{border:1px solid #dcdde3;background:white}.actions a:hover,.periods a:hover{color:var(--violet)}
a,summary{color:var(--violet);text-decoration:none;cursor:pointer}
form,footer{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:16px 0}
footer{justify-content:flex-end;color:var(--muted);font-size:13px}
input,select,button,section,details{background:white;border:1px solid var(--line);border-radius:9px;padding:8px 14px;font:inherit;color:inherit}
input{width:min(340px,100%)}button{background:var(--violet);color:white;cursor:pointer}
section,details{border-radius:16px;box-shadow:0 2px 4px #23253303}
section{overflow:auto;padding:0;max-height:68vh}details{padding:14px 18px}
table{width:100%;border-spacing:0;white-space:nowrap;font-size:13px}td,th{padding:13px 16px;border-bottom:1px solid #eeeef1;text-align:right}
th{background:#fafafc;position:sticky;top:0;color:#585a65;z-index:1;font-weight:600}
td:first-child,th:first-child{text-align:left;position:sticky;left:0}
td:first-child{background:white;max-width:38vw;white-space:normal;overflow-wrap:anywhere}th:first-child{z-index:2}
small{display:block;margin-top:3px}span{color:var(--violet);background:#f1efff;border-radius:7px;padding:3px 8px}
em{color:#ad5700;font-style:normal}tr:hover td{background:#faf9ff}
@media(max-width:850px){main{padding:16px}td:first-child{min-width:135px}}
</style>@if (!(config('conductor.embedded') && !config('conductor.embedded_panel')))
@include('conductor::queue-tables')
@endif
</head><body><main>
<nav><h1>任务画像</h1><div class="actions">
<a href="{{ route(config('conductor.route_name').'.panel', [], false) }}">队列监控 ↗</a>
<a href="{{ route(config('conductor.route_name').'.routing', [], false) }}">分发路由 ↗</a>
<a href="{{ route(config('conductor.route_name').'.failed', [], false) }}">失败任务 ↗</a>
</div></nav>
<p>共 {{ number_format($profiles->total()) }} 个匹配的画像 · 累计数据。显式指定队列优先，实际消费队列请看监控中的 Job 明细。</p>
<form method="get">
<input type="search" name="q" value="{{ $search }}" placeholder="搜索 Job 或 Artisan 命令" aria-label="任务名称">
<select name="sort" aria-label="降序排列">
@foreach ($sorts as $field => $title)
<option value="{{ $field }}" {{ $sort === $field ? 'selected' : '' }}>{{ $title }} ↓</option>
@endforeach
</select>
<button>查询</button><a href="{{ route(config('conductor.route_name').'.profiles', [], false) }}">重置</a>
</form>
<section><table>
@if (!empty($resources))
<caption style="text-align:left;padding:12px 16px">近一小时单次样本 · CPU 包含同步子调用，非 CPU 耗时包含等待及调度。内存变化为 PHP 堆净增减。</caption>
@endif
<thead><tr><th>任务</th><th>画像推算</th><th>缓存队列</th><th>执行次数<small>成功 / 失败</small></th>
<th>加权耗时<small>最近一次</small></th><th>加权内存峰值<small>最近一次</small></th>@if (!empty($resources))<th>CPU / 非 CPU<small>采样时间</small></th><th>内存变化</th>@endif<th>更新时间</th></tr></thead>
<tbody>
@forelse ($profiles as $profile)
@php
    $name = $profile->job_class;
    $artisan = str_starts_with($name, 'artisan:');
    $queue = \Robin6750\LaravelConductor\Services\QueueDecider::decideQueueByProfile($profile);
    $reason = !$profile->is_active ? '未启用' : (!$profile->success_count ? '暂无成功样本' : match ($queue) {
        'critical' => '关键任务', 'high-memory' => '内存超过阈值', 'long-running' => '耗时超过阈值', default => '默认规则',
    });
    $hit = $cached[\Robin6750\LaravelConductor\Services\QueueDecider::cacheKey($name)] ?? null;
@endphp
<tr><td title="{{ $name }}"><strong>{{ $artisan ? substr($name, 8) : class_basename($name) }}</strong><small>{{ $artisan ? 'Artisan' : 'Job' }}</small></td>
<td><span>{{ $queue }}</span><small>{{ $reason }}</small></td>
<td>@if ($hit && $hit !== $queue)<em>{{ $hit }}</em><small>与推算不同</small>@else{{ $hit ?? ($cached === null ? '读取失败' : '未命中') }}@endif</td>
<td>{{ number_format($profile->total_executions) }}<small>{{ number_format($profile->success_count) }} / {{ number_format($profile->failure_count) }}</small></td>
@if ($profile->total_executions)
<td>{{ round($profile->avg_duration, 3) }} s<small>{{ round($profile->last_duration, 3) }} s</small></td>
<td>{{ round($profile->avg_memory_peak / 1048576, 2) }} MiB<small>{{ round($profile->last_memory_peak / 1048576, 2) }} MiB</small></td>
@else
<td>—</td><td>—</td>
@endif
@if (!empty($resources))
@if ($sample = $resources[$name] ?? null)
<td>{{ $sample['cpu_ms'] }} / {{ $sample['other_ms'] }} ms<small>{{ date('H:i:s', $sample['time']) }}</small></td>
<td>{{ sprintf('%+.2f', $sample['heap_bytes'] / 1024) }} KiB</td>
@else
<td>—</td><td>—</td>
@endif
@endif
<td>{{ $profile->updated_at ?? '—' }}</td></tr>
@empty
<tr><td colspan="7">没有匹配的任务画像</td></tr>
@endforelse
</tbody></table></section>
<footer>
@if ($profiles->previousPageUrl())<a href="{{ $profiles->previousPageUrl() }}">上一页</a>@endif
第 {{ $profiles->currentPage() }} / {{ $profiles->lastPage() }} 页
@if ($profiles->nextPageUrl())<a href="{{ $profiles->nextPageUrl() }}">下一页</a>@endif
</footer>
<details><summary>如何理解画像与分发？</summary>
<p>自动分发优先读取缓存。画像启用且有成功记录时，依次判断关键任务、加权峰值超过 {{ \Robin6750\LaravelConductor\Services\QueueDecider::MEMORY_THRESHOLD_MB }} MiB、加权耗时超过 {{ \Robin6750\LaravelConductor\Services\QueueDecider::DURATION_THRESHOLD_SEC }} 秒，其他情况进入 smart-default。</p>
<p>最新样本权重为 30%，包含异常尝试。内存为 PHP 进程峰值。次数按画像中间件返回或抛出异常统计，回队也可能正常返回，最终失败数请看队列事件。</p>
</details>
</main></body></html>
