<?php

namespace Robin6750\LaravelConductor;

use Robin6750\LaravelConductor\Console\ObserveQueueSnapshot;
use Robin6750\LaravelConductor\Http\MetricsController;
use Robin6750\LaravelConductor\Http\QueuePanelController;
use Robin6750\LaravelConductor\Queue\ObservedRedisQueue;
use Robin6750\LaravelConductor\Services\QueueJobContext;
use Illuminate\Queue\Queue;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Queue\Connectors\RedisConnector;

final class ConductorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/conductor.php', 'conductor');
        Pool\PoolRuntime::register($this->app);
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/conductor.php' => config_path('conductor.php')], 'conductor-config');
        if (!config('conductor.enabled')) {
            return;
        }
        if ($this->app->runningInConsole() && config('conductor.coroutine_jobs')
            && extension_loaded('swoole') && defined('SWOOLE_HOOK_NATIVE_CURL')) {
            $this->app->extend('queue.worker', static fn ($worker) => \Robin6750\LaravelConductor\Queue\IoWorker::wrap($worker));
        }
        $this->commands([Console\Work::class]);
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'conductor');
        if (!config('conductor.embedded') || config('conductor.managed_snapshots')) {
            $this->commands([ObserveQueueSnapshot::class]);
        }
        if (config('conductor.embedded')) {
            return;
        }
        if (config('conductor.profile_table') === 'conductor_job_profiles') {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
        if (!$this->app->routesAreCached()) {
            Route::prefix(config('conductor.path'))->name(config('conductor.route_name').'.')->group(function () {
                Route::get('metrics', MetricsController::class)->middleware(config('conductor.metrics_middleware'))->name('metrics');
                Route::middleware(config('conductor.middleware'))->group(function () {
                    Route::get('/', QueuePanelController::class)->name('panel');
                    Route::get('routing', QueuePanelController::class)->name('routing');
                    Route::get('ordered', [QueuePanelController::class, 'ordered'])->name('ordered');
                    Route::post('capacity/{pool}', [QueuePanelController::class, 'capacity'])
                        ->middleware(['can:'.config('conductor.scale_ability'), 'throttle:10,1'])->name('capacity');
                    Route::get('profiles', [QueuePanelController::class, 'profiles'])->name('profiles');
                    Route::get('failed', [QueuePanelController::class, 'failed'])->name('failed');
                    Route::post('failed/{id}/retry', [QueuePanelController::class, 'retry'])
                        ->where('id', '[a-zA-Z0-9_-]{1,100}')->middleware(['can:'.config('conductor.retry_ability'), 'throttle:10,1'])->name('retry');
                });
            });
        }

        // Install after the framework registers the Redis connector. Do not replace an active queue instance.
        $this->app->booted(function () {
            $this->callAfterResolving(QueueManager::class, static function (QueueManager $manager, $app) {
                $manager->addConnector('redis', static fn () => new class($app['redis']) extends RedisConnector {
                    public function connect(array $config)
                    {
                        return new ObservedRedisQueue(
                            $this->redis, $config['queue'], $config['connection'] ?? $this->connection,
                            $config['retry_after'] ?? 60, $config['block_for'] ?? null, $config['after_commit'] ?? null
                        );
                    }
                });
            });
        });
        Queue::createPayloadUsing([QueueJobContext::class, 'payloadFields']);
        $this->app['events']->subscribe(QueueObserver::class);
    }
}
