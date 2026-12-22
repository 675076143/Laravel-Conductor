@php
    $fmt = static fn ($value) => $value === null ? '—' : number_format($value, 1);
    $limit = $latest['limit'] ?? null;
    $ratio = $limit ? round(100 * $latest['used'] / $limit, 1) : null;
    $peak = $history ? max(array_column($history, 1)) : null;
    $scale = max(1, $peak ?? 0, $limit ?? 0);
@endphp
<style>
#memory.container-memory{scroll-margin-top:20px;margin-top:32px}
.container-memory header{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:12px}
.container-memory h2{margin:0}.container-memory .cm-scope{overflow-wrap:anywhere;color:#6255c9;font-weight:600}
.cm-body{background:#fff;border:1px solid #e4e5e9;border-radius:16px;padding:20px;font-variant-numeric:tabular-nums}
.cm-metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:18px;margin:18px 0}
.cm-metrics strong{display:block;font-size:20px;white-space:nowrap;margin:5px 0}
.cm-meter{height:6px;background:#eeeef6;border-radius:5px;overflow:hidden;margin-top:10px}
.cm-meter i{display:block;height:100%;background:#6355d9}.cm-meter i.hot{background:#cb5048}
.cm-axis{display:flex;justify-content:space-between;color:#737681;font-size:12px}
.cm-chart{display:block;width:100%;height:130px;margin:8px 0}
.cm-body summary{font-weight:600}.cm-body section{box-shadow:none}
</style>
<div id="memory" class="container-memory">
<header><h2>容器内存详情 <small>MiB</small></h2><span class="cm-scope">{{ $instance }}</span></header>
<div class="cm-body">
@if ($latest)
<div>已用 <strong>{{ $fmt($latest['used']) }}</strong> / {{ $fmt($limit) }} MiB
@if ($ratio !== null) · {{ $ratio }}% · 剩余 {{ $fmt(max(0, $limit - $latest['used'])) }} MiB @endif
<small>　{{ date('H:i:s', $latest['time']) }} 采样</small></div>
@if ($ratio !== null)
<div class="cm-meter"><i class="{{ $ratio >= 90 ? 'hot' : '' }}" style="width:{{ min(100, $ratio) }}%"></i></div>
@endif
<div class="cm-metrics">
@foreach (['working'=>'估算工作集','anon'=>'匿名内存','file'=>'文件缓存','peak'=>'容器峰值','oom'=>'OOM Kill 累计次数'] as $key=>$label)
<div><small>{{ $label }}</small><strong>{{ $key === 'oom' ? ($latest[$key] ?? '—') : $fmt($latest[$key]) }}</strong></div>
@endforeach
</div>
<small>工作集按已用减去非活跃文件缓存估算。各项有重叠，不能相加。峰值和 OOM 次数来自 cgroup 计数器，未设限或不可用显示 —。</small>
@else
<p>暂无 90 秒内的内存明细。旧版本、消费者长时间忙碌或无读取权限时可能缺失。</p>
@endif
@if ($history)
<p>近 {{ $minutes }} 分钟 · 已用内存趋势　采样峰值 {{ $fmt($peak) }} MiB　{{ count($history) }} / {{ $minutes }} 个采样点</p>
<div class="cm-axis"><span>{{ $fmt($scale) }} MiB</span><span>缺失分钟留空</span></div>
<svg class="cm-chart" viewBox="0 0 900 130" preserveAspectRatio="none" role="img" aria-label="容器已用内存趋势">
<path d="M4 5H896 M4 65H896 M4 125H896" fill="none" stroke="#e8e9ef" stroke-dasharray="4 5"/>
@php $previous = null; @endphp
@foreach ($history as $index => [$at, $used])
@php
    $x = 4 + 892 * $index / ($minutes - 1);
    $y = 125 - 120 * $used / $scale;
@endphp
@if ($previous && $previous[0] + 1 === $index)
<line x1="{{ $previous[1] }}" y1="{{ $previous[2] }}" x2="{{ $x }}" y2="{{ $y }}" stroke="#6355d9" stroke-width="2.5" vector-effect="non-scaling-stroke"/>
@endif
<circle cx="{{ $x }}" cy="{{ $y }}" r="3" fill="#6355d9"><title>{{ date('H:i:s', $at) }} · {{ $fmt($used) }} MiB</title></circle>
@php $previous = [$index, $x, $y]; @endphp
@endforeach
</svg>
<div class="cm-axis"><span>{{ date('H:i', time() - ($minutes - 1) * 60) }}</span><span>{{ date('H:i') }}</span></div>
@endif
@if (!empty($latest['processes']))
<details open><summary>进程常驻内存 Top 10</summary>
<section><table><thead><tr><th>进程 PID</th><th>Job / 队列</th><th>采样时状态</th><th>常驻内存 RSS</th><th>匿名页</th><th>文件映射</th><th>共享内存</th></tr></thead><tbody>
@foreach ($latest['processes'] as $row)
<tr><td>{{ $row['pid'] }}</td>
@if ($job = $row['job'] ?? null)
<td>{{ $job['name'] }} <small>{{ $job['queue'] }}</small></td>
<td>{{ $job['running'] ? '执行中' : '最近结束' }} · {{ date('H:i:s', $job['at']) }} {{ $job['running'] ? '开始' : '结束' }}</td>
@else
<td>暂无任务记录</td><td>—</td>
@endif
<td>{{ $fmt($row['rss']) }}</td><td>{{ $fmt($row['RssAnon']) }}</td><td>{{ $fmt($row['RssFile']) }}</td><td>{{ $fmt($row['RssShmem']) }}</td></tr>
@endforeach
</tbody></table></section>
<small>最多检查同一 cgroup 前 256 个进程。RSS 含共享页，不能求和推算容器占用。最近结束仅供排查，常驻内存包含此前任务和框架开销，不能全部归因于该 Job。</small>
</details>
@elseif ($latest)
<p>没有可读取的同组进程明细。</p>
@endif
</div></div>
