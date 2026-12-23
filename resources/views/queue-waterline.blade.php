<style>
.wl-wrap{overflow-x:auto;margin:18px 0 9px;font-variant-numeric:tabular-nums}
.wl-row{display:grid;grid-template-columns:146px repeat(var(--pods),minmax(72px,1fr)) 110px 86px 60px;align-items:center;text-align:center;gap:8px;padding:5px 0;min-width:var(--matrix);border-top:1px solid #f1f1f6;font-size:13px}
.wl-row:first-child{border:none;color:var(--muted);font-size:12px}
.wl-row>span:first-child{position:sticky;left:0;background:white;align-self:stretch;display:grid;align-content:center;text-align:left;z-index:1;overflow-wrap:anywhere}
.wl-total{border-top:1px solid var(--line);padding:12px 0 4px;font-weight:600}
.wl-row small{display:block;color:var(--muted);margin-top:3px}
.wl-row a{text-decoration:none;color:var(--violet);white-space:nowrap}
.wl-node{display:flex;align-items:center;justify-content:center}
.wl-tank strong{position:relative;font:600 13px/18px system-ui;font-variant-numeric:tabular-nums;color:#282445;background:rgba(255,255,255,.9);padding:1px 5px;border-radius:5px}
.wl-node:hover .wl-tank,.wl-node:focus-visible .wl-tank{outline:2px solid #a69bf5}
.wl-tank{height:46px;display:grid;place-items:center;width:100%;max-width:156px;border-radius:7px;position:relative;overflow:hidden;background:repeating-linear-gradient(to top,#e6e5ef 0 1px,transparent 1px 25%),#f5f5fa}
.wl-water{position:absolute;bottom:0;left:0;width:100%;height:var(--level);background:linear-gradient(180deg,#8275ed,#594cca)}
.wl-water svg{position:absolute;left:0;bottom:calc(100% - 3px);min-width:0;width:100%;height:6px;overflow:visible}
.wl-target{position:absolute;left:0;right:0;bottom:clamp(1px,var(--goal),calc(100% - 3px));border-top:2px dashed #087f76;filter:drop-shadow(0 1px 0 white) drop-shadow(0 -1px 0 white)}
.wl-unknown strong{color:#995318}.wl-unknown{background:repeating-linear-gradient(135deg,#fff5e9 0 7px,#fcead7 7px 9px)}
.wl-guide{display:flex;flex-wrap:wrap;color:var(--muted);font-size:12px;gap:8px 16px;margin-top:9px}
.wl-guide span:before{content:"";display:inline-block;width:16px;border-top:3px solid #7366df;vertical-align:middle;margin-right:6px}
.wl-guide span+span:before{border-top:2px dashed #087f76}

@media(max-width:680px){.wl-row{grid-template-columns:114px repeat(var(--pods),minmax(72px,1fr)) 110px 86px 60px}}
</style>
<div class="wl-wrap" id="cluster-waterline" style="--pods:{{ count($nodes) }};--matrix:{{ 434+80*count($nodes) }}px" tabindex="0" aria-label="全部队列与 Pod 的进程水位">
<div class="wl-row"><span>队列 / Pod</span>
@foreach ($nodes as $node)
<a href="?minutes={{ $minutes }}&amp;memory={{ rawurlencode($node['pod'].'/'.$node['container']) }}#memory" title="{{ $node['pod'] }}">{{ substr($node['pod'], -5) }} ↗</a>
@endforeach
<span>在线 → 目标</span><span>估算忙碌率</span><span>待处理</span></div>
@foreach ($bounds as $label => [$lo, $hi])
@php
    $plan = $fleet['process_preview'][$label] ?? [];
    $online = array_sum(array_map(static fn ($pod) => $pod['queues'][$label] ?? 0, $nodes));
    $goal = $stale || !empty($group['rollout']) ? null : ($plan['target'] ?? null);
    $busy = !$stale && isset($plan['busy']) && $online > 0 ? round(100*$plan['busy']/$online, 1).'%' : '—';
@endphp
<div class="wl-row">
<span><strong>{{ $display($label) }}</strong><small>{{ $stale ? '采样过期' : ($plan['reason'] ?? '缺少采样') }}</small></span>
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
<strong>{{ $count }}/{{ $hi }}</strong>
</div>
@else
<div class="wl-tank wl-unknown"><strong>—/{{ $hi }}</strong></div>
@endif
</a>
@endforeach
<span>{{ $online }} → {{ $goal ?? '—' }}</span>
<span>{{ $busy }}@if (!$stale && isset($plan['busy']))<small>已领取 {{ $plan['busy'] }}</small>@endif</span>
<span class="{{ !$stale && !empty($fleet['capacity'][$label]['backlog']) ? 'cm-risk' : '' }}">{{ $stale ? '—' : ($fleet['capacity'][$label]['backlog'] ?? '—') }}</span>
</div>
@endforeach
<div class="wl-row wl-total"><span>在线进程合计</span>@foreach ($nodes as $node)<strong>{{ $node['workers'] }}</strong>@endforeach</div>
</div>
<div class="wl-guide"><span>在线进程 / 配置上限</span><span>目标分配参考线</span>橙色斜纹表示缺少心跳 · 点击水位查看容器内存</div>
