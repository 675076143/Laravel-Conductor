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
    checkOrder(!str_contains($html, '缩容 -3') && str_contains($html, match ($scenario) {
        'rollout' => '发布中', 'recovery' => '约 13 分钟', 'floor' => '自动建议 6 Pod',
    }), $scenario);
    if ($dir = getenv('CONDUCTOR_DOCS_DIR')) {
        file_put_contents($dir.'/'.$scenario.'.html', $html);
    }
}
config(['conductor.retired_queues' => $old]);
