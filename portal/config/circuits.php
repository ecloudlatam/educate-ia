<?php

return [
    'store' => env('CIRCUIT_CACHE_STORE'),
    'threshold' => (int) env('CIRCUIT_FAILURES', 5),
    'cooldown' => (int) env('CIRCUIT_COOLDOWN', 60),
    'failure_ttl' => 600,
    // Allow a crashed probe to expire. Cover retries and large uploads.
    'providers' => [
        'oral-session' => ['probe_ttl' => 60],
        'oral-transcript' => ['probe_ttl' => 30],
        'vision-identity' => ['probe_ttl' => 35],
        'vision-presence' => ['probe_ttl' => 35],
        'study-plan' => ['probe_ttl' => 120],
        'question-graph' => ['probe_ttl' => 210],

        'ecuador' => ['probe_ttl' => 20],
        'gemini' => ['probe_ttl' => 120],
        'mineru' => ['probe_ttl' => 360],
        'mineru-files' => ['probe_ttl' => 360],
    ],
];
