<?php
require_once __DIR__.'/../src/Services/IoExecutor.php';
use Robin6750\LaravelConductor\Services\IoExecutor;

function verifyIo(bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('I/O execution invariant failed');
    }
}
$active = $peak = 0;
$tasks = [];
foreach (range(0, 7) as $id) {
    $tasks[] = static function () use ($id, &$active, &$peak) {
        $peak = max(++$active, $peak);
        if (extension_loaded('swoole') && Swoole\Coroutine::getCid() >= 0) {
            Swoole\Coroutine::sleep($id === 0 ? 0.02 : 0.002);
        }
        --$active;
        return $id;
    };
}
verifyIo(IoExecutor::run($tasks, 1) === range(0, 7) && $peak === 1);
foreach ([2, 3] as $limit) {
    verifyIo(IoExecutor::run($tasks, $limit) === range(0, 7));
    verifyIo($peak === (extension_loaded('swoole') ? $limit : 1));
}
$calls = 0;
try {
    IoExecutor::run([static function () use (&$calls) { ++$calls; throw new LogicException('failed'); }, $tasks[0]], 2);
    throw new RuntimeException('Expected exception');
} catch (LogicException $e) {
    verifyIo($calls === 1 && $e->getMessage() === 'failed');
}
echo "I/O executor passed (peak $peak)\n";

if (extension_loaded('swoole')) {
    $completed = [];
    try {
        IoExecutor::run([
            static function () use (&$completed) {
                Swoole\Coroutine::sleep(0.01);
                $completed[] = 'in-flight';
            },
            static function () {
                Swoole\Coroutine::sleep(0.002);
                throw new LogicException('partial failure');
            },
            static function () use (&$completed) { $completed[] = 'queued'; },
        ], 2);
        throw new RuntimeException('Partial failure swallowed');
    } catch (LogicException $failure) {
        verifyIo($completed === ['in-flight'] && $failure->getMessage() === 'partial failure');
    }
    verifyIo(IoExecutor::run($tasks, 2) === range(0, 7));
    echo "Partial failure and scheduler reuse passed\n";
}
