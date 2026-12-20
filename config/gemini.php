<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Gemini API
    |--------------------------------------------------------------------------
    |
    | Configuration for the Google Gemini API used by the platform's
    | AI services (chat, embeddings). Keys and model names are read
    | from the environment so no secrets are ever committed or
    | exposed to the frontend.
    |
    */

    'key' => env('GEMINI_API_KEY'),

    'chat_model' => env('GEMINI_CHAT_MODEL', 'gemini-2.5-flash'),

    'embedding_model' => env('GEMINI_EMBEDDING_MODEL', 'text-embedding-005'),

    'http_client' => [
        'base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        'timeout' => env('GEMINI_HTTP_TIMEOUT', 30),
    ],

];
