@php
    $nodes = array_filter($fleet['instances'] ?? [], static fn ($item) => ($item['role'] ?? '') === 'smart-worker');
    ksort($nodes);
    $bounds = config('conductor.process_preview', []);
    $bounds = array_intersect_key($bounds, ['redis / smart-default' => true]) + $bounds;
    $group = $fleet['pools']['smart-worker'] ?? [];
    $decision = $targets['smart-worker'] ?? [];
    $series = $fleet['demand_trend'] ?? [];
    $peakWindow = !empty($group['elastic']) ? 15 : 60;
    $maximum = null;
    foreach ($series as $minute => $point) {
        if ($point !== null && $point[0] >= ($maximum ?? 0)) {
            $maximum = $point[0];
            $bottleneck = $point[1];
            $peakMinute = $minute;
        }
    }
    $scale = max(1, count($nodes), $maximum ?? 0);
@endphp
@if ($nodes && $bounds)
<h2>集群调度 <small>smart-worker · {{ date('H:i:s', $snapshot['time']) }} 快照</small></h2>
<style>
.cm{padding:20px;--cm-gap:6px}.cm-head,.cm-key{display:flex;align-items:center;gap:12px 22px;flex-wrap:wrap}
.cm-head strong{font-size:20px}.cm-head small{display:block}.cm-head .cm-note{flex:1;min-width:210px;border-left:2px solid #ddd9fc;padding-left:14px}
.cm-bars{display:flex;gap:3px;align-items:end;height:72px;background:linear-gradient(#f1f1f5 1px,transparent 1px) 0 0/100% 33.33%;margin-top:12px}
.cm-bars span{display:block;flex:1;border-radius:3px 3px 0 0;background:#b5adef;min-height:3px}
.cm-bars span:hover,.cm-bars .peak{background:var(--violet)}.cm-bars .gap{background:#d8dae2}.cm-bars .zero{background:#55b3a3}
.cm-axis{display:flex;justify-content:space-between;color:var(--muted);font-size:12px;margin-top:5px}
.cm .cm-risk{color:#ad590b}.cm h3{border-top:1px solid var(--line);padding-top:16px;margin:17px 0 4px}
@media(max-width:680px){.cm{padding:12px}}
</style>
<section class="cm">
<div class="cm-head">
<div><small>可见 Pod → 生效目标</small><strong>{{ count($nodes) }} → {{ $decision['target'] ?? '—' }}</strong></div>
<div><small>在线消费者</small><strong>{{ array_sum(array_column($nodes, 'workers')) }}</strong></div>
<div class="cm-note">
@if ($stale) 采样过期，以下为历史分布。
@else
{{ $group['reason'] ?? '等待容量采样' }}
@if (!isset($group['target']) && isset($decision['target']) && empty($decision['floor'])) · 沿用历史建议 @endif
@if (isset($group['recovery'])) · 稳定 {{ $group['recovery']['stable'] }}/{{ $group['recovery']['required'] }} 分钟 @endif
@if (isset($decision['floor'])) · 临时下限 {{ $decision['floor']['target'] }} Pod，{{ date('H:i:s', $decision['floor']['expires']) }} 到期 @endif
@if (isset($group['hold_minute']))<small>{{ implode('、', array_map($display, array_keys($group['hold']))) }} · 无新增阻塞时，{{ date('H:i', ($group['hold_minute'] + ($group['hold_minutes'] ?? 5)) * 60) }} 重新评估该次采样</small>@endif
@endif
</div>
</div>
@include('conductor::queue-waterline')
@if ($maximum !== null)
<h3>近 {{ $peakWindow }} 分钟 Pod 需求峰值 · {{ $maximum }} Pod</h3>
<small>{{ $bottleneck ?: '无占用' }} · 最近一次峰值 {{ date('H:i',$peakMinute*60) }} · {{ date('H:i',($peakMinute+$peakWindow)*60) }} 移出窗口。柱高表示采样时估算的需求，灰色表示缺少有效数据。</small>
<div class="cm-bars">
@foreach ($series as $minute => $point)
<span title="{{ date('H:i',$minute*60) }} · {{ $point === null ? '缺少有效数据' : $point[0].' Pod '.$point[1] }}" class="{{ $point === null ? 'gap' : ($point[0] === 0 ? 'zero' : ($point[0] === $maximum ? 'peak' : '')) }}" style="height:{{ round(100*($point[0] ?? 0)/$scale,1) }}%"></span>
@endforeach
</div>
<div class="cm-axis"><span>{{ date('H:i',array_key_first($series)*60) }}</span><span>{{ date('H:i',array_key_last($series)*60) }}</span></div>
@endif
@if (!empty($fleet['connection_pools']))
<h3>协程连接池 <small>仅统计已用池的在线进程 · {{ $stale ? '历史快照' : '批次间采样' }}</small></h3>
<div style="overflow-x:auto">
<table style="white-space:nowrap;width:100%">
<thead><tr><th>用途 / 连接</th><th>进程</th><th>空闲 / 总上限</th><th>单进程借用峰值</th><th>等待 P99 上界</th><th>创建</th><th>回收</th><th>等待超时</th></tr></thead>
<tbody>
@foreach ($fleet['connection_pools'] as $name => $pool)
<tr><td>{{ $name }}</td><td>{{ $pool['processes'] }}</td><td>{{ $pool['idle'] }} / {{ $pool['limit'] }}</td>
<td>{{ $pool['peak'] }}</td><td>{{ $pool['wait_p99_ms'] }} ms</td><td>{{ $pool['created'] }}</td><td>{{ $pool['discarded'] }}</td>
<td @if ($pool['timeouts']) class="cm-risk" @endif>{{ $pool['timeouts'] }}</td></tr>
@endforeach
</tbody></table>
</div>
<small>等待 P99 取各进程最近 256 次成功借用的最大 P99。创建、回收与超时从进程启动累计。队列确认与业务 Redis 独立计数。</small>
@endif
</section>
@endif

<h2>协程消费 <small>io 队列 · 最近 {{ $minutes ?? 15 }} 个完整分钟</small></h2>
@if (empty($metrics['coroutines']))
<p>暂无符合条件的执行样本。仅统计启用协程的 IO Worker 处理的独立任务。</p>
@else
@php
    $reasonNames = ['empty'=>'无后续任务','mismatch'=>'队头不匹配','budget'=>'资源限制（旧版）',
        'cpu_missing'=>'CPU 采样缺失','memory_missing'=>'内存采样缺失',
        'cpu_pressure'=>'CPU 余量不足','memory_pressure'=>'内存余量不足',
        'limit'=>'并发上限为 1','driver'=>'队列驱动','reservation'=>'领取异常'];
@endphp
<div style="overflow-x:auto">
<table style="white-space:nowrap;width:100%">
<thead><tr><th>Job</th><th>协程 / 串行</th><th>协程命中率</th><th>实际重叠 / 调度批次</th><th>平均每批</th><th>单进程峰值</th><th>槽位填充率</th><th>串行原因</th></tr></thead>
<tbody>
@foreach ($metrics['coroutines'] as $class => $io)
@php
    $attempts = $io['scheduled'] + $io['serial'];
    $hit = round(100 * $io['scheduled'] / max(1, $attempts), 1);
@endphp
<tr>
<td title="{{ $class }}">{{ class_basename($class) }}</td>
<td>{{ $io['scheduled'] }} / {{ $io['serial'] }}</td>
<td><meter min="0" max="100" value="{{ $hit }}" style="width:64px;vertical-align:middle"></meter> {{ $hit }}%</td>
<td>{{ $io['parallel'] }} / {{ $io['batches'] }}</td>
<td>{{ $io['batches'] ? round($io['scheduled'] / $io['batches'], 2) : '—' }}</td>
<td>{{ $io['peak'] ?: '—' }}</td>
<td>{{ round(100 * $attempts / max(1, $io['slots']), 1) }}%</td>
<td>@forelse ($io['reasons'] as $reason => $count){{ $reasonNames[$reason] ?? $reason }} {{ $count }}{{ $loop->last ? '' : ' · ' }}@empty — @endforelse</td>
</tr>
@endforeach
</tbody></table>
</div>
<small>按执行尝试统计，含重试。命中表示进入协程调度器，重叠表示同一进程内同时有多个未完成的任务。槽位填充率按领取数与可用槽位计算，包含串行回退。</small>
@endif
