<?php

namespace Robin6750\LaravelConductor\Services;

use Symfony\Component\Process\Process;

/** One short-lived collector per shared panel. Never count it as a queue consumer. */
final class SnapshotProcess
{
    private ?Process $child = null;
    private int $minute = -1;
    private int $deadline = 0;

    /** Return a diagnostic once per failure, without interrupting the worker manager. */
    public function tick(int $now): ?string
    {
        try {
            if ($this->child !== null) {
                if ($this->child->isRunning()) {
                    if ($now >= $this->deadline) {
                        $this->stop(0);
                        return 'Snapshot collector timed out.';
                    }
                    return null;
                }
                $code = $this->child->getExitCode();
                $this->child = null;
                if ($code !== 0) {
                    return "Snapshot collector exited with code $code.";
                }
            }

            // Bound late starts so even a timed-out child finishes before the next minute.
            $minute = intdiv($now, 60);
            if ($minute <= $this->minute || $now % 60 >= 15) {
                return null;
            }
            $this->minute = $minute;
            $key = config('conductor.panel_prefix').':managed-snapshot:'.$minute;
            if (!cache()->store('redis')->add($key, 1, 120)) {
                return null;
            }

            $child = new Process([PHP_BINARY, base_path('artisan'), 'conductor:snapshot', '--quiet', '--no-interaction'], base_path());
            $child->disableOutput();
            $child->start();
            $this->child = $child;
            $this->deadline = $now + 40;
        } catch (\Throwable $error) {
            return 'Snapshot collector unavailable: '.$error::class;
        }
        return null;
    }

    public function stop(float $grace = 2): void
    {
        if ($this->child !== null) {
            $this->child->stop($grace);
            $this->child = null;
        }
    }
}
