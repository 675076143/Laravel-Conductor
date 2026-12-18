<?php

return [
    'enabled' => env('CONDUCTOR_ENABLED', false),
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
    'max_cost_seconds' => 10,
    'redis_timeout_seconds' => 2,
    'head_max_gap_seconds' => 90,
    'head_ttl_seconds' => 300,
    'critical_patterns' => ['Critical', 'Urgent', 'Emergency', 'Alert', 'RealTime'],
    'pools' => [],
    'queues' => ['redis' => \Robin6750\LaravelConductor\Conductor::SMART_QUEUES],
];
