<?php

namespace Robin6750\LaravelConductor;

use Robin6750\LaravelConductor\Models\JobProfile;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Notifications\SendQueuedNotifications;

final class ProfileJob
{
    public static function identifier(object $job): string
    {
        return match (true) {
            $job instanceof CallQueuedListener => $job->class,
            $job instanceof SendQueuedNotifications => $job->displayName(),
            $job instanceof CommandLabel => 'artisan:'.strtok($job->commandLabel(), " \t\r\n"),
            is_callable([$job, 'getProfileIdentifier']) => $job->getProfileIdentifier(),
            default => $job::class,
        };
    }

    public function handle($job, callable $next)
    {
        $start = hrtime(true);
        $success = false;
        try {
            $result = $next($job);
            $success = true;
            return $result;
        } finally {
            try {
                $message = $job->job ?? null;
                if (!$message || !$message->isReleased()) {
                    JobProfile::updateProfile(self::identifier($job), (hrtime(true) - $start) / 1e9,
                        memory_get_peak_usage(true), $success && !($message && $message->hasFailed()));
                }
            } catch (\Throwable $error) {
                // A failed observation must never cause a second execution.
                try {
                    logger()->warning('conductor.profile_unavailable', ['exception_class' => $error::class]);
                } catch (\Throwable) {
                }
            }
        }
    }
}
