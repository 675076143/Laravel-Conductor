<?php

use Robin6750\LaravelConductor\Services\WorkerPlan;
use Robin6750\LaravelConductor\Services\QueueFleet;

$limits = WorkerPlan::limits();
checkOrder(array_sum(array_column($limits, 0)) === 7 && array_sum(array_column($limits, 1)) === 24, 'elastic bounds');
$label = 'redis / smart-default';
$pods = ['c' => 6, 'b' => 4, 'a' => 5];
$members = [];
foreach ($pods as $pod => $count) {
    for ($pid = 1; $pid <= $count; ++$pid) {
        $members[json_encode([$pod, 'smart-worker', $pid, 'redis', 'smart-default'])] = time();
    }
}
config(['conductor.elastic_workers' => true]);
$stats = ['in' => 13500, 'runtime_ms' => ['n' => 100, 90 => 1000], 'released' => 0, 'failed' => 0];
$row = ['connection' => 'redis', 'queue' => 'smart-default', 'ready_count' => 0, 'due_delayed_count' => 0,
    'data_status' => 'ok', 'expired_reserved_count' => 0];
$fleet = (new QueueFleet())->summarize($members, [$row], ['groups' => ['queues' => [$label => $stats]]]);
checkOrder($fleet['capacity'][$label]['processes'] === 5 && $fleet['pools']['smart-worker']['extra'] === 0, 'expand locally before adding Pods');
$fleet['process_preview'][$label] = ['target' => 8, 'busy' => 3];
$snapshot = ['time' => 100, 'fleet' => $fleet];
$allocate = static fn ($s, $ready, $at = 101) => array_map(static fn ($pod) => WorkerPlan::allocate(
    $s, "$pod/smart-worker", ['smart-default' => [2, 15]], ['smart-default' => $pods[$pod]],
    ['smart-default' => $ready], $at
)['smart-default'], ['a', 'b', 'c']);
checkOrder($allocate($snapshot, 0) === [3, 3, 2], 'one cluster budget and deterministic remainder');
checkOrder($allocate($snapshot, 25) === [10, 9, 9], 'burst shared across pods');
checkOrder($allocate($snapshot, 500) === [15, 15, 15], 'hard limits');
checkOrder($allocate($snapshot, 0, 191) === [5, 4, 6], 'hold stale targets');
$snapshot['fleet']['pools']['smart-worker']['rollout'] = true;
checkOrder($allocate($snapshot, 0) === [5, 4, 6], 'freeze on rollout');
checkOrder(in_array('--tries=1', WorkerPlan::command('long-running'), true), 'long running retry policy');
config(['conductor.elastic_workers' => false]);

$recycle = config('conductor.recycle_mb');
config(['conductor.recycle_mb' => 512]);
checkOrder(in_array('--memory=512', WorkerPlan::command('smart-default'), true), 'allow post-job memory sweep');
config(['conductor.recycle_mb' => $recycle]);

$budget = ['smart-default' => [2, 15]];
unset($snapshot['fleet']['pools']['smart-worker']['rollout']);
$snapshot['fleet']['process_preview'][$label] = ['target' => 8, 'runtime_p90_ms' => 100, 'busy' => 15];
$plan = WorkerPlan::allocate($snapshot, 'a/smart-worker', $budget, ['smart-default' => 5], ['smart-default' => 30], 101, ['smart-default' => 1]);
checkOrder($plan['smart-default'] === 5, 'use live reservations and spare slots for short bursts');
$snapshot['fleet']['process_preview'][$label]['runtime_p90_ms'] = 15000;
$plan = WorkerPlan::allocate($snapshot, 'a/smart-worker', $budget, ['smart-default' => 5], ['smart-default' => 30], 101, ['smart-default' => 15]);
checkOrder($plan['smart-default'] === 15, 'long burst still scales to capacity');

$scaler = new Robin6750\LaravelConductor\Services\QueueScaleDown();
$pool = ['pods' => 4, 'processes' => 0, 'elastic' => true];
$normal = ['samples' => 200, 'need' => 2, 'peak' => 'smart-default', 'identity' => 'stable', 'block' => null];
$queueing = ['hold' => 'pending', 'causes' => [$label => ['ready' => 6]]];
$history = [];
foreach (range(100, 104) as $minute) {
    $result = $scaler->recommend($pool, $normal, $history, $minute);
    checkOrder($result['target'] === ($minute < 104 ? null : 3), 'five stable minutes before shrinking');
}
checkOrder($scaler->recommend($pool, $queueing + $normal, $history, 105)['target'] === 4, 'protect active backlog');
checkOrder($scaler->recommend($pool, $normal, $history, 106)['target'] === 3, 'cleared backlog no longer blocks');
$incident = ['hold' => 'failed', 'causes' => [$label => ['failed' => 1]]];
$scaler->recommend($pool, $incident + $normal, $history, 107);
checkOrder($scaler->recommend($pool, $normal, $history, 108)['target'] === 4, 'preserve failure protection');
$scaler->recommend($pool, ['need' => 5] + $normal, $history, 109);
foreach (range(110, 124) as $minute) {
    $target = $scaler->recommend($pool, $normal, $history, $minute)['target'];
    checkOrder($target === ($minute < 124 ? 4 : 3), 'elastic peak ages out after fifteen minutes');
}

$budget = new Robin6750\LaravelConductor\Services\WorkerBudget();
checkOrder($budget->slots(['cores' => 2, 'cpu' => 1.65]) === 0, 'CPU reserve');
checkOrder($budget->slots(['cores' => 2, 'cpu' => null]) === 0, 'missing CPU baseline');
checkOrder($budget->slots(['limit' => 1024, 'memory' => 600]) === 1, 'memory reserve');
checkOrder($budget->slots(['limit' => 1024, 'memory' => 100]) === 2, 'gradual growth');
checkOrder($budget->keepWarm([4], [2], 100) === [4], 'retain warm workers');
checkOrder($budget->keepWarm([4], [5], 119) === [5], 'rising demand cancels grace');
checkOrder($budget->keepWarm([4], [2], 130) === [4], 'restart grace');
checkOrder($budget->keepWarm([4], [2], 160) === [2], 'grace expires');
config(['conductor.isolate_high_memory' => true]);
checkOrder(in_array('--max-jobs=1', WorkerPlan::command('high-memory'), true), 'high-memory exits after one');
checkOrder(!in_array('--max-jobs=1', WorkerPlan::command('io'), true), 'keep IO warm');
config(['conductor.isolate_high_memory' => false]);
checkOrder($budget->ioLimit(8, ['limit' => 1024, 'memory' => 600]) === 8, 'I/O slots cost less than workers');
checkOrder($budget->ioLimit(8, ['limit' => 1024, 'memory' => 900]) === 1, 'serial I/O under pressure');

$decide = [Robin6750\LaravelConductor\Services\CoroutineBudget::class, 'decide'];
checkOrder($decide(4, ['cores'=>2, 'cpu'=>1.65]) === [4, 'limit'], 'no new worker but four lightweight operations');
checkOrder($decide(8, ['cores'=>2, 'cpu'=>1.68]) === [3, 'cpu_pressure'], 'CPU partial allowance');
checkOrder($decide(8, ['cores'=>2, 'cpu'=>1.71]) === [1, 'cpu_pressure'], 'CPU ceiling');
checkOrder($decide(8, ['limit'=>1024, 'memory'=>760]) === [1, 'memory_pressure'], 'memory ceiling');
checkOrder($decide(8, ['limit'=>1024, 'memory'=>752, 'cores'=>2, 'cpu'=>1.67]) === [2, 'memory_pressure'], 'tightest bound');
checkOrder($decide(8, ['cores'=>2]) === [1, 'cpu_missing'], 'CPU baseline unavailable');
checkOrder($decide(8, ['limit'=>1024]) === [1, 'memory_missing'], 'memory missing');
checkOrder($decide(64, []) === [32, 'limit'], 'no quota still respects hard cap');
checkOrder($decide(1, ['cores'=>2]) === [1, 'limit'], 'configured serial');
