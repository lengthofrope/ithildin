<?php

return [

    'neo4j' => [
        'uri' => env('NEO4J_URI', 'bolt://neo4j:7687'),
        'username' => env('NEO4J_USERNAME', 'neo4j'),
        'password' => env('NEO4J_PASSWORD'),
        'timeout' => (float) env('NEO4J_TIMEOUT', 3),
    ],

];
