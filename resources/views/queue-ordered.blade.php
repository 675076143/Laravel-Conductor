<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Conductor · 串行队列</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f6f6f8;color:#202127;font:14px/1.55 system-ui,"PingFang SC",sans-serif;font-variant-numeric:tabular-nums}
main{max-width:1320px;margin:auto;padding:24px clamp(14px,3vw,34px)}
h1{font-size:19px;margin:0}nav,header,footer,.tools{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
a,input,select{font:inherit;background:white;border:1px solid #dcdde3;padding:6px 12px;border-radius:8px;text-decoration:none;color:inherit}
a:hover,summary{color:#6355d9}small,p,th,footer{font-size:13px;color:#737681;font-weight:400}
.cards,section{background:white;border:1px solid #e4e5e9;border-radius:16px;overflow:auto;margin:18px 0}
.cards{display:grid;grid-template-columns:repeat(4,1fr);padding:18px 0}.cards div{padding:0 20px;border-left:1px solid #eeeef1}.cards div:first-child{border:0}
b{font-size:23px;display:block}.cards div:nth-child(2) b{color:#6355d9}
table{border-collapse:collapse;width:100%;white-space:nowrap}th,td{text-align:left;padding:14px 16px;border-bottom:1px solid #eeeef1}
tr:last-child td{border:0}td:first-child{white-space:normal;overflow-wrap:anywhere;min-width:220px;max-width:340px}
td small{display:block;margin-top:3px}tbody tr:hover{background:#fafaff}
span{display:inline-block;padding:3px 9px;border-radius:7px;font-size:12px;color:#6254be;background:#f0edff}
.running{background:#e5f6f2;color:#147568}.released,.due{background:#fff3dc;color:#94600a}.blocked{background:#ffecee;color:#b9384a}
.empty{padding:46px 18px;text-align:center;color:#737681}
@media(max-width:680px){.cards{grid-template-columns:1fr 1fr;gap:14px 0}input{max-width:100%}}
</style>
@include('conductor::queue-tables')
</head>
<body><main>
<nav><h1>串行队列</h1><div class="tools"><a href="{{ route(config('conductor.route_name').'.panel', [], false) }}">← 队列监控</a><a href="{{ route(config('conductor.route_name').'.failed', [], false) }}">失败任务 ↗</a></div></nav>
@if ($result === null)
<section class="empty">Redis 观测暂不可用，无法判断是否有任务等待。<a href="?page={{ $page }}">重新加载</a></section>
@else
@php
    $states = ['queued'=>'待领取','running'=>'执行中','released'=>'等待重试','due'=>'已到重试时间','blocked'=>'失败阻塞','unknown'=>'状态未知'];
    $rows = collect($result['rows'])->sortByDesc('wait');
    $duration = static fn ($s) => $s === null ? '—' : ($s < 60 ? $s.' 秒' : ($s < 3600 ? intdiv($s,60).' 分 '.($s % 60).' 秒' : intdiv($s,3600).' 小时 '.intdiv($s%3600,60).' 分'));
@endphp
<p>{{ date('H:i:s') }} 读取 · 本页按队首等待时长排序 · 仅展示最近 7 天有观测事件且仍有队头的 Key</p>
<div class="cards">
<div><small>本页活跃 Key</small><b>{{ $rows->count() }}</b></div>
<div><small>排队中的 Job</small><b>{{ $rows->sum('count') }}</b></div>
<div><small>最长等待</small><b>{{ $duration($rows->max('wait')) }}</b></div>
<div><small>失败阻塞</small><b>{{ $rows->where('state','blocked')->count() }}</b></div>
</div>
<header><div class="tools">
<input type="search" id="query" placeholder="搜索 Key、Job 或 Pod" aria-label="搜索本页">
<select id="state" aria-label="筛选状态"><option value="">全部状态</option>
@foreach($states as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
</select></div><a href="?page={{ $page }}">刷新</a></header>
<section>
<table><thead><tr><th>串行 Key</th><th>当前 Job / 消费池</th><th>最近状态</th><th>本次执行</th><th>等待数</th><th>队首等待</th></tr></thead>
<tbody>
@foreach($rows as $row)
<tr data-state="{{ $row['state'] }}">
<td title="{{ $row['key'] }}">{{ $row['key'] }}<small>{{ $row['pod'] ?? '' }}</small></td>
<td title="{{ $row['id'] }}">{{ $row['name'] ?? '—' }}<small>{{ $row['queue'] ?? '—' }}</small></td>
<td><span class="{{ $row['state'] }}">{{ $states[$row['state']] }}</span>
@if($row['state']==='released')<small>{{ date('m-d H:i:s',$row['until']) }} 可重试</small>@endif
</td>
<td>{{ $row['state']==='running' ? $duration(max(0,time()-$row['time'])) : '—' }}
@if(!empty($row['attempt']))<small>第 {{ $row['attempt'] }} 次领取</small>@endif</td>
<td>{{ $row['count'] }}</td><td>{{ $duration($row['wait']) }}</td>
</tr>
@endforeach
</tbody></table>
<div class="empty" id="empty" @if($rows->isNotEmpty()) hidden @endif>{{ $rows->isEmpty() ? '本页暂无观测到的活跃串行任务' : '本页没有匹配的任务' }}</div>
</section>
<footer>等待数不含正在处理的队头。执行时长自领取起算，异常退出后状态可能滞后。<div class="tools">
@if($page>1)<a href="?page={{ $page-1 }}">上一页</a>@endif
第 {{ $page }} 页
@if($result['more'])<a href="?page={{ $page+1 }}">下一页</a>@endif
</div></footer>
<script>
const query=document.getElementById('query'), state=document.getElementById('state');
function filterRows(){
    const term=query.value.trim().toLowerCase();
    let shown=0;
    document.querySelectorAll('tbody tr').forEach(row=>{
        row.hidden=!!(state.value && row.dataset.state!==state.value) || !row.textContent.toLowerCase().includes(term);
        if(!row.hidden) shown++;
    });
    document.getElementById('empty').hidden=shown>0;
}
query.oninput=state.onchange=filterRows;
</script>
@endif
</main></body></html>
