<?php

return [
    'enabled' => env('CONDUCTOR_ENABLED', false),
    // Embedded applications keep their own connector, events, routes and failure repository.
    'embedded' => false,
    // Reuse the full dashboard while the host owns routes, guards and queue events.
    'embedded_panel' => false,
    'scale_ability' => 'scaleConductor',
    'retry_ability' => 'retryConductor',
    'panel_title' => 'Conductor',
    'legacy_retry_defaults' => [],
    'ignore_explicit_releases' => false,
    'retry_tolerance_percent' => 0,
    'ordered_prefix' => 'conductor:ordered',
    'profile_table' => 'conductor_job_profiles',
    'decision_prefix' => 'conductor:decision',
    'decision_ttl_seconds' => 600,
    'initial_sample_weight' => 1.0,
    'panel_prefix' => 'conductor:panel',
    // Optional Horizon 5 history. Retired queue names must be mapped explicitly.
    'legacy_failure_prefix' => null,
    'legacy_queue_map' => [],
    'failure_prefix' => 'conductor:failures',
    'route_name' => 'conductor',
    'pool_aliases' => [],
    'critical_prefixes' => [],
    'path' => 'conductor',
    'middleware' => ['web', 'auth', 'can:viewConductor'],
    'metrics_middleware' => ['web', 'auth', 'can:viewConductor'],
    'scope' => env('CONDUCTOR_SCOPE', env('APP_NAME', 'laravel')),
    'metrics_connection' => 'default',
    'pod_name' => env('HOSTNAME', gethostname() ?: null),
    'container_name' => env('CONDUCTOR_POOL', 'smart-worker'),
    'pod_uid' => env('POD_UID'),
    'failed_minutes' => 10080,
    'panel_metrics' => true,
    'memory_details' => env('CONDUCTOR_MEMORY_DETAILS', false),
    'recycle_mb' => (int) env('CONDUCTOR_RECYCLE_MB', 0),
    // Only named classes with intentional release() delays. Never suppress exception retries.
    'deferred_jobs' => [],
    'redis_observer' => \Robin6750\LaravelConductor\QueueObserver::class,
    'max_cost_seconds' => 10,
    'redis_timeout_seconds' => 2,
    'head_max_gap_seconds' => 90,
    'head_ttl_seconds' => 300,
    'critical_patterns' => ['Critical', 'Urgent', 'Emergency', 'Alert', 'RealTime'],
    'manual_pod_max' => 30,
    'ordered_labels' => false,
    // Per-Pod simulation bounds only. Set to [] to hide the preview.
    'process_preview' => [
        'redis / smart-default' => [2, 15], 'redis / long-running' => [1, 4],
        'redis / high-memory' => [1, 2], 'redis / high-cpu' => [1, 1],
        'redis / critical' => [1, 1], 'redis / io' => [1, 1],
    ],
    'pools' => [],
    'retired_queues' => [], // connection => queue names, still sampled for residual work
    'queues' => ['redis' => \Robin6750\LaravelConductor\Conductor::SMART_QUEUES],
];
