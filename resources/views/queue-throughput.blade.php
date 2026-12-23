@php
    $fleet = $snapshot['fleet'];
    $stale = time() - $snapshot['time'] > 90;
    $metrics = $snapshot['metrics'] ?? null;
    $complete = !$stale && $metrics && empty($metrics['missing']) && empty($metrics['overflow']) && empty($metrics['combined']);
    $rate = static fn ($count) => $complete ? number_format($count / $minutes, 2) : '—';
@endphp
<h2>按队列估算容量 <small>近 {{ $minutes }} 分钟 · Job / 分钟</small></h2>
<section><table>
<thead><tr><th>队列</th><th>消费组</th><th>消费者</th><th>容器</th><th>待处理</th>
<th>入队 / 分钟</th><th>成功 / 分钟</th><th>现有 Pod 内增加进程</th><th>队列扩容缺口</th><th>消费组 Pod 建议</th></tr></thead>
<tbody>
@foreach ($fleet['capacity'] as $name => $item)
@php
    $counts = $metrics['groups']['queues'][$name] ?? [];
    $group = $fleet['pools'][$item['role']] ?? null;
    $goal = $targets[$item['role']]['target'] ?? null;
@endphp
<tr>
<td>{{ preg_replace('~^redis / ~', '', $name) }}</td><td>{{ $item['role'] ?: '—' }}</td>
<td>{{ $item['workers'] }}</td><td>{{ $fleet['containers'] === null ? '—' : $item['instances'] }}</td>
<td>{{ $item['backlog'] ?? '—' }}</td>
<td>{{ $rate($counts['in'] ?? 0) }}</td><td><strong>{{ $rate($counts['done'] ?? 0) }}</strong></td>
<td>{{ $stale || $item['processes'] === null ? '—' : '+'.$item['processes'] }}</td>
<td class="up">{{ $stale || $item['extra'] === null ? '—' : $item['extra'] }}</td>
<td>@if ($goal === null) — @elseif ($stale || !isset($group['target'])) 目标 {{ $goal }} @else {{ $group['pods'] }} → {{ $goal }} @endif</td>
</tr>
@endforeach
</tbody></table></section>
<p>吞吐按所选窗口内成功完成的 Job 数计算，不含失败和回队。扩缩容仍按 15 分钟负载估算。@unless ($complete) 采样不完整或已过期，暂不显示速率。@endunless</p>
@if (!empty($fleet['process_preview']))
<h2>{{ config('conductor.elastic_workers') ? '进程调度目标' : '进程调度模拟' }} <small>smart-worker · 每分钟采样</small></h2>
<section><table>
<thead><tr><th>队列</th><th>每 Pod 范围</th><th>在线</th><th>已领取</th><th>估算空闲</th><th>估算忙碌率</th><th>集群目标</th><th>判断</th></tr></thead>
<tbody>
@foreach ($fleet['process_preview'] as $label => $plan)
<tr><td>{{ preg_replace('~^redis / ~', '', $label) }}</td>
<td>{{ $plan['min'] }} – {{ $plan['max'] }}</td><td>{{ $plan['workers'] }}</td>
<td>{{ $stale ? '—' : ($plan['busy'] ?? '—') }}</td><td>{{ $stale ? '—' : ($plan['idle'] ?? '—') }}</td>
<td>{{ !$stale && isset($plan['busy']) ? round(100 * $plan['busy'] / $plan['workers'], 1).'%' : '—' }}</td>
<td><strong>{{ $stale ? '—' : ($plan['target'] ?? '—') }}</strong></td>
<td>{{ $stale ? '采样过期' : $plan['reason'] }}</td></tr>
@endforeach
</tbody></table></section>
<p>忙碌率按 Redis 已领取数除以在线进程数估算，长任务心跳缺失可能造成偏差。按近 15 分钟负载和当前领取量预留 25% 容量，回收前观察 3 分钟。@if (config('conductor.elastic_workers')) 主进程按 Pod 分配目标，实时积压和资源保护可能调整实际并发。@else 模拟不会启停进程或改变 Pod 建议。@endif</p>
@endif
