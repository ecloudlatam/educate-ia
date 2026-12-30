<?php

return [
    'question_bus_url' => env('QUESTION_BUS_URL'),
    'ecuador_key' => env('ECUADORAPI_KEY'),
    'mineru_key' => env('MINERU_API_KEY'),
    'mineru_model' => env('MINERU_MODEL_VERSION') ?: 'vlm',
    'mineru_language' => env('MINERU_LANGUAGE') ?: 'latin',
    'gemini_key' => env('GEMINI_API_KEY'),
    'gemini_model' => env('GEMINI_MODEL') ?: 'gemini-2.5-flash',
    'agents_url' => env('AGENTS_URL', 'http://127.0.0.1:8001'),
    'vision_url' => env('VISION_URL', 'http://127.0.0.1:8002'),
    'internal_token' => env('INTERNAL_API_TOKEN'),
    'proctoring_store' => env('PROCTORING_STORE'),
    'max_strikes' => (int) env('EXAM_MAX_STRIKES', 3),
];
