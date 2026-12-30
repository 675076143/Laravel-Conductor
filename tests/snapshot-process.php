<?php

use Robin6750\LaravelConductor\Services\SnapshotProcess;

$original = base_path();
$prefix = config('conductor.panel_prefix');
$dir = dirname(getenv('CONDUCTOR_TEST_SOCKET')).'/collector-'.bin2hex(random_bytes(6));
mkdir($dir);
file_put_contents($dir.'/artisan', <<<'CODE'
<?php
if ($argv[1] !== 'conductor:snapshot') exit(2);
file_put_contents(__DIR__.'/runs', getmypid()."\n", FILE_APPEND | LOCK_EX);
if (is_file(__DIR__.'/fail')) exit(1);
sleep(90);
CODE);
$first = new SnapshotProcess();
$other = new SnapshotProcess();
$runs = static function (int $count) use ($dir): array {
    for ($i = 0; $i < 100; ++$i) {
        $lines = is_file($dir.'/runs') ? file($dir.'/runs') : [];
        if (count($lines) >= $count) return array_map('intval', $lines);
        usleep(20000);
    }
    throw new RuntimeException('Collector never started');
};
try {
    app()->setBasePath($dir);
    config(['conductor.panel_prefix' => basename($dir)]);
    $start = intdiv(time(), 60) * 60;
    checkOrder($first->tick($start) === null, 'collector started');
    $pid = $runs(1)[0];
    $other->tick($start + 1);
    $first->tick($start + 2);
    checkOrder($first->tick($start + 40) === 'Snapshot collector timed out.', 'timeout');
    checkOrder(!posix_kill($pid, 0), 'timed out child reaped');
    touch($dir.'/fail');
    $other->tick($start + 60);
    $runs(2);
    $warning = null;
    for ($i = 0; $i < 100 && !$warning; ++$i) {
        usleep(20000);
        $warning = $other->tick($start + 61);
    }
    checkOrder($warning === 'Snapshot collector exited with code 1.', 'failed collector reported');
    unlink($dir.'/fail');
    $first->tick($start + 120);
    $pid = $runs(3)[2];
    $first->stop();
    checkOrder(!posix_kill($pid, 0) && count(file($dir.'/runs')) === 3, 'one per minute and shutdown');
} finally {
    $first->stop();
    $other->stop();
    app()->setBasePath($original);
    config(['conductor.panel_prefix' => $prefix]);
}
echo "Snapshot election, timeout, recovery and shutdown passed\n";
