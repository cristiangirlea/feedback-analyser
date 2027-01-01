<?php

return [
    'default' => 'openai-compatible',
    'providers' => [
        'openai-compatible' => [
            'driver' => 'openai-compatible',
            'url' => env('LLM_BASE_URL', ''),
            'key' => env('LLM_API_KEY'),
            'models' => ['text' => ['default' => env('LLM_MODEL') ?: 'default']],
        ],
    ],
];
