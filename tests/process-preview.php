<?php

use Robin6750\LaravelConductor\Services\QueueProcessPreview;

$name = 'redis / smart-default';
$limits = [$name => [2, 15]];
$row = ['connection' => 'redis', 'queue' => 'smart-default', 'reserved_count' => 0, 'expired_reserved_count' => 0];
$fleet = ['containers' => 2, 'capacity' => [$name => ['role' => 'smart-worker', 'shared' => false, 'backlog' => 0]],
    'instances' => array_map(static fn ($n) => ['role' => 'smart-worker', 'queues' => [$name => $n]], ['a' => 12, 'b' => 15])];
$run = static fn ($minute, $previous, $changes = [], $metrics = []) =>
    QueueProcessPreview::sample($fleet, [$changes + $row], $metrics + ['end' => $minute], $limits, $previous, $minute);
$history = [];
foreach ([1, 2, 2, 3, 4] as $minute) {
    $history = $run($minute, $history);
    checkOrder($history[$name]['target'] === ($minute === 4 ? 4 : 27), 'stable process preview with unequal Pod sizes');
}
checkOrder($run(6, $history)[$name]['target'] === 27, 'gap resets observation');
checkOrder(!isset($run(5, $history, [], ['missing' => 1])[$name]['target']), 'missing samples');
checkOrder(!isset($run(5, $history, ['expired_reserved_count' => 1])[$name]['target']), 'expired reservation');
checkOrder($run(5, $history, ['reserved_count' => 26])[$name]['target'] === 30, 'cluster cap');
$render = static fn ($time) => view('conductor::queue-throughput', ['minutes' => 15,
    'snapshot' => ['time' => $time, 'fleet' => ['capacity' => [], 'process_preview' => $history]]])->render();
checkOrder(str_contains($render(time()), '可回收 23 个') && !str_contains($render(time() - 100), '可回收'), 'preview freshness');
$fleet['capacity'][$name]['backlog'] = 1;
$result = QueueProcessPreview::sample($fleet, [$row], ['end' => 5, 'groups' => ['queues' => [
    $name => ['in' => 10, 'runtime_ms' => ['n' => 50, 90 => 100]],
]]], $limits, $history, 5);
checkOrder($result[$name]['target'] === 27, 'pending work prevents reclaim');

$fleet['capacity'][$name]['backlog'] = 0;
$changed = [];
foreach ([15, 12, 14, 15] as $i => $workers) {
    $fleet['instances']['a']['queues'][$name] = $workers;
    $changed = QueueProcessPreview::sample($fleet, [$row], ['end' => 20 + $i], $limits, $changed, 20 + $i);
}
checkOrder($changed[$name]['target'] === 4, 'process changes alone do not restart low-load observation');
