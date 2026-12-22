@php
    $limit = config('conductor.manual_pod_max');
    $active = count(array_filter($targets, static fn ($point) => isset($point['floor'])));
@endphp
<style>
.capacity-btn,.capacity-box button{font:600 13px/1.5 system-ui;cursor:pointer;border:0;border-radius:8px;padding:7px 13px;background:var(--violet);color:white}
.capacity-btn:hover,.capacity-box button:hover{filter:brightness(.94)}
.capacity-box{color:var(--ink);width:min(480px,94vw);padding:24px;border:0;border-radius:18px;box-shadow:0 16px 60px #1c183333}
.capacity-box::backdrop{background:#1e20304d;backdrop-filter:blur(3px)}
.capacity-box header,.capacity-row,.capacity-fields{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap}
.capacity-box h2{margin:0;font-size:18px}.capacity-box p{margin:6px 0 14px}
.capacity-box .secondary{background:#f2f1fc;color:#5444bd}
.capacity-group{padding:16px 0 4px;border-top:1px solid var(--line);margin-top:12px}
.capacity-row strong{font-size:15px;color:var(--ink)}.capacity-fields{margin-top:12px;align-items:end}
.capacity-fields label{display:grid;gap:5px;font-size:12px;color:var(--muted);flex:1}
.capacity-fields input,.capacity-fields select{font:14px system-ui;height:36px;min-width:88px;width:100%;border:1px solid #dcdde3;padding:0 9px;border-radius:8px;background:white;color:var(--ink)}
.capacity-fields button{min-height:36px}.capacity-active{margin-top:8px;color:var(--teal);font-size:13px}
.capacity-box .capacity-fields input{max-width:150px}.capacity-btn.compact{background:#f2f1fc;color:#5444bd;margin-top:8px;display:block;padding:4px 10px}
.capacity-alert{color:var(--violet);font-size:13px}.capacity-card{margin:8px 0 2px;background:#f3f2ff;color:#5444bd;padding:8px 10px;border-radius:9px}
</style>
<button class="capacity-btn" type="button" onclick="document.getElementById('capacity-box').showModal()">临时扩容{{ $active ? ' · '.$active.' 组生效中' : '' }}</button>
@if (session('capacity_status') || isset($errors) && $errors->any())
<span class="capacity-alert" role="status">{{ session('capacity_status') ?: $errors->first() }}</span>
@endif
<dialog class="capacity-box" id="capacity-box" aria-labelledby="capacity-title">
<header><h2 id="capacity-title">临时扩容</h2><button type="button" class="secondary" onclick="this.closest('dialog').close()">关闭</button></header>
<p>填写 Pod 总数。自动建议更高时以自动值为准，到期自动恢复。实际副本数由 HPA 决定。</p>
@foreach (\Robin6750\LaravelConductor\Services\QueuePodRecommendations::pools() as $role)
@php
    $current = $pools[$role]['pods'] ?? null;
    $point = $targets[$role] ?? [];
    $floor = $point['floor'] ?? null;
    $auto = $floor ? $point['automatic'] : ($point['target'] ?? null);
    $url = route(config('conductor.route_name').'.capacity', ['pool' => $role], false);
@endphp
<div class="capacity-group" data-pool="{{ $role }}" data-target="{{ $point['target'] ?? '' }}">
<div class="capacity-row"><strong>{{ $role }}</strong><small>当前 {{ $current ?? '—' }} · 自动 {{ $auto ?? '—' }} · 生效 {{ $point['target'] ?? '—' }} Pod</small></div>
@if ($floor)
<form class="capacity-row capacity-active" method="post" action="{{ $url }}">
@csrf
<span>下限 {{ $floor['target'] }} Pod · {{ date('H:i:s', $floor['expires']) }} 到期</span>
<button class="secondary" name="action" value="clear">恢复自动</button>
</form>
@endif
@if ($current > 0 && $current <= $limit)
<form class="capacity-fields" method="post" action="{{ $url }}">
@csrf
<label>Pod 下限<input type="number" name="pods" required min="{{ $current }}" max="{{ $limit }}" placeholder="{{ $current }}–{{ $limit }}"></label>
<label>有效期<select name="minutes">
@foreach (\Robin6750\LaravelConductor\Services\QueuePodRecommendations::MINUTES as $minutes)
<option value="{{ $minutes }}" @if ($minutes === 15) selected @endif>{{ $minutes }} 分钟</option>
@endforeach
</select></label>
<button name="action" value="set">{{ $floor ? '更新下限' : '应用下限' }}</button>
</form>
@else
<small>暂无有效副本数或已超过手动上限 {{ $limit }} Pod</small>
@endif
</div>
@endforeach
</dialog>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const box = document.getElementById('capacity-box');
    document.querySelectorAll('.advice .pool').forEach(card => {
        const name = card.querySelector('.poolhead span')?.textContent.trim();
        const group = Array.from(box.querySelectorAll('[data-pool]')).find(el => el.dataset.pool === name);
        if (!group) return;
        const active = group.querySelector('.capacity-active span');
        if (active) {
            const header = card.querySelector('.poolhead');
            const badge = header.querySelector('.badge');
            if (badge) badge.textContent = '自动 · ' + badge.textContent;
            const label = header.nextElementSibling;
            label.textContent = label.textContent.replace('建议', '自动建议');
            const note = document.createElement('div');
            note.className = 'capacity-card';
            note.textContent = '生效 ' + group.dataset.target + ' Pod · ' + active.textContent;
            label.after(note);
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'capacity-btn compact';
        button.textContent = active ? '调整下限' : '临时扩容';
        button.onclick = () => { box.showModal(); group.querySelector('input[type=number]')?.focus(); };
        card.append(button);
    });
    @if ((config('conductor.embedded') && !config('conductor.embedded_panel')))
    setInterval(() => { if (!box.open) location.reload(); }, 60000);
    @endif
});
</script>
