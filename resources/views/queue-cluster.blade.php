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
</section>
@endif
