<?php

return [

    'global_tables' => [
        'users',
        'realms',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
        'recovery_codes',
        'webauthn_credentials',
        'trusted_devices',
        'model_providers',
        'provider_models',
        'model_role_defaults',
    ],

    'login_lockout_seconds' => 300,

    'backups' => [
        'disk' => 'backups',
        'key' => env('BACKUP_KEY'),
        'retention_days' => max(1, (int) (env('BACKUP_RETENTION_DAYS') ?: 14)),
    ],

    'neo4j' => [
        'uri' => env('NEO4J_URI', 'bolt://neo4j:7687'),
        'username' => env('NEO4J_USERNAME', 'neo4j'),
        'password' => env('NEO4J_PASSWORD'),
        'timeout' => (float) env('NEO4J_TIMEOUT', 3),
    ],

];
