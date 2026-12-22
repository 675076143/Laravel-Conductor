<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="refresh" content="60"><title>分发路由 · Conductor</title>
<style>
*{box-sizing:border-box}
:root{--ink:#202127;--muted:#737681;--line:#e4e5e9;--violet:#6355d9;--teal:#188579}
body{margin:0;background:#f6f6f8;color:var(--ink);font:14px/1.55 system-ui,"PingFang SC",sans-serif;font-variant-numeric:tabular-nums}
main{max-width:1320px;margin:auto;padding:23px 34px 56px}
a{color:inherit;text-decoration:none}a:hover{color:var(--violet)}a:focus-visible,input:focus-visible{outline:2px solid var(--violet);outline-offset:3px}
nav,header,.row,.foot,.legend,.tools,.crumb{display:flex;align-items:center;gap:12px}
nav,header,.row,.foot,.tools{justify-content:space-between}
nav{padding-bottom:22px;font-size:13px}small,.muted,.legend,summary{color:var(--muted);font-size:12px}
h1,h2,p{margin:0}h1{font-size:19px}h2{font-size:15px}.crumb{gap:10px}
header,.foot,.tools{flex-wrap:wrap}.dot:before{content:"";display:inline-block;width:7px;height:7px;background:currentColor;border-radius:50%;margin-right:6px;vertical-align:2px}
.auto{color:var(--violet)}.explicit{color:var(--teal)}.warn{color:#985600;margin:10px 0}
.btn,input{border:1px solid #dcdde3;border-radius:8px;background:white;padding:6px 12px;font:inherit;font-size:13px}
.panel{background:white;border:1px solid var(--line);border-radius:16px;box-shadow:0 2px 4px #23253303;margin-top:14px;padding:20px 24px}
.panel header{padding-bottom:16px;border-bottom:1px solid #eeeef1}
.stage{position:relative;display:grid;grid-template-columns:minmax(185px,27%) 16% minmax(0,1fr);gap:9%;align-items:center;background:white;padding:30px 2%}
.stack{display:grid;gap:12px;min-width:0}
.source,.target,.hub{position:relative;z-index:1;min-width:0;border-radius:10px;background:white;border:1px solid #dfe1e8;transition:opacity .15s,border-color .15s}
.source,.target{display:flex;align-items:center;gap:10px;padding:12px 15px;font-size:14px;font-weight:600}
.stage small{font-weight:400}
.icon{display:grid;place-items:center;background:#f2f1fc;color:#6154c7;border-radius:7px;width:28px;height:28px;flex:none}
.icon.cmd{background:#eaf7f5;color:var(--teal)}
.truncate{white-space:nowrap;text-overflow:ellipsis;overflow:hidden}
.source small{margin-left:auto}
.hub{text-align:center;padding:18px 2px;border-color:#bfb9ec;background:#faf9ff}
.hub svg,.hub small{display:block;margin:auto}
.hub svg{color:var(--violet)}
.hub b{display:block;font-size:16px;margin:5px 0 1px}
.wires{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}
.wires path{stroke:#c5c1e9;stroke-width:1.5;fill:none}
.wires circle{fill:#9c93de}
.stage .dim{opacity:.35}.wires .dim{opacity:.18}
.stage a.active,.stage .picked{border-color:var(--violet);box-shadow:0 0 0 2px #f2f0ff}
.wires .active path{stroke:var(--violet);stroke-width:2}
.wires .active circle{fill:var(--violet)}
.table tr.active td{background:#f3f1ff}
.target{justify-content:space-between;padding:14px 17px;flex-wrap:wrap;font-weight:400}
.target b{font-size:15px;overflow-wrap:anywhere}
.target small{display:block;margin-top:4px}
.workers{text-align:right;margin-left:auto}
.workers strong{color:var(--teal);font-weight:500}
.foot{border-top:1px solid var(--line);padding-top:16px}.numbers{display:flex;gap:26px;text-align:right}
.numbers b{display:block;font-size:20px;line-height:1.25}.tools{margin:27px 0 10px}input{width:min(310px,100%);padding:9px 13px}
.table{padding:0;overflow:auto;margin-top:0;max-height:55vh}table{width:100%;border-collapse:collapse;white-space:nowrap;font-size:13px}
td,th{text-align:right;padding:12px 16px;border-bottom:1px solid #efeff2}
th{font-size:12px;color:var(--muted);font-weight:500;background:#fcfcfd;position:sticky;top:0}
td:first-child,td:nth-child(2),th:first-child,th:nth-child(2){text-align:left}
td a:hover{text-decoration:underline}tr:hover td{background:#fafaff}td:first-child a{font-weight:600}
details{margin:16px 0;color:var(--muted);font-size:13px}summary{cursor:pointer}details p{margin-top:8px}
@media(max-width:860px){main{padding:16px}.panel:not(.table){padding:16px}.stage{grid-template-columns:1fr;gap:22px;padding:18px 14px}.hub{justify-self:center;width:165px;padding:10px}.wires{display:none}.hub:before,.hub:after{content:"";position:absolute;height:28px;left:50%;border-left:2px dotted #ada5e5;top:-32px}.hub:after{top:auto;bottom:-32px}.numbers{width:100%;justify-content:space-between;text-align:left}.crumb{flex-wrap:wrap}.legend{flex-wrap:wrap}.target{padding:12px}}
</style>
@if (!(config('conductor.embedded') && !config('conductor.embedded_panel')))
@include('conductor::queue-tables')
@endif
</head>
<body><main>
@php
    $metrics = $snapshot['metrics'] ?? [];
    $base = route(config('conductor.route_name').'.routing', ['minutes'=>$minutes], false);
    $url = static fn ($j, $q) => $base.'&'.http_build_query(array_filter(['job'=>$j, 'queue'=>$q], 'strlen'));
    $display = static fn ($scope) => preg_replace('~^redis / ~', '', $scope);
@endphp
<nav><div class="crumb"><a class="muted" href="{{ route(config('conductor.route_name').'.panel', ['minutes'=>$minutes], false) }}">队列监控</a><span class="muted">/</span><h1>分发路由</h1></div>
<a class="btn" href="{{ route(config('conductor.route_name').'.profiles', [], false) }}">任务画像 ↗</a></nav>
@if (!isset($metrics['end']) || time() - $snapshot['time'] > 90)
<p class="warn">暂无有效快照，等待采集刷新。</p>
@else
<header><div class="crumb"><b>入队路径</b><small class="dot explicit">每分钟更新</small><small>{{ date('H:i', ($metrics['end']-$minutes)*60) }} – {{ date('H:i', $metrics['end']*60) }}</small></div>
<div class="legend"><a class="btn" href="{{ $url($job,$queue) }}">↻ 刷新</a></div></header>
@if (!empty($metrics['missing']))<p class="warn">{{ $metrics['missing'] }} 分钟无记录，可能尚未积累完整数据。</p>@endif
@if (!empty($metrics['combined']) || !empty($metrics['overflow']))
<p class="warn">采集或明细达到上限，以下占比仅统计可见样本。</p>
@endif
<section class="panel">
<header><div class="crumb"><h2>{{ $job || $queue ? '选中路径' : '全部路径' }}</h2>
@if ($job)<a class="btn" href="{{ $url('', $queue) }}">{{ class_basename($job) }} ×</a>@endif
@if ($queue)<a class="btn" href="{{ $url($job, '') }}">{{ $display($queue) }} ×</a>@endif
</div>
@if ($job || $queue)<a class="auto" href="{{ $base }}">显示全部</a>@else<small>悬停预览路径，点击筛选任务或队列</small>@endif
</header>
@if (!$total)
<p style="padding:26px 0">最近 {{ $minutes }} 分钟没有匹配的 Conductor 入队记录。</p>
@else
<div class="stage" id="stage">
<svg class="wires" aria-hidden="true"></svg>
<div class="stack">
@foreach (array_slice($sources, 0, 5, true) as $name => $source)
<a data-job="{{ $name }}" class="source {{ $job ? 'picked' : '' }}" href="{{ $url($job ? '' : $name, $queue) }}" title="{{ $name }}">
<span class="icon {{ $source['artisan'] ? 'cmd' : '' }}">
<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">
<path d="{{ $source['artisan'] ? 'M4 6l6 6-6 6m9 0h7' : 'M12 2 3 7v10l9 5 9-5V7zM3 7l9 5 9-5m-9 5v10M7.5 4.5l9 5' }}"/></svg>
</span><span class="truncate">{{ $source['label'] }}</span><small>{{ number_format($source['count']) }}</small></a>
@endforeach
@if (count($sources)>5)<a class="source" data-rest href="#paths">其余 {{ count($sources)-5 }} 个任务 <small>查看明细 ↓</small></a>@endif
</div>
<div class="hub">
<svg width="30" height="30" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
<path d="M4 16h5c8 0 6-10 14-10h4m-4-4 4 4-4 4M4 16h5c8 0 6 10 14 10h4m-4-4 4 4-4 4M16 16h11m-4-4 4 4-4 4"/></svg>
<b>Conductor</b><small>{{ number_format($total) }} 次入队</small>
</div>
<div class="stack">
@foreach ($targets as $scope => $target)
@php
    $workers = $snapshot['fleet']['capacity'][$scope]['workers'] ?? null;
@endphp
<a data-queue="{{ $scope }}" class="target {{ $queue ? 'picked' : '' }}" href="{{ $url($job, $queue ? '' : $scope) }}">
<div><b>{{ $display($scope) }}</b>　{{ number_format($target['count']) }} 次 · {{ round(100*$target['count']/$total, 1) }}%
<small>自动 {{ number_format($target['auto']) }} · 指定 {{ number_format($target['explicit']) }}</small></div>
<div class="workers"><strong>监听 {{ $workers ?? '—' }} 个进程</strong>
<small>最近入队 {{ date('H:i',$target['minute']*60) }}</small></div>
</a>
@endforeach
</div>
</div>
<div class="foot"><div><b>{{ count($sources) }} 个任务类型 → {{ count($targets) }} 个目标队列</b>
<small style="display:block">自动 {{ $auto }} · 指定 {{ $total-$auto }}，占比按当前筛选范围计算</small></div>
<div class="numbers"><div><b>{{ number_format($total) }}</b><small>入队次数</small></div><div><b>{{ round(100*$auto/$total,1) }}%</b><small>自动选择</small></div><div><b>{{ number_format($total-$auto) }}</b><small>显式指定</small></div></div></div>
@endif
</section>
@if ($total)
<div id="paths" class="tools"><h2>路由明细 <small id="counter">{{ count($edges) }} 条路径</small></h2>
<input type="search" aria-label="搜索明细" id="search" placeholder="搜索明细中的任务、命令或队列"></div>
<section class="panel table"><table>
<thead><tr><th>任务 / 命令</th><th>目标队列</th><th>自动</th><th>指定</th><th>入队次数</th><th>最近入队</th><th>画像</th></tr></thead><tbody>
@foreach ($edges as $edge)
<tr data-job="{{ $edge['name'] }}" data-queue="{{ $edge['scope'] }}" data-count="{{ $edge['count'] }}" data-key="{{ $edge['name'].' '.$edge['scope'] }}"><td title="{{ $edge['name'] }}"><a href="{{ $url($edge['name'],$queue) }}">{{ $edge['label'] }}</a></td>
<td><a href="{{ $url($job,$edge['scope']) }}">{{ $display($edge['scope']) }}</a></td>
<td class="auto">{{ $edge['auto'] }}</td><td class="explicit">{{ $edge['explicit'] }}</td><td>{{ number_format($edge['count']) }}</td>
<td>{{ date('H:i',$edge['minute']*60) }}</td>
<td><a class="muted" href="{{ route(config('conductor.route_name').'.profiles',['q'=>$edge['label']],false) }}">查看 ↗</a></td></tr>
@endforeach
</tbody></table></section>
<script>
const stage = document.getElementById('stage');
const wires = stage.querySelector('.wires');
const hub = stage.querySelector('.hub');
const nodes = [...stage.querySelectorAll('.source,.target')];
const sources = new Map(nodes.filter(n => n.dataset.job).map(n => [n.dataset.job, n]));
const targets = new Map(nodes.filter(n => n.dataset.queue).map(n => [n.dataset.queue, n]));
const rest = stage.querySelector('[data-rest]');
const edges = [...document.querySelectorAll('tr[data-key]')].map(row => ({
    row, source: sources.get(row.dataset.job) || rest, target: targets.get(row.dataset.queue),
    count: Number(row.dataset.count)
}));
const links = new Map();
const hubCount = hub.querySelector('small');
const totalText = hubCount.textContent;
let hovered = null, focused = null;
function highlight() {
    const selected = hovered || focused;
    const active = new Set();
    let count = 0;
    for (const edge of edges) {
        const match = selected === hub || selected === edge.source || selected === edge.target || selected === edge.row;
        edge.row.classList.toggle('active', match && selected !== hub);
        if (!match) continue;
        active.add(edge.source);
        active.add(edge.target);
        count += edge.count;
    }
    for (const node of nodes) {
        for (const element of [node, links.get(node)]) {
            if (!element) continue;
            element.classList.toggle('active', active.has(node));
            element.classList.toggle('dim', !!selected && !active.has(node));
        }
    }
    hub.classList.toggle('active', !!selected);
    hubCount.textContent = selected ? '路径内 ' + count.toLocaleString() + ' 次' : totalText;
}
for (const card of [...nodes, hub, ...edges.map(edge => edge.row)]) {
    card.addEventListener('mouseenter', () => { hovered = card; highlight(); });
    card.addEventListener('mouseleave', () => { hovered = null; highlight(); });
    card.addEventListener('focusin', () => { focused = card; highlight(); });
    card.addEventListener('focusout', () => { focused = null; highlight(); });
}
function draw() {
    links.clear();
    wires.replaceChildren();
    if (!wires.clientWidth) return;
    const frame = stage.getBoundingClientRect();
    const center = hub.getBoundingClientRect();
    for (const node of nodes) {
        const box = node.getBoundingClientRect();
        const left = node.classList.contains('source');
        const x = (left ? box.right : box.left) - frame.left;
        const y = box.top + box.height/2 - frame.top;
        const end = (left ? center.left : center.right) - frame.left;
        const mid = (end+x)/2, cy = center.top + center.height/2 - frame.top;
        const path = document.createElementNS(wires.namespaceURI,'path');
        path.setAttribute('d',`M${x},${y} C${mid},${y} ${mid},${cy} ${end},${cy}`);
        path.classList.toggle('lit', !!stage.querySelector('.picked'));
        const dot = document.createElementNS(wires.namespaceURI,'circle');
        dot.setAttribute('cx', x+(left ? 4 : -4));
        dot.setAttribute('cy', y);
        dot.setAttribute('r', 3);
        const group = document.createElementNS(wires.namespaceURI, 'g');
        group.append(path,dot);
        wires.append(group);
        links.set(node, group);
    }
    highlight();
}
new ResizeObserver(draw).observe(stage);
const search = document.getElementById('search');
const url = new URL(location.href);
search.value = url.searchParams.get('q') || '';
function filterRows() {
    const query = search.value.toLowerCase().trim();
    let count = 0;
    document.querySelectorAll('tr[data-key]').forEach(row => {
        row.hidden = !row.dataset.key.toLowerCase().includes(query);
        if (!row.hidden) count++;
    });
    document.getElementById('counter').textContent = count ? count+' 条路径' : '无匹配路径';
    if (query) url.searchParams.set('q', search.value); else url.searchParams.delete('q');
    history.replaceState(null,'',url);
}
search.addEventListener('input',filterRows);
filterRows();
</script>
@endif
<details><summary>统计口径</summary><p>最近 {{ $minutes }} 个完整分钟内带 Conductor 标记的入队事件，包含延迟和顺序等待。自动选择可能来自缓存、画像或默认规则。监听进程数取最新心跳。上图显示入队次数最多的 5 个任务，所有任务均计入右侧队列。</p></details>
@endif
</main></body></html>
