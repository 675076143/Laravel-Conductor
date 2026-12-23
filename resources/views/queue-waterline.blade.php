<style>
.wl{margin:22px 0 14px;border-top:1px solid var(--line);padding-top:17px}
.wl-tabs,.wl-meta,.wl-guide{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.wl-tabs button{border:none;background:#f5f5f9;color:#535567;padding:7px 12px;border-radius:9px;cursor:pointer;font:500 13px/1.5 system-ui}
.wl-tabs button:hover{background:#eeebff}.wl-tabs button[aria-pressed=true]{color:white;background:#6355d9}
.wl-meta{gap:10px 24px;margin:20px 0;font-size:13px;color:var(--muted)}
.wl-meta strong{font-size:16px;color:var(--ink);margin-left:5px}
.wl-meta .wl-status{margin-left:auto;color:#5444bd;background:#f3f1ff;border-radius:20px;padding:5px 12px}
.wl-wrap{overflow-x:auto}.wl-plot{display:flex;gap:12px;padding-bottom:8px;min-width:fit-content}
.wl-scale{display:flex;flex-direction:column;justify-content:space-between;height:164px;font-size:11px;color:var(--muted);text-align:right;min-width:32px}
.wl-node{min-width:78px;flex:1;max-width:164px;display:grid;justify-items:center;gap:5px;text-decoration:none;color:var(--ink)}
.wl-node:hover{color:var(--violet)}.wl-node:hover .wl-tank{outline:2px solid #a69bf5}
.wl-node strong{font-size:16px;line-height:1.2}.wl-node small{color:var(--violet)}
.wl-tank{height:164px;width:100%;max-width:164px;border-radius:12px;position:relative;overflow:hidden;background:repeating-linear-gradient(to top,#e6e5ef 0 1px,transparent 1px 25%),#f5f5fa}
.wl-water{position:absolute;bottom:0;left:0;width:100%;height:var(--level);background:linear-gradient(180deg,#8275ed,#594cca)}
.wl-water svg{position:absolute;left:0;bottom:calc(100% - 6px);min-width:0;width:100%;height:12px;overflow:visible}
.wl-target{position:absolute;left:0;right:0;bottom:clamp(1px,var(--goal),calc(100% - 3px));border-top:2px dashed #087f76;filter:drop-shadow(0 1px 0 white) drop-shadow(0 -1px 0 white)}
.wl-unknown{color:#995318;background:repeating-linear-gradient(135deg,#fff5e9 0 7px,#fcead7 7px 9px);display:grid;place-items:center;font-size:12px}
.wl-guide{color:var(--muted);font-size:12px;gap:8px 16px;margin-top:9px}
.wl-guide span:before{content:"";display:inline-block;width:16px;border-top:3px solid #7366df;vertical-align:middle;margin-right:6px}
.wl-guide span+span:before{border-top:2px dashed #087f76}
.wl [hidden]{display:none!important}
@media(max-width:680px){.wl-plot{gap:7px}.wl-node{min-width:65px}.wl-meta .wl-status{margin-left:0}.wl-meta{gap:8px 12px}}
</style>
<div class="wl" id="cluster-waterline">
<div class="wl-tabs" role="group" aria-label="选择队列查看进程水位">
@foreach ($bounds as $label => $range)
<button type="button" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" aria-controls="wl-{{ $loop->index }}">{{ $display($label) }}</button>
@endforeach
</div>
@foreach ($bounds as $label => [$lo, $hi])
@php
    $plan = $fleet['process_preview'][$label] ?? [];
    $online = array_sum(array_map(static fn ($pod) => $pod['queues'][$label] ?? 0, $nodes));
    $goal = $stale || !empty($group['rollout']) ? null : ($plan['target'] ?? null);
    $busy = !$stale && isset($plan['busy']) && $online > 0 ? round(100*$plan['busy']/$online, 1).'%' : '—';
@endphp
<div id="wl-{{ $loop->index }}" class="wl-pane" @if (!$loop->first) hidden @endif>
<div class="wl-meta">
<span>在线 / 上限<strong>{{ $online }} / {{ $hi * count($nodes) }}</strong></span>
<span>进程目标<strong>{{ $goal ?? '—' }}</strong></span>
<span>估算忙碌率<strong>{{ $busy }}</strong></span>
<span>待处理<strong>{{ $stale ? '—' : ($fleet['capacity'][$label]['backlog'] ?? '—') }}</strong></span>
<span class="wl-status">{{ $stale ? '采样过期' : ($plan['reason'] ?? '缺少采样') }}</span>
</div>
<div class="wl-wrap"><div class="wl-plot">
<div class="wl-scale">@foreach ([100,75,50,25,0] as $mark)<span>{{ $mark }}%</span>@endforeach</div>
@foreach ($nodes as $node)
@php
    $count = $node['queues'][$label] ?? 0;
    $level = min(100,round(100*$count/max(1,$hi),2));
    $share = $goal === null ? null : intdiv($goal,count($nodes)) + (int)($loop->index < $goal % count($nodes));
    $hint = $node['pod'].' · '.$display($label).' · '.($count ? "在线 $count / $hi" : '缺少心跳').($share === null ? '' : " · 目标分配 $share");
@endphp
<a class="wl-node" href="?minutes={{ $minutes }}&amp;memory={{ rawurlencode($node['pod'].'/'.$node['container']) }}#memory" title="{{ $hint }}" aria-label="{{ $hint }}">
@if ($count)
<div class="wl-tank" style="--level:{{ $level }}%;--goal:{{ round(100*($share ?? 0)/max(1,$hi),2) }}%">
<div class="wl-water">
@if ($level < 100)
<svg aria-hidden="true" viewBox="0 0 120 12" preserveAspectRatio="none">
<path fill="#bcb4f7" d="M0 7 Q30 -2 60 5 T120 4 V12 H0Z"/>
<path fill="#8275ed" d="M0 5 Q30 14 60 6 T120 7 V12 H0Z"/>
</svg>
@endif
</div>
@if ($share !== null)<div class="wl-target"></div>@endif
</div>
@else
<div class="wl-tank wl-unknown">缺少心跳</div>
@endif
<strong>{{ $count ?: '—' }} / {{ $hi }}</strong>
<small>{{ substr($node['pod'], -5) }} ↗</small>
</a>
@endforeach
</div></div>
</div>
@endforeach
<div class="wl-guide"><span>在线进程 / 配置上限</span><span>集群目标按 Pod 均分的参考线</span>点击水位查看容器内存</div>
</div>
<script>
(() => {
    const root = document.getElementById('cluster-waterline');
    const buttons = root.querySelectorAll('button');
    function select(button) {
        for (const item of buttons) {
            item.setAttribute('aria-pressed', String(item === button));
            document.getElementById(item.getAttribute('aria-controls')).hidden = item !== button;
        }
    }
    for (const button of buttons) {
        button.addEventListener('click', () => {
            select(button);
            try { sessionStorage.setItem('conductor.waterline', button.textContent); } catch {}
        });
        try { if (sessionStorage.getItem('conductor.waterline') === button.textContent) select(button); } catch {}
    }
})();
</script>
