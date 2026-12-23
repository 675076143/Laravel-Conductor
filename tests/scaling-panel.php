<?php

use Robin6750\LaravelConductor\Services\QueueScaleDown;
use Robin6750\LaravelConductor\Services\QueuePodRecommendations as Pods;

$scaler = new QueueScaleDown();
$pool = ['pods' => 6, 'processes' => 0];
foreach ([15 => 30, 30 => 29] as $window => $samples) {
    $history = [];
    $sample = ['identity' => 'new', 'samples' => $samples, 'need' => 2, 'peak' => '', 'block' => null];
    $scaler->recommend($pool, ['block' => 'missing heartbeat'] + $sample, $history, 60);
    $growth = $scaler->recommend(['extra' => 2] + $pool, $sample, $history, 61);
    checkOrder($growth['target'] === 8, 'expand immediately despite earlier gaps');
    for ($i = 2; $i < $window; ++$i) {
        $result = $scaler->recommend($pool, $sample, $history, 60 + $i);
        checkOrder($result['target'] === null && $result['recovery'] === ['stable' => $i, 'required' => $window], 'stable recovery');
    }
    checkOrder($scaler->recommend($pool, $sample, $history, 60 + $window)['target'] === 5, 'one step after recovery');
}

$old = config('conductor.retired_queues');
config(['conductor.retired_queues' => ['redis' => ['retired']]]);
$inventory = app(\Robin6750\LaravelConductor\Services\QueueSnapshotCollector::class)->inventory();
checkOrder(in_array('retired', $inventory['redis'], true), 'retired queue remains observable');
$base = $snapshot;
$base['rows'][] = ['connection' => 'redis', 'queue' => 'retired', 'data_status' => 'ok', 'ready_count' => 0];
$previous = ['target' => 6, 'time' => time() - 180];
foreach (['rollout', 'recovery', 'floor'] as $scenario) {
    $example = $base;
    $point = $previous;
    $group = ['target' => null, 'pods' => 6];
    if ($scenario === 'rollout') {
        $group['pods'] = 9;
        $group = Pods::guardRollout(['pools' => ['smart-worker' => $group], 'instances' => [
            ['role' => 'smart-worker', 'pod' => 'worker-abcd12345-abcde'],
            ['role' => 'smart-worker', 'pod' => 'worker-12345abcd-abcde'],
        ]])['pools']['smart-worker'];
    } elseif ($scenario === 'recovery') {
        $group['recovery'] = ['stable' => 2, 'required' => 15];
        $example['rows'][array_key_last($example['rows'])]['delayed_count'] = 1;
    } else {
        $group['target'] = 6;
        $point = ['target' => 8, 'automatic' => 6, 'floor' => ['target' => 8, 'expires' => time() + 900]];
    }
    $example['fleet']['pools'] = ['smart-worker' => $group];
    $html = view('conductor::queue-panel', [
        'snapshot' => $example, 'minutes' => 15, 'memoryScope' => 'all', 'memoryDetail' => null,
        'targets' => ['smart-worker' => $point], 'canScale' => true, 'capacityPools' => $example['fleet']['pools'],
    ])->render();
    checkOrder(!preg_match('/\.warn\s*,\s*strong\s*\{/', $html), 'normal labels do not inherit warning styles');
    checkOrder(!str_contains($html, '缩容 -3') && str_contains($html, match ($scenario) {
        'rollout' => '发布中', 'recovery' => '约 13 分钟', 'floor' => '自动建议 6 Pod',
    }), $scenario);
    if ($dir = getenv('CONDUCTOR_DOCS_DIR')) {
        file_put_contents($dir.'/'.$scenario.'.html', $html);
    }
}
config(['conductor.retired_queues' => $old]);

$cluster = $snapshot['fleet'];
$cluster['connection_pools'] = ['mysql / writer' => [
    'limit' => 4, 'idle' => 2, 'processes' => 2, 'peak' => 2, 'wait_p99_ms' => 12.5,
    'created' => 3, 'discarded' => 1, 'timeouts' => 0,
]];
$cluster['instances'] = [];
for ($i = 1; $i <= 7; ++$i) {
    $cluster['instances'][] = [
        'pod' => 'smart-worker-demo-0000'.$i, 'role' => 'smart-worker', 'container' => 'smart-worker',
        'workers' => 15, 'queues' => ['redis / smart-default' => 15],
    ];
}
$cluster['process_preview'] = ['redis / smart-default' => ['target' => 14, 'busy' => 2, 'reason' => '可回收 91 个']];
$cluster['demand_trend'] = [100 => [8, 'smart-default'], 101 => null, 102 => [2, 'io']];
$cluster['pools']['smart-worker'] = ['target' => 7, 'reason' => '暂缓缩容', 'hold_minute' => 102,
    'hold' => ['redis / smart-default' => ['ready' => 1]]];
foreach ([false, true] as $stale) {
    $html = view('conductor::queue-cluster', [
        'snapshot' => $snapshot, 'minutes' => 15, 'fleet' => $cluster, 'stale' => $stale,
        'display' => static fn ($label) => substr($label, 8), 'targets' => ['smart-worker' => ['target' => 7]],
    ])->render();
    checkOrder(str_contains($html, 'mysql / writer') && str_contains($html, '12.5 ms'), 'connection pool details');
    checkOrder(substr_count($html, 'class="wl-node"') === 42 && !str_contains($html, ' hidden'), 'all six queues and seven pods visible');
    checkOrder(str_contains($html, '峰值 · 8 Pod') && str_contains($html, '105 → 14') !== $stale, 'cluster peak and stale state');
    checkOrder(substr_count($html, 'class="wl-target"') === ($stale ? 0 : 7), 'hide stale targets');
    checkOrder(substr_count($html, '--level:100%;--goal:13.33%') === ($stale ? 0 : 7), 'online versus target share');
    checkOrder(preg_match_all('~<strong>15/15</strong>\s*</div>\s*</a>~', $html) === 7, 'counts inside water levels');
    checkOrder(substr_count($html, 'class="wl-tank wl-unknown"><strong>—/') === 35, 'unknown counts inside water levels');
    checkOrder(substr_count($html, 'class="wl-tank wl-unknown"') === 35, 'unknown heartbeat');
    checkOrder(str_contains($html, '<span>1.9%') !== $stale, 'busy independent of online');
}
