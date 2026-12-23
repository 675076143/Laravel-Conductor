<!doctype html>
<html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
@if (empty($canScale) && (config('conductor.embedded') && !config('conductor.embedded_panel')))
<meta http-equiv="refresh" content="60">
@endif
<title>Conductor · 队列监控</title>
<style>
*{box-sizing:border-box}
:root{--ink:#202127;--muted:#737681;--line:#e4e5e9;--violet:#6355d9;--teal:#188579}
body{margin:0;background:#f6f6f8;color:var(--ink);font:14px/1.55 system-ui,"PingFang SC",sans-serif;font-variant-numeric:tabular-nums}
main{max-width:1320px;padding:23px 34px 56px;margin:auto}h1{font-size:19px;margin:0}
h2{font-size:16px;margin:26px 0 12px}h3{font-size:14px}p,small,summary{color:var(--muted)}p{font-size:13px}small{font-size:12px;font-weight:400}
nav,.toolbar,.actions,.periods{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
nav,.toolbar{justify-content:space-between;margin-bottom:18px}.actions a,.periods a{font-size:13px;color:inherit;text-decoration:none;padding:6px 12px;border-radius:8px}
.actions a{border:1px solid #dcdde3;background:white}.actions a:hover,.periods a:hover{color:var(--violet)}
.periods{background:#eaeaf0;border-radius:10px;gap:2px;padding:3px}.periods a[aria-current]{color:var(--violet);background:white;box-shadow:0 1px 4px #20212714;font-weight:600}
.live:before{display:inline-block;content:"";width:7px;height:7px;background:var(--teal);border-radius:50%;margin-right:7px}
section,.plot,.advice,.cards,.fleet{border:1px solid var(--line);background:white;border-radius:16px;overflow:auto;box-shadow:0 2px 4px #23253303}
.cards,.fleet{display:grid;grid-template-columns:repeat(auto-fit,minmax(134px,1fr));padding:16px 0}
.cards section,.fleet section{padding:0 18px;box-shadow:none;border:0;border-radius:0;border-left:1px solid #eeeef1}
.cards section:first-child,.fleet section:first-child{border:0}
.plot,.advice{padding:20px 22px}b{display:block;font-size:22px;letter-spacing:-.4px}.fleet b{font-size:24px}.cards section:last-child b{color:var(--violet)}
.overview{display:grid;grid-template-columns:minmax(0,2.15fr) minmax(320px,1fr);gap:16px;margin-top:16px}
.plot{display:flex;flex-direction:column;justify-content:center}.plot header{margin-bottom:auto}.plot>small{margin-top:auto}
.plot h2,.advice h2{margin:0}.plot header{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
svg{display:block;width:100%;min-width:520px}svg text{font:12px system-ui;fill:#718098}
.legend{display:inline-flex;align-items:center;gap:8px;color:#50617b}
i{width:17px;height:3px;background:#6355d9;border-radius:5px}i.done{background:#188579;margin-left:12px}
.hold{margin:8px 0 4px;border-left:2px solid #d9a452;padding:5px 10px;background:#fffbf4;font-size:12px;overflow-wrap:anywhere}
.hold summary{color:var(--violet)}.hold details{margin:4px 0}.hold small{display:block}.hold .cause{color:#935d12;font-weight:600}
.advice{font-size:13px}.advice h2{padding-bottom:4px}.advice>small{display:block;margin-top:10px}
.pool{border-bottom:1px solid #eeeef1;padding:11px 0}.poolhead{display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;font-weight:600}
.badge{font-size:12px;padding:2px 9px;background:#f1f1f5;color:#5f6370;border-radius:20px}
.badge.up{background:#e6f6f1;color:#127869}.badge.down{background:#eeebff;color:#5847bc}
table{width:100%;border-collapse:collapse;text-align:right;font-size:13px}
th,td{padding:12px 14px;border-bottom:1px solid #efeff2;white-space:nowrap}
th{color:#656876;background:#fcfcfd;font-weight:500}th[colspan]{text-align:center}
th:first-child,td:first-child{text-align:left}td:first-child{position:sticky;left:0;background:white;max-width:320px;white-space:normal;overflow-wrap:anywhere}
tr:hover td{background:#fafaff}tr:last-child td{border:0}.warn{color:#995318}
p.warn,summary.warn{background:#fff8ed;border-radius:8px;padding:8px 12px}
.live.is-stale:before{background:#c4812e}
input{padding:9px 12px;border:1px solid #dcdde3;border-radius:8px}summary{cursor:pointer}
details{margin:14px 0}details section{margin-top:10px}.up{color:#037f6d;font-weight:650}
@media(max-width:850px){main{padding:16px}.cards,.fleet{row-gap:12px}.periods a{padding:5px 8px}.overview{grid-template-columns:1fr}.cards,.fleet{grid-template-columns:repeat(2,1fr)}.plot{padding:12px}td:first-child{position:static}}
.job-name{display:block;font-weight:600;font-size:13px;line-height:1.45}.job-name+small{font-size:12px}
.mem-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:24px 0 10px}
.mem-head h2{margin:0}.mem-head select{max-width:min(78vw,460px);padding:8px;border-radius:8px;border:1px solid #dcdde3;background:white;color:inherit}
.mem-bar{display:inline-block;width:96px;background:#eef0fb;border-radius:5px;margin-right:10px;text-align:left;vertical-align:middle}
.mem-bar i{display:block;height:7px}.mem-peak{display:inline-block;min-width:90px;color:#493bbc;font-weight:650}
.mem-link{color:#6355d9;text-decoration:none;border-bottom:1px dashed #aaa0ff}
.pressure{padding:18px 22px;margin-bottom:16px}
.pressure details{max-height:340px;overflow:auto}
.pressure header{display:flex;align-items:center;flex-wrap:wrap;gap:14px 32px}
.pressure strong{font-size:18px;color:var(--signal)}
.pressure svg{min-width:0;margin-left:auto;width:180px;height:40px}
summary{cursor:pointer;color:var(--violet);margin:12px 0}
</style>@if (!(config('conductor.embedded') && !config('conductor.embedded_panel')))
@include('conductor::queue-tables')
@endif
</head><body><main>
@php $minutes = $minutes ?? 15; @endphp
<nav><h1>队列监控</h1><div class="actions">
<a href="{{ !empty($demo) ? '/conductor/routing' : route(config('conductor.route_name').'.routing', ['minutes'=>$minutes], false) }}">分发路由 ↗</a>
@if (empty($demo) && !(config('conductor.embedded') && !config('conductor.embedded_panel')))
<a href="{{ route(config('conductor.route_name').'.ordered', [], false) }}">串行队列 ↗</a>
@endif
<a href="{{ !empty($demo) ? '/conductor/profiles' : route(config('conductor.route_name').'.profiles', [], false) }}">任务画像 ↗</a>
<a href="{{ !empty($demo) ? '/conductor/failed?demo=1' : route(config('conductor.route_name').'.failed', [], false) }}">失败任务 ↗</a>
</div></nav>
@if (!$snapshot)
<strong class="warn">暂无可用快照，请检查采集任务和共享缓存。</strong>
@if (!empty($canScale))
@include('conductor::queue-capacity', ['pools' => []])
@endif
@else
<div class="toolbar"><small class="live{{ time() - $snapshot['time'] > 90 ? ' is-stale' : '' }}">采样于 {{ date('Y-m-d H:i:s T', $snapshot['time']) }} · 每分钟刷新
@if (time() - $snapshot['time'] > 90)<strong class="warn">采样已过期</strong>@endif</small>
<div class="periods" aria-label="消费统计范围">
@foreach (\Robin6750\LaravelConductor\Services\QueuePanelMetrics::WINDOWS as $range)
<a href="?minutes={{ $range }}&amp;memory={{ rawurlencode(is_string($memoryScope ?? null) ? $memoryScope : 'all') }}" @if ($minutes === $range) aria-current="true" @endif>近 {{ $range }} 分钟</a>
@endforeach
</div></div>
@php
    $fleet = $snapshot['fleet'] ?? null;
    $elasticPool = !empty($fleet['pools']['smart-worker']['elastic']);
    $stale = time() - $snapshot['time'] > 90;
    $display = static fn ($label) => preg_replace('~^redis / ~', '', $label);
    $metrics = $snapshot['metrics'] ?? null;
    $step = 756 / ($minutes - 1);
    $leaders = $metrics['memory']['leaders'] ?? [];
    $memoryScope = is_string($memoryScope ?? null) ? $memoryScope : 'all';
    $ranking = $leaders[$memoryScope] ?? [];
    $total = $metrics['groups']['all']['全部'] ?? null;
    $format = static fn ($v) => $v === null ? '—' : ($v >= 1000 ? round($v/1000, 2).' s' : $v.' ms');
@endphp
@php
    $backlog = $snapshot['backlog'] ?? null;
    $states = ['当前无积压','有待处理','连续排队','等待 ≥ 1 分钟','阻塞风险'];
@endphp
@if ($stale || !$backlog)
<p class="warn">当前积压未知 · 等待新采样</p>
@else
@php
    $active = $backlog['items'];
    $severity = $active ? reset($active)['level'] : 0;
    $color = $severity >= 3 ? '#c63f50' : ($severity || $backlog['partial'] ? '#ad6508' : '#138364');
    $samples = array_slice($backlog['history'], -$minutes);
    $maxPending = max(1, ...array_column($samples, 'total'));
    $prev = null;
@endphp
<section class="pressure" style="--signal:{{ $color }}">
<header>
<div><strong>● {{ !$severity && $backlog['partial'] ? '积压未知' : $states[$severity] }}</strong>
<br><small>{{ date('H:i:s', $snapshot['time']) }} 快照{{ $backlog['partial'] ? ' · 仅部分队列可用' : '' }}</small></div>
<div>待处理 {{ $backlog['ready'] + $backlog['due'] }}<br><small>就绪 {{ $backlog['ready'] }} ＋ 已到期 {{ $backlog['due'] }}</small></div>
<div>领取超时 {{ $backlog['expired'] }}<br><small>顺序失败阻塞 {{ $backlog['failed'] }} 组</small></div>
@if ($active)
<div>{{ $display(array_key_first($active)) }}<br><small>需关注 {{ count($active) }} 个队列</small></div>
@endif
<svg viewBox="0 0 180 40" aria-label="待处理趋势">
@foreach ($samples as $point)
@php
    $x = 176 - $loop->remaining * 172 / ($minutes - 1);
    $y = 36 - 32 * $point['total'] / $maxPending;
@endphp
@if ($point['total'] !== null)
@if ($prev)
<line x1="{{ $prev[0] }}" y1="{{ $prev[1] }}" x2="{{ $x }}" y2="{{ $y }}" stroke="{{ $color }}" stroke-width="2"/>
@endif
<circle cx="{{ $x }}" cy="{{ $y }}" r="2.5" fill="{{ $color }}"><title>{{ date('H:i', $point['time']) }} · 待处理 {{ $point['total'] }}</title></circle>
@endif
@php
    $prev = $point['total'] === null ? null : [$x, $y];
@endphp
@endforeach
</svg><small>待处理趋势<br>近 {{ $minutes }} 分钟</small>
</header>
<details {{ $severity >= 2 ? 'open' : '' }}><summary>查看积压依据与队列明细</summary>
<p>连续 3 次分钟采样非空提示连续排队，期间可能清空。队头等待或到期滞留 ≥ 60 秒提示长等待。同一队头 ≥ 60 秒未变、领取超时或顺序失败提示阻塞风险。未到期、正常执行中和顺序等待不计入待处理。</p>
@if ($active)
<table><thead><tr><th>队列</th><th>状态</th><th>待处理</th><th>较上分钟</th><th>连续非空采样</th><th>队头等待</th><th>队头未变</th><th>到期 / 最久滞留</th><th>领取超时</th><th>阻塞组</th></tr></thead>
<tbody>
@foreach ($active as $name => $item)
<tr><td>{{ $display($name) }}</td><td>{{ $states[$item['level']] }}</td><td>{{ $item['pending'] }}</td>
<td>{{ $item['delta'] === null ? '—' : sprintf('%+d', $item['delta']) }}</td><td>{{ $item['streak'] }}</td>
<td>{{ $format($item['head_wait_ms'] ?? null) }}</td><td>{{ $format($item['head_blocked_ms'] ?? null) }}</td>
<td>{{ $item['due_delayed_count'] }} / {{ $format($item['oldest_due_delay_ms'] ?? null) }}</td>
<td>{{ $item['expired_reserved_count'] }}</td><td>{{ $item['ordered_failed'] ?? '—' }}</td></tr>
@endforeach
</tbody></table>
@endif
</details></section>
@endif
<div class="fleet">
@foreach (['消费者进程' => $fleet['workers'] ?? '—', '活跃 Pod' => $fleet['pods'] ?? '—', '消费容器' => $fleet['containers'] ?? '—', '监听队列' => isset($fleet['instances']) ? count(array_unique(array_merge([], ...array_values(array_map(static fn ($i) => array_keys($i['queues']), $fleet['instances']))))) : '—'] as $label => $value)
<section><small>{{ $label }}</small><b>{{ $value }}</b></section>
@endforeach
</div>
@if (!$total)
<p class="warn">{{ $metrics ? '所选范围未收到消费事件，请检查流量和采集开关。' : '消费指标不可用，请检查采集开关及 Redis。' }}</p>
@endif
@if ($total)
@php
    $peak = max(array_column($metrics['trend'], 'done'));
    $scale = max(4, 4 * ceil(max($peak, max(array_column($metrics['trend'], 'in'))) / 4));
    $points = ['in' => [], 'done' => []];
    foreach (array_values($metrics['trend']) as $index => $counts) {
        foreach (['in','done'] as $series) {
            $points[$series][] = (60 + $index * $step).','.round(220 - 192 * $counts[$series] / $scale, 2);
        }
    }
@endphp
<h2>消费概览 <small>{{ date('H:i', ($metrics['end']-$minutes)*60) }} – {{ date('H:i', $metrics['end']*60) }} · 最近 {{ $minutes }} 个完整分钟</small></h2>
@if (!empty($metrics['missing']))
<p class="warn">{{ $metrics['missing'] }} 分钟无采集记录，可能无流量或历史尚未积累完整。均值以所选时长为分母。</p>
@endif
@if ($metrics['combined'])
<p class="warn">超出明细上限的名称已合并到其余分组，总计包含这些事件。</p>
@endif
@if ($metrics['overflow'])
<p class="warn">已达到采集上限，遗漏 {{ $metrics['overflow'] }} 个事件，以下统计不完整。</p>
@endif
<div class="cards">
@foreach (['入队 Job' => number_format($total['in']), '成功 Job' => number_format($total['done']),
    '平均成功 / 分' => round($total['done']/$minutes, 2), '峰值成功 / 分' => $peak,
    '失败 Job' => $total['failed'], '执行 P99' => $format($total['runtime_ms'][99] ?? null),
    '就绪后 P99' => $format($total['ready_to_done_ms'][99] ?? null),
    '端到端 P99' => $format($total['end_to_end_ms'][99] ?? null)] as $title => $value)
<section><small>{{ $title }}</small><b>{{ $value }}</b></section>
@endforeach
</div>
<div class="overview">
<div class="plot">
<header><h2>吞吐趋势 <small>Job / 分钟</small></h2><span class="legend"><i></i>入队<i class="done"></i>成功完成</span></header>
<div style="overflow:auto">
<svg viewBox="0 0 848 260" role="img" aria-label="近 {{ $minutes }} 分钟入队与成功完成数量折线图">
<defs><linearGradient id="area" x1="0" y1="0" x2="0" y2="1">
<stop stop-color="#6355d9" stop-opacity=".14"/><stop offset="100%" stop-color="#6355d9" stop-opacity="0"/>
</linearGradient></defs>
@for ($tick=0;$tick<=4;$tick++)
<path d="M60 {{ 220-48*$tick }} H816" stroke="#dfe5ef" stroke-dasharray="4 4"/>
<text x="50" y="{{ 224-48*$tick }}" text-anchor="end">{{ $tick*$scale/4 }}</text>
@endfor
<polygon points="60,220 {{ implode(' ', $points['in']) }} 816,220" fill="url(#area)"/>
@foreach (['in'=>'#6355d9','done'=>'#188579'] as $series=>$color)
<polyline points="{{ implode(' ', $points[$series]) }}" fill="none" stroke="{{ $color }}" stroke-width="3" stroke-linejoin="round" @if ($series==='done') stroke-dasharray="7 4" @endif/>
@foreach ($points[$series] as $point)
<circle cx="{{ explode(',', $point)[0] }}" cy="{{ explode(',', $point)[1] }}" r="3.5" fill="white" stroke="{{ $color }}" stroke-width="2"/>
@endforeach
@endforeach
@foreach ($metrics['trend'] as $minute=>$counts)
@php $x = 60 + $step * $loop->index; @endphp
@if ($loop->index % (int) ceil($minutes/8) === 0)<text x="{{ $x }}" y="247" text-anchor="middle">{{ date('H:i',$minute*60) }}</text>@endif
<rect x="{{ $x-min(27,$step/2) }}" y="10" width="{{ min(54,$step) }}" height="214" fill="transparent" tabindex="0" onclick="this.onmouseenter()" onfocus="this.onmouseenter()" onmouseenter="this.ownerSVGElement.parentElement.nextElementSibling.textContent=this.textContent.trim()"><title>{{ date('H:i',$minute*60) }}　入队 {{ $counts['in'] }}　成功 {{ $counts['done'] }}　失败 {{ $counts['failed'] }}</title></rect>
@endforeach
</svg>
</div>
<small aria-live="polite">悬停或点选折线查看该分钟的数量</small>
</div>
@else
<div class="overview"><p>本窗口暂无吞吐趋势</p>
@endif
<aside class="advice">
@if (!empty($canScale))
@include('conductor::queue-capacity', ['pools' => $capacityPools ?? []])
@endif
<h2>扩缩容建议 <small>15 分钟负载 · {{ $elasticPool ? '弹性池近 15 分钟' : '近 60 分钟' }}有效峰值</small></h2>
@foreach (($fleet['pools'] ?? []) as $role => $pool)
@php
    $target = $stale ? null : ($pool['target'] ?? (($pool['extra'] ?? 0) > 0 ? $pool['pods'] + $pool['extra'] : null));
    if (!(config('conductor.embedded') && !config('conductor.embedded_panel')) && empty($demo)) {
        $target = $targets[$role]['target'] ?? null;
    }
    $rollout = !$stale && !empty($pool['rollout']);
    $history = isset($targets[$role]) && ($stale || !isset($pool['target']))
        && (!isset($targets[$role]['floor']) || isset($targets[$role]['automatic']));
    $change = $target === null || $rollout || $history || $stale ? null : $target - $pool['pods'];
    $action = match (true) {
        $rollout => '发布中',
        isset($targets[$role]['floor']) && $change === null => '临时下限生效',
        $history => '沿用建议',
        $change === null => '暂不估算',
        $change > 0 => '扩容 +'.$change,
        $change < 0 => '缩容 '.$change,
        default => '维持',
    };
@endphp
<div class="pool">
<div class="poolhead">
<span>{{ $role }}</span>
<span class="badge {{ $change < 0 ? 'down' : ($change > 0 ? 'up' : '') }}">{{ $action }}</span>
</div>
@if ($rollout || $history || $stale)
<div>{{ $stale ? '上次采样' : '可见' }} {{ $pool['pods'] }} Pod · 生效目标 {{ $target ?? '—' }} Pod</div>
@else
<div>当前 {{ $pool['pods'] }} → 建议 {{ $target ?? '—' }} Pod</div>
@endif
@if (isset($targets[$role]['floor']))
<small>临时下限 {{ $targets[$role]['floor']['target'] }} Pod · {{ date('H:i:s', $targets[$role]['floor']['expires']) }} 到期</small>
<small>自动建议 {{ $targets[$role]['automatic'] ?? '—' }} Pod</small>
@endif
@if ($history)
<small>沿用 {{ date('H:i:s', $targets[$role]['automatic_time'] ?? $targets[$role]['time']) }} 的建议</small>
@endif
<small>{{ $stale ? '采样已过期' : ($pool['reason'] ?? '等待完整采样') }}</small>
@if (!$stale && !$rollout && isset($pool['recovery']))
@php $progress = $pool['recovery']; @endphp
<small>缩容稳定采样 {{ $progress['stable'] }} / {{ $progress['required'] }} 分钟 ·
@if ($progress['stable'] > 0)
若采样连续，约 {{ $progress['required'] - $progress['stable'] }} 分钟后重新评估缩容
@else
等待完整采样
@endif
</small>
@endif
@if (!$stale && !$rollout && !empty($pool['hold']))
@foreach ($pool['hold'] as $scope => $issue)
@php
    $manual = $issue['reasons']['explicit_release'] ?? 0;
    $retry = $issue['reasons']['exception_retry'] ?? 0;
    $unknown = max(0, $issue['released'] - $manual - $retry);
@endphp
<div class="hold">
<div class="cause">{{ $display($scope) }}</div>
<div>采样瞬间待消费 {{ $issue['ready'] }} · 到期未转入 {{ $issue['due'] }} · 领取超时 {{ $issue['expired'] }}</div>
<small>{{ date('H:i', ($pool['hold_minute']-15)*60) }} – {{ date('H:i', $pool['hold_minute']*60) }} · 最终失败 {{ $issue['failed'] }} · 回队 {{ $issue['released'] }} 次</small>
@if ($issue['released'])
<small>主动回队 {{ $manual }} · 异常重试 {{ $retry }}@if ($unknown) · 未分类 {{ $unknown }}@endif</small>
@endif
@if (!empty($issue['jobs']))
<details><summary>主要任务（按失败与回队次数）</summary>
@foreach ($issue['jobs'] as $name => $events)
<div title="{{ $name }}">{{ class_basename($name) }}<small>失败 {{ $events['failed'] }} · 回队 {{ $events['released'] }} 次</small></div>
@endforeach
</details>
@endif
</div>
@endforeach
@endif
@if (!$stale && ($pool['processes'] ?? 0) > 0)<div><small>现有 Pod 内增加 {{ $pool['processes'] }} 进程</small></div>@endif
</div>
@endforeach
<small>稳定 {{ $elasticPool ? 5 : 15 }} 分钟，成功样本不足 30 时观察 {{ $elasticPool ? 10 : 30 }} 分钟 · 每次最多减 1 个，至少保留 2 个</small></aside>

</div>
@if (!empty($metrics['tail']['top']))
@php
    $tail = $metrics['tail'];
    $shortJob = static fn ($name) => class_basename(substr($name, (strrpos($name, ' / ') ?: -3) + 3));
    $queueOf = static fn ($name) => $display(substr($name, 0, (int) strrpos($name, ' / ')));
@endphp
<h2>端到端 P99 贡献 Top 5 <small>全局 {{ $format($total['end_to_end_ms'][99]) }} · 同桶及以上 {{ $tail['total'] }} / {{ $total['end_to_end_ms']['n'] }} 次</small></h2>
<details><summary>命中 P99 所在桶 · {{ $shortJob(array_key_first($tail['boundary'])) }} · 共 {{ count($tail['boundary']) }} 组</summary>
@foreach ($tail['boundary'] as $name => $hits)
<p>{{ $shortJob($name) }} · {{ $queueOf($name) }} · {{ $hits }} 次</p>
@endforeach
</details>
<section><table><thead><tr><th>Job / 队列</th><th>同桶及以上</th><th>其中同桶</th><th>端到端 P99</th><th>就绪后 P99</th><th>等待 P99</th><th>执行 P99</th></tr></thead><tbody>
@foreach ($tail['top'] as $name => $hits)
<tr><td title="{{ $name }}"><span class="job-name">{{ $shortJob($name) }}</span><small>{{ $queueOf($name) }}</small></td>
<td>{{ $hits }}</td><td>{{ $tail['boundary'][$name] ?? 0 }}</td>
@foreach (['end_to_end_ms','ready_to_done_ms','queue_wait_ms','runtime_ms'] as $key)
<td>{{ $format($metrics['groups']['jobs'][$name][$key][99] ?? null) }}</td>
@endforeach
</tr>
@endforeach
</tbody></table></section>
<p>按全局 P99 所在耗时桶及以上的成功次数排序，同桶无法精确区分先后。各列为该组独立分位数，不可相加。等待按开始时间统计，就绪后从最后一次就绪算到成功，排除主动延迟、此前尝试和退避。</p>
@endif
@if (!empty($memoryDetail))
@include('conductor::queue-container-memory', $memoryDetail + ['instance' => $memoryScope])
<div class="mem-head">
@else
<div id="memory" class="mem-head">
@endif
<h2>任务内存开销 Top 5 <small>最近 {{ $minutes }} 个完整分钟 · 单次峰值增量</small></h2>
<form action="#memory" method="get"><input type="hidden" name="minutes" value="{{ $minutes }}">
<label>Pod / 容器　<select name="memory" onchange="this.form.submit()">
<option value="all">全部容器</option>
@foreach (array_unique(array_merge(array_keys($leaders), array_keys($fleet['instances'] ?? []), [$memoryScope])) as $scope)
@if ($scope !== 'all')
<option value="{{ $scope }}" {{ $memoryScope === $scope ? 'selected' : '' }}>{{ rtrim($scope, '/') }}</option>
@endif
@endforeach
</select></label>
</form></div>
@if (!empty($metrics['memory']['partial']))
<p class="warn">部分采样达到上限，排名可能不完整。</p>
@endif
@if (!$ranking)
<p>所选范围暂无任务内存样本。运行中或被 OOM 终止且未上报的任务不会进入排名。</p>
@else
<section><table><thead><tr><th>Job / 队列</th><th>峰值增量 (MiB)</th><th>结束净增 (MiB)</th><th>Pod / 容器</th><th>进程 PID</th><th>上报时间</th><th>结果</th></tr></thead>
<tbody>
@foreach ($ranking as $item)
<tr><td title="{{ $item['job'] }}"><span class="job-name">{{ $loop->iteration }}　{{ class_basename($item['job']) }}</span>
<small>{{ $display($item['connection'].' / '.$item['queue']) }}</small></td>
<td><span class="mem-bar"><i style="width:{{ round(100 * $item['peak'] / max(0.01, reset($ranking)['peak']), 2) }}%"></i></span><span class="mem-peak">{{ $item['exact'] ? '' : '≥ ' }}{{ number_format($item['peak'], 2) }}</span></td>
<td>{{ $item['net'] > 0 ? '+' : '' }}{{ number_format($item['net'], 2) }}</td>
<td>{{ rtrim($item['instance'], '/') }}</td><td>{{ $item['pid'] ?: '—' }}</td>
<td>{{ date('H:i:s', $item['time']) }}</td><td>{{ ['done'=>'完成','released'=>'释放','failed'=>'失败'][$item['type']] ?? '—' }}</td></tr>
@endforeach
</tbody></table></section>
<p>每种 Job 取单次 PHP 分配内存峰值相对开始时的最大增量，右侧为同一次执行的净变化。≥ 表示仅能估算下限。未上报结束事件的任务不计入，数值不能相加推算容器内存。</p>
@endif
<h2 id="idle">空闲队列与资源回收</h2>
@if ($stale || !isset($fleet['idle']))
<p>快照过期或采样不完整，暂不估算可回收进程。</p>
@elseif (!$fleet['idle'])
<p>暂无连续 15 分钟无事件且当前无待处理任务的监听队列。</p>
@else
@php
    $idle = $fleet['idle'];
    $candidates = array_filter($idle, static fn ($item) => $item['reduce'] > 0);
@endphp
<div class="cards">
<section><small>空闲队列</small><b>{{ count($idle) }}</b></section>
<section><small>连续空闲 ≥ 24 小时</small><b>{{ count(array_filter($idle, static fn ($item) => $item['minutes'] >= 1440)) }}</b></section>
<section><small>可评估减配的队列</small><b>{{ count($candidates) }}</b></section>
<section><small>预计最多可减进程</small><b>{{ array_sum(array_column($idle, 'reduce')) }}</b></section>
</div>
<p>按可减进程排序。仅估算独占进程，不能与 Pod 缩容建议相加。请核对周任务、定时高峰和容灾要求后再调整。</p>
<section style="max-height:420px"><table><thead><tr><th>队列</th><th>消费组</th><th>连续观测空闲</th><th>监听 Pod</th><th>监听进程</th><th>最多可减进程</th><th>判断依据与建议</th></tr></thead>
<tbody>
@foreach ($idle as $label => $entry)
<tr><td>{{ $display($label) }}</td><td>{{ $entry['role'] ?: '未知' }}</td>
<td>{{ intdiv($entry['minutes'], 60) }} 小时 {{ $entry['minutes'] % 60 }} 分</td>
<td>{{ $entry['instances'] }}</td><td>{{ $entry['workers'] }}{{ $entry['shared'] ? '（共享）' : '' }}</td>
<td><strong style="color:#6355d9">{{ $entry['reduce'] ?: '—' }}</strong></td><td>{{ $entry['action'] }}</td></tr>
@endforeach
</tbody></table></section>
@endif
<details><summary>如何判断空闲？</summary>
<p>最近 15 个完整分钟无入队、开始、完成、失败或回队事件，且当前没有待消费、延迟、已领取、顺序等待或失败阻塞的任务。连续时长从首次满足条件的采样开始，采样中断重新计时。</p>
<p>连续空闲满 24 小时，且同组所有 Pod 的独占监听数一致并稳定 60 分钟，按每个 Pod 保留 1 个进程估算。共享监听和跨组队列不计入可减数量。只提供配置评估，不自动回收。</p></details>
@include('conductor::queue-cluster')
<h2>消费者与容器 <small>最近 90 秒内有轮询心跳</small></h2>
@if (empty($fleet['instances']))
<p>暂无消费者心跳。请核对采集开关和 Worker 版本。</p>
@else
<section><table><thead><tr><th>Pod 名称</th><th>容器名</th><th>消费者</th><th>监听队列</th><th>CPU 用量 / 上限（核）</th><th>内存占用 / 上限（MiB）</th><th>最近心跳</th></tr></thead>
<tbody>
@foreach ($fleet['instances'] as $instance)
<tr><td>{{ $instance['pod'] }}</td><td>{{ $instance['container'] ?? '未上报' }}</td><td>{{ $instance['workers'] }}</td>
<td><details><summary>{{ count($instance['queues']) }} 个队列</summary>
@foreach ($instance['queues'] as $name=>$count)<div>{{ $display($name) }} × {{ $count }}</div>@endforeach
</details></td>
<td>{{ $instance['usage']['cpu'] ?? '—' }} / {{ $instance['usage']['cores'] ?? '—' }}</td>
<td>
<a class="mem-link" title="查看容器内存详情和任务 Top 5" href="?minutes={{ $minutes }}&amp;memory={{ rawurlencode($instance['pod'].'/'.($instance['container'] ?? '')) }}#memory">{{ $instance['usage']['memory'] ?? '—' }} / {{ $instance['usage']['limit'] ?? '—' }} ↗</a>
</td>
<td>{{ date('H:i:s',$instance['seen']) }}</td></tr>
@endforeach
</tbody></table></section>
<p>心跳统计包含空闲进程，长任务可能漏计，退出进程短时间内可能仍显示。容器按 Pod 和容器名去重。CPU 为两次采样间平均核数，内存含缓存。未采集或未设限显示 —。</p>
@if ((config('conductor.embedded') && !config('conductor.embedded_panel')))
<h2>按队列估算容量</h2>
<section><table><thead><tr><th>队列</th><th>消费组</th><th>消费者</th><th>容器</th><th>待处理</th><th>现有 Pod 内增加进程</th><th>队列扩容缺口</th><th>消费组 Pod 建议</th></tr></thead>
<tbody>
@foreach ($fleet['capacity'] as $name=>$item)
<tr><td>{{ $display($name) }}</td><td>{{ $item['role'] ?: '—' }}</td><td>{{ $item['workers'] }}</td><td>{{ $fleet['containers'] === null ? '—' : $item['instances'] }}</td><td>{{ $item['backlog'] ?? '—' }}</td>
<td>{{ $stale || $item['processes'] === null ? '—' : '+'.$item['processes'] }}</td><td class="up">{{ $stale || $item['extra'] === null ? '—' : $item['extra'] }}</td>
@php
    $group = $fleet['pools'][$item['role']] ?? null;
    $goal = !(config('conductor.embedded') && !config('conductor.embedded_panel')) && empty($demo)
        ? ($targets[$item['role']]['target'] ?? null) : ($stale ? null : ($group['target'] ?? null));
@endphp
<td>{{ $goal === null ? '—' : ($group['pods'] ?? '—').' → '.$goal }}</td></tr>
@endforeach
</tbody></table></section>
@else
@include('conductor::queue-throughput')
@endif
<details><summary>如何估算 Pod 数量？</summary><p>配置了进程上限的消费组先使用现有 Pod 内的自动扩容余量，按单队列配置上限估算额外 Pod；smart-worker 按{{ config('conductor.elastic_workers') ? '每 Pod 配置上限' : '固定并发' }}估算。跨组和共享并发上限的队列不单独分配。每分钟需求为 15 分钟平均入队量加上待消费和已到期任务的十分之一。单 Pod 每分钟容量按该队列最大消费者数 × 45 秒 ÷ 执行 P90 秒数估算。各队列共享 Pod，取最大缺口。遇到失败、释放、过期领取、样本不足、心跳不一致或快照过期时跳过该队列。</p><p>缩容按整个消费组判断，表中同组建议不可累加。扩容优先使用当前有效缺口。弹性 smart-worker 要求相同 Pod 连续稳定 5 分钟，低于 30 条成功耗时样本时需 10 分钟，参考最近 15 分钟峰值。其他消费组分别为 15、30 和 60 分钟。按已领取数与消费需求估算峰值，预留 25% 容量，共用进程池合并需求，跨组队列按全量计入各组。最近 5 次采样有领取超时、顺序阻塞、最终失败或回队时维持。待消费和到期未转入在弹性池只保护当次采样，其余消费组保护 5 次。独占队列若待消费数不超过空闲进程数、队头未持续阻塞且等待不超过 5 秒、近 15 分钟等待样本至少 15 条且等待 P99 不超过 5 秒，则瞬时排队只计入负载，不单独阻止缩容。展示最近一次触发的采样及其前 15 个完整分钟的事件。回队保护按配置扣除主动等待和低于阈值的少量异常重试，不影响原始统计。回队按次数计，同一个任务可能多次回队，主动回队可能是等待锁或限流。每次最多减 1 个，至少保留 2 个。建议仅依据队列负载，请复核长周期峰值、CPU、内存和容灾配置，面板不会自动调整副本。</p></details>
@endif
@if ($total)
<h2>队列事件与耗时 · {{ $minutes }} 分钟累计</h2>
<p>按成功完成计吞吐。等待从任务可执行时算起，按开始尝试统计，包含重试。执行耗时只计成功的那次处理。端到端 P99 从首次入队到成功完成，包含计划延迟、顺序等待、回队和重试。缺失耗时不计入样本。分位数为近似上界，样本不足时请结合样本量判断。</p>
<label>筛选队列或 Job　<input id="filter" type="search" placeholder="输入名称" oninput="document.querySelectorAll('tr[data-label]').forEach(r=>r.hidden=!r.dataset.label.toLowerCase().includes(this.value.toLowerCase()))"></label>
@foreach (['queues' => '队列', 'jobs' => 'Job 类型'] as $level => $caption)
<h3>{{ $caption }} · {{ count($metrics['groups'][$level]) }} 组</h3>
<section><table>
<thead><tr><th rowspan="2">{{ $level === 'jobs' ? 'Job / 队列' : '队列' }}</th>
@foreach (['入队','开始执行','成功完成','最终失败','释放回队','成功/分'] as $label)<th rowspan="2">{{ $label }}</th>@endforeach
<th colspan="4">执行耗时</th><th colspan="4">排队等待</th><th colspan="2">首次入队至完成</th><th colspan="2">最后就绪至完成</th></tr>
<tr>@foreach (['样本','P90','P95','P99','样本','P90','P95','P99','样本','端到端 P99','样本','就绪后 P99'] as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
<tbody>
@foreach ($metrics['groups']['all'] + $metrics['groups'][$level] as $name => $row)
<tr @if ($name !== '全部') data-label="{{ $display($name) }}" @endif>
@php
    $label = $display($name);
    $split = $level === 'jobs' ? strrpos($label, ' / ') : false;
@endphp
<td title="{{ $label }}">
@if ($split !== false)
    @php
        $job = substr($label, $split + 3);
        $command = 'ArtisanCommandJob · ';
        $artisan = str_starts_with($job, $command);
    @endphp
    <span class="job-name">{{ $artisan ? substr($job, strlen($command)) : class_basename($job) }}</span>
    <small>{{ substr($label, 0, $split) }}{{ $artisan ? ' · Artisan' : '' }}</small>
@else
    {{ $label }}
@endif
</td>
@foreach (['in','started','done','failed','released'] as $column)
<td class="{{ $column === 'failed' && $row[$column] ? 'warn' : '' }}">{{ $row[$column] }}</td>
@endforeach
<td>{{ round($row['done']/$minutes, 2) }}</td>
@foreach (['runtime_ms','queue_wait_ms'] as $metric)
<td>{{ $row[$metric]['n'] }}</td>
@foreach ([90,95,99] as $p)<td>{{ $format($row[$metric][$p] ?? null) }}</td>@endforeach
@endforeach
<td>{{ $row['end_to_end_ms']['n'] ?? 0 }}</td>
<td>{{ $format($row['end_to_end_ms'][99] ?? null) }}</td>
<td>{{ $row['ready_to_done_ms']['n'] ?? 0 }}</td>
<td>{{ $format($row['ready_to_done_ms'][99] ?? null) }}</td>
</tr>
@endforeach
</tbody></table></section>
@endforeach
<p>各列按事件发生时间计数，跨窗口的 Job 可能只出现一次。采集为尽力而为，发布初期和采集中断时可能低估吞吐。峰值反映实际完成量，不能代表压测容量。</p>
@endif
<h2>Redis 队列快照 <small>采样时点的任务数</small></h2>
<p>顺序等待按目标队列统计，同组前序最终失败会暂存组内剩余步骤，后续独立投递继续。手动重试从失败步骤起排到队尾。旧版失败阻塞需重试队头。两列“其中”是子集，不重复计入总量。</p>
@php
    $retired = config('conductor.retired_queues', []);
    $activeRows = $retiredRows = [];
    $attention = false;
    foreach ($snapshot['rows'] as $row) {
        if (!in_array($row['queue'], $retired[$row['connection']] ?? [], true)) {
            $activeRows[] = $row;
            continue;
        }
        $retiredRows[] = $row;
        $attention = $attention || $row['data_status'] !== 'ok'
            || array_sum(array_intersect_key($row, array_flip(['ready_count', 'ordered_waiting', 'ordered_failed',
                'delayed_count', 'due_delayed_count', 'reserved_count', 'expired_reserved_count']))) > 0;
    }
@endphp
@include('conductor::queue-inventory', ['rows' => $activeRows])
@if ($retiredRows)
<details class="retired-queues" @if ($attention) open @endif>
<summary @if ($attention) class="warn" @endif>已停用队列（{{ count($retiredRows) }}） · {{ $attention ? '有残留或采样异常' : '无残留' }}</summary>
@include('conductor::queue-inventory', ['rows' => $retiredRows])
</details>
@endif
<p>延迟集合含定时任务和延迟重试。到期后需由消费者转回待消费。取出未确认包括正在执行和失联后尚未回收的任务。超过 retry_after 可被重新投递，不代表最终失败。队头未变表示连续观察到同一任务的时长，无法反映完整等待时间。</p>
@endif
</main>
@if (!(config('conductor.embedded') && !config('conductor.embedded_panel')))
@include('conductor::queue-sidebar')
@endif
</body></html>
