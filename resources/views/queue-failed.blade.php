<!doctype html>
<html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>失败任务 · 队列监控</title>
<style>
*{box-sizing:border-box}body{background:#f4f5f8;color:#232c40;font:14px/1.6 system-ui,sans-serif;margin:0}
main{max-width:1450px;margin:auto;padding:32px 4%}header,footer{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:18px 22px}
h1{font-size:22px;margin:0}a,summary,button{color:#6845db;text-decoration:none;cursor:pointer}section{background:white;border:1px solid #e2e5ec;border-radius:12px;overflow:auto;margin-top:16px}
input[type=search]{padding:10px 16px;border:1px solid #ccd3e0;border-radius:24px;width:min(320px,100%)}table{width:100%;border-collapse:collapse;text-align:left;font-variant-numeric:tabular-nums}
td,th{padding:14px 22px;border-bottom:1px solid #e5e8ee;white-space:nowrap}th{background:#f6f7fa;font-size:13px}td:first-child{width:60%;white-space:normal;overflow-wrap:anywhere;min-width:255px}
summary{font-weight:600;list-style:none}summary:hover,a:hover{text-decoration:underline}small,footer{color:#6b758b;font-size:13px}
button{background:#f1edff;border:0;border-radius:7px;padding:8px 12px;font-weight:600}button:disabled{color:#767d90;cursor:default;background:#eee}
dialog{width:min(460px,calc(100vw - 32px));max-width:none;max-height:calc(100dvh - 36px);padding:0;border:0;border-radius:18px;box-shadow:0 22px 80px #10162c3d;color:#20283c;text-align:left;white-space:normal;overflow-wrap:anywhere;font:14px/1.6 system-ui,sans-serif}
dialog::backdrop{background:#111a324f;backdrop-filter:blur(3px)}
dialog form{padding:24px}dialog h2{display:flex;align-items:center;gap:12px;font-size:19px;margin:0 0 20px}
dialog svg{flex:none;width:36px;height:36px;padding:8px;border-radius:11px;background:#f0ecff;color:#6942da}
dialog dl{display:grid;grid-template-columns:54px minmax(0,1fr);gap:8px 10px;margin:0;background:#f6f7fa;padding:14px 16px;border-radius:10px}
dialog dt{color:#69768b}dialog dd{margin:0;font-weight:550}dialog code{font-size:12px;color:#556176;font-weight:400}
dialog p{color:#59667c;margin:16px 0 12px}dialog label{display:flex;align-items:center;gap:9px;cursor:pointer}
dialog input[type=checkbox]{width:16px;height:16px;accent-color:#6942da;margin:0}
.actions{display:flex;justify-content:flex-end;gap:10px;border-top:1px solid #e7eaf0;margin-top:22px;padding-top:18px}
.actions button{font:inherit;font-weight:550;padding:8px 18px;background:white;border:1px solid #d9dfea;color:#354156;border-radius:9px}
.actions button[type=submit]{background:#6942da;color:white;border-color:transparent}
.actions button[type=submit]:disabled{background:#eae6f8;color:#81769e;cursor:not-allowed}
.actions button:enabled:hover{filter:brightness(.94)}
@media(max-width:480px){dialog form{padding:18px}.actions button{flex:1;padding:9px 6px}}
p{overflow-wrap:anywhere}.notice{background:#e4ecff;padding:14px;color:#294572}td:last-child,th:last-child{text-align:right}
.params{background:#f6f7fa;border:1px solid #e5e8ee;border-radius:10px;padding:14px;max-width:min(64vw,780px);max-height:360px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font:13px/1.65 monospace;color:#354156;text-align:left}
</style>@if (!(config('conductor.embedded') && !config('conductor.embedded_panel')))
@include('conductor::queue-tables')
@endif
</head><body><main>
<a href="{{ route(config('conductor.route_name').'.panel') }}">← 队列监控</a>
@if (!empty($demo))<p class="notice">本地模拟数据 · 重试不会投递业务任务</p>
@elseif (session('queue_retry_status'))<p class="notice" role="status">{{ session('queue_retry_status') }}</p>@endif
@if (config('conductor.legacy_failure_prefix'))
<p><a href="?legacy=0">Conductor</a> · <a href="?legacy=1">迁移前的失败记录</a></p>
@endif
<section>
<header><h1>失败任务 <small>{{ request()->boolean('legacy') && config('conductor.legacy_failure_prefix') ? '迁移前' : '最近失败记录' }} · 第 {{ $page }} 页</small></h1>
<input type="search" placeholder="本页搜索 Job、队列或 ID" aria-label="搜索失败任务" oninput="document.querySelectorAll('tr[data-job]').forEach(r=>r.hidden=!r.textContent.toLowerCase().includes(this.value.toLowerCase()))"></header>
<table><thead><tr><th>Job</th><th>执行耗时</th><th>失败时间</th><th>重试</th></tr></thead><tbody>
@if ($result === null)
<tr><td colspan="4">无法读取 Conductor 失败记录，请稍后刷新。</td></tr>
@else
@forelse ($result['rows'] as $job)
<tr data-job><td>
<details><summary title="{{ $job['name'] }}">{{ $job['short'] }}</summary>
<p>Job ID　{{ $job['id'] }}<br>异常类型　{{ $job['error'] }}<br>连接　{{ $job['connection'] }}</p>
@if ($job['retry'])<p>重试 ID　{{ $job['retry']['id'] ?? '—' }} · {{ $job['retry']['status'] ?? '—' }}</p>@endif
@if (empty($demo) && request()->user()?->can(config('conductor.retry_ability', 'retryConductor')))
<strong>投递参数</strong> <small>部分敏感字段已隐藏</small>
<pre class="params" data-parameters="{{ $job['id'] }}" aria-live="polite">正在读取…</pre>
@endif
</details>
<small>队列 {{ $job['queue'] }}　·　尝试 {{ $job['attempts'] ?? '—' }} 次
@if (!empty($job['tags'])) · 标签 {{ $job['tags'] }}@endif
</small></td>
<td>{{ $job['runtime'] === null ? '—' : $job['runtime'].' s' }}</td>
<td>{{ date('Y-m-d H:i:s', $job['failed']) }}</td>
<td>
@if ($job['eligible'] && request()->user()?->can(config('conductor.retry_ability', 'retryConductor')))
<button type="button" onclick="this.nextElementSibling.showModal()">↻ 重试</button>
<dialog aria-labelledby="retry-title-{{ $loop->index }}" onclose="this.querySelector('form').reset();this.querySelector('[type=submit]').disabled=true">
<form @if (!empty($demo)) method="dialog" @else method="post" action="{{ route(config('conductor.route_name').'.retry', ['id'=>$job['id']]) }}" @endif>
@if (empty($demo)) @csrf @endif
<h2 id="retry-title-{{ $loop->index }}">
<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11a9 9 0 1 1 2 7M3 4v7h7"/></svg>
重新投递任务</h2>
<dl>
<dt>任务</dt><dd>{{ $job['short'] }}</dd>
<dt>队列</dt><dd>{{ $job['queue'] }}</dd>
<dt>Job ID</dt><dd><code>{{ $job['id'] }}</code></dd>
</dl>
<p>任务可能已部分执行。新版有序任务会把失败步骤及同组未执行的步骤追加到同一键的队尾。请核对后续写入，避免覆盖较新的配置。重试前，请确认不会重复发送通知、扣款或写入数据。</p>
<input type="hidden" name="legacy" value="{{ (int) (request()->boolean('legacy') && config('conductor.legacy_failure_prefix')) }}">
<input type="hidden" name="page" value="{{ $page }}">
<label><input required type="checkbox" name="confirm" value="1" onchange="this.form.querySelector('[type=submit]').disabled=!this.checked">我已核实，可以安全重试</label>
<div class="actions">
<button type="button" onclick="this.closest('dialog').close()">取消</button>
<button type="submit" disabled>{{ !empty($demo) ? '模拟重试' : '确认重试' }}</button>
</div>
</form></dialog>
@else
<small>{{ $job['retry'] ? '已重试' : '不可重试' }}</small>
@endif
</td></tr>
@empty
<tr><td colspan="4">暂无失败任务</td></tr>
@endforelse
@endif
</tbody></table>
<footer><span>每页最多 50 条 · 点击 Job 名称展开详情</span>
@if ($page > 1)<a href="?legacy={{ (int) request()->boolean('legacy') }}&amp;page={{ $page-1 }}">上一页</a>@endif
@if (!empty($result['more']))<a href="?legacy={{ (int) request()->boolean('legacy') }}&amp;page={{ $page+1 }}">下一页</a>@endif
</footer></section></main><script>
document.querySelectorAll('pre[data-parameters]').forEach(box => {
    const details = box.closest('details');
    details.addEventListener('toggle', async () => {
        if (!details.open || box.dataset.loaded) return;
        box.dataset.loaded = '1';
        const url = new URL(location.href);
        url.searchParams.set('parameters', box.dataset.parameters);
        try {
            const response = await fetch(url, {cache: 'no-store', headers: {Accept: 'application/json'}});
            const data = await response.json();
            box.textContent = data.notice ?? JSON.stringify(data.parameters, null, 2);
            if (!response.ok) delete box.dataset.loaded;
        } catch {
            box.textContent = '加载失败，请重新展开';
            delete box.dataset.loaded;
        }
    });
});
</script>
</body></html>
