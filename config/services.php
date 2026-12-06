<?php
return [
    'ai' => ['provider' => env('AI_PROVIDER', 'groq')],
    'groq' => ['key' => env('GROQ_API_KEY'), 'model' => env('GROQ_MODEL')],
    'gemini' => ['key' => env('GEMINI_API_KEY'), 'model' => env('GEMINI_MODEL', 'gemini-3.8-flash')],
    'search' => ['key' => env('SEARCH_API_KEY'), 'engine_id' => env('SEARCH_ENGINE_ID')],
    'unsplash' => ['access_key' => env('UNSPLASH_ACCESS_KEY')],
];
