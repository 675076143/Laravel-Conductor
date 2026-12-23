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
