<?php

$appUrl = parse_url((string) env('APP_URL', 'http://localhost'));
$host = $appUrl['host'] ?? 'localhost';

return [

    'relying_party' => [
        'id' => $host,
        'name' => env('APP_NAME', 'Ithildin'),
    ],

    'origin' => ($appUrl['scheme'] ?? 'https').'://'.$host.(isset($appUrl['port']) ? ':'.$appUrl['port'] : ''),

    'timeout_seconds' => 120,

    'attestation' => 'none',

    'user_verification' => 'preferred',

];
