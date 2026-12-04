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
    ],

    'login_lockout_seconds' => 300,

    'neo4j' => [
        'uri' => env('NEO4J_URI', 'bolt://neo4j:7687'),
        'username' => env('NEO4J_USERNAME', 'neo4j'),
        'password' => env('NEO4J_PASSWORD'),
        'timeout' => (float) env('NEO4J_TIMEOUT', 3),
    ],

];
