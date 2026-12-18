<?php

return [
    'ecuador_key' => env('ECUADORAPI_KEY'),
    'llama_key' => env('LLAMA_CLOUD_API_KEY'),
    'llama_tier' => env('LLAMA_PARSE_TIER') ?: 'cost_effective',
    'gemini_key' => env('GEMINI_API_KEY'),
    'gemini_model' => env('GEMINI_MODEL') ?: 'gemini-2.5-flash',
    'agents_url' => env('AGENTS_URL', 'http://127.0.0.1:8001'),
    'vision_url' => env('VISION_URL', 'http://127.0.0.1:8002'),
    'internal_token' => env('INTERNAL_API_TOKEN'),
    'proctoring_store' => env('PROCTORING_STORE'),
    'max_strikes' => (int) env('EXAM_MAX_STRIKES', 3),
];
