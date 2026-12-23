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
.cm-scroll{overflow:auto;margin:20px 0 12px}.cm-row{display:grid;grid-template-columns:146px repeat(var(--pods),minmax(55px,1fr)) 114px 78px;gap:var(--cm-gap);min-width:var(--matrix);align-items:center;padding:3px 0;text-align:center}
.cm-row>span:first-child{position:sticky;left:0;background:white;text-align:left;font-weight:600;padding:6px 0;z-index:1}
.cm-row small,.cm-row a{font:12px system-ui;white-space:nowrap}.cm-row a{text-decoration:none;color:var(--violet)}
.cm-cell{padding:8px 2px;border-radius:7px;background:#efedff;color:#4f4399;font-weight:600;box-shadow:inset 0 -3px #dad6fc;position:relative}
.cm-cell::after{content:"";position:absolute;bottom:0;left:0;width:var(--fill);background:#7565df;height:3px;border-radius:6px}
.cm-cell.full{background:#6554c9;color:white;box-shadow:none}.cm-cell.full:after,.cm-cell.lost:after{display:none}
.cm-cell.lost{background:#fff1e0;color:#a5540a;box-shadow:none}.cm-row:hover>span:first-child,.cm-row:focus-within>span:first-child{color:var(--violet)}
.cm-cell:focus,.cm-cell:hover{outline:2px solid #271d6a;outline-offset:1px}.cm-key{font-size:12px;color:var(--muted)}
.cm-bars{display:flex;gap:3px;align-items:end;height:72px;background:linear-gradient(#f1f1f5 1px,transparent 1px) 0 0/100% 33.33%;margin-top:12px}
.cm-bars span{display:block;flex:1;border-radius:3px 3px 0 0;background:#b5adef;min-height:3px}
.cm-bars span:hover,.cm-bars .peak{background:var(--violet)}.cm-bars .gap{background:#d8dae2}.cm-bars .zero{background:#55b3a3}
.cm-axis{display:flex;justify-content:space-between;color:var(--muted);font-size:12px;margin-top:5px}
.cm .cm-risk{color:#ad590b}.cm h3{border-top:1px solid var(--line);padding-top:16px;margin:17px 0 4px}
@media(max-width:680px){.cm{padding:12px}.cm-row>span:first-child{max-width:126px}}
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
<details><summary>展开全部队列的进程分布</summary>
<div class="cm-scroll" style="--pods:{{ count($nodes) }};--matrix:{{ 356+61*count($nodes) }}px" tabindex="0" aria-label="各队列在 Pod 上的进程分布">
<div class="cm-row"><span>队列 / Pod</span>
@foreach ($nodes as $node)
<a href="?minutes={{ $minutes }}&amp;memory={{ rawurlencode($node['pod'].'/'.$node['container']) }}#memory" title="{{ $node['pod'] }}">{{ substr($node['pod'], -5) }} ↗</a>
@endforeach
<small>在线 → 进程目标</small><small>待处理</small></div>
@foreach ($bounds as $label => [$minProcesses, $maxProcesses])
@php
    $plan = $fleet['process_preview'][$label] ?? [];
    $pending = $fleet['capacity'][$label]['backlog'] ?? null;
    $activeCount = 0;
@endphp
<div class="cm-row"><span>{{ $display($label) }}<small style="display:block">{{ $stale ? '采样过期' : ($plan['reason'] ?? '缺少采样') }}</small></span>
@foreach ($nodes as $node)
@php
    $n = $node['queues'][$label] ?? 0;
    $activeCount += $n;
    $hint = $node['pod'].' · '.$display($label).' · '.($n ? "$n 个在线，上限 $maxProcesses" : '未收到心跳');
@endphp
<span tabindex="0" class="cm-cell {{ !$n ? 'lost' : ($n >= $maxProcesses ? 'full' : '') }}" style="--fill:{{ min(100, round(100*$n/max(1,$maxProcesses))) }}%" title="{{ $hint }}" aria-label="{{ $hint }}">{{ $n ?: '—' }}</span>
@endforeach
<span title="{{ $plan['reason'] ?? '' }}">{{ $activeCount }} → {{ $stale ? '—' : ($plan['target'] ?? '—') }}
@if (!$stale && isset($plan['busy']))<small style="display:block">已领取 {{ $plan['busy'] }}</small>@endif</span>
<span class="{{ $pending ? 'cm-risk' : '' }}">{{ $pending ?? '—' }}</span></div>
@endforeach
<div class="cm-row"><span>在线进程合计</span>@foreach ($nodes as $node)<strong>{{ $node['workers'] }}</strong>@endforeach</div>
</div>
<div class="cm-key">每格为在线进程数，底条表示进程数占配置上限的比例。深紫表示达到上限，橙色表示缺少心跳。点击 Pod 查看内存。</div>
</details>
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
</section>
@endif
