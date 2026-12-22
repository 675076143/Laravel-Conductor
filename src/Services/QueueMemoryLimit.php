<?php

namespace Robin6750\LaravelConductor\Services;

final class QueueMemoryLimit
{
    /** 只临时提高较低的上限，不把已运行的共享进程压到更低的上限。 */
    public static function run(int $megabytes, callable $work): mixed
    {
        $previous = ini_get('memory_limit');
        if ($previous !== false && $previous !== '-1') {
            $bytes = (int) $previous * match (strtolower(substr(trim($previous), -1))) {
                'g' => 1024 ** 3,
                'm' => 1024 ** 2,
                'k' => 1024,
                default => 1,
            };
            if ($bytes < $megabytes * 1024 ** 2) {
                ini_set('memory_limit', $megabytes . 'M');
            }
        }

        try {
            return $work();
        } finally {
            if ($previous !== false && ini_get('memory_limit') !== $previous
                && @ini_set('memory_limit', $previous) === false && app()->bound('queue.worker')) {
                // PHP 仍持有的内存超过原上限，交给进程管理器重启，不污染下一条任务。
                app('queue.worker')->shouldQuit = true;
            }
        }
    }
}
