<section><table><thead><tr><th>队列</th><th>待消费</th><th>顺序等待</th><th>旧版失败阻塞组</th><th>延迟集合</th><th>其中已到期待转入</th><th>取出未确认</th><th>其中已过期可重投</th><th>队头未变 (秒)</th><th>采样</th></tr></thead>
<tbody>
@foreach ($rows as $row)
<tr class="{{ $row['data_status'] !== 'ok' || ($row['ordered_failed'] ?? 0) > 0 || ($row['expired_reserved_count'] ?? 0) > 0 ? 'warn' : '' }}">
<td>@if ($row['connection'] !== 'redis')<small>{{ $row['connection'] }} / </small>@endif{{ $row['queue'] }}</td>
@foreach (['ready_count','ordered_waiting','ordered_failed','delayed_count','due_delayed_count','reserved_count','expired_reserved_count'] as $key)
<td>{{ $row[$key] ?? '—' }}</td>
@endforeach
<td>{{ isset($row['head_blocked_ms']) ? round($row['head_blocked_ms']/1000) : '—' }}</td>
<td>{{ $row['data_status'] }}</td></tr>
@endforeach
</tbody></table></section>
