<?php

// Requests per minute. Each limiter answers 429 with a Retry-After header.
return [

    'auth' => [
        // Sign-in and register, counted per email address and client address together.
        'per_email_and_address' => (int) env('LIMIT_AUTH_PER_EMAIL_AND_ADDRESS', 5),
        // The same routes per client address alone, so rotating emails does not help.
        'per_address' => (int) env('LIMIT_AUTH_PER_ADDRESS', 30),
        // The same routes per email alone, so rotating addresses does not help either.
        'per_email' => (int) env('LIMIT_AUTH_PER_EMAIL', 20),
    ],

    'api' => [
        // Requests with a missing or bad token, per client address; a valid token is never counted.
        'failed_auth_per_address' => (int) env('LIMIT_API_FAILED_AUTH_PER_ADDRESS', 60),
        'per_token' => (int) env('LIMIT_API_PER_TOKEN', 120),
        // Higher than one token's limit, so several tokens of one person share a ceiling.
        'per_user' => (int) env('LIMIT_API_PER_USER', 300),
    ],

    'exports' => [
        // Exports of a workspace per minute for one person.
        'per_user' => 3,
        // The longest an export may take. The web server and the proxy each wait a little longer.
        'seconds' => 600,
        // A reader that stalls this long loses the snapshot, and the export breaks off.
        'idle_seconds' => 30,
        // The longest one query may run on past that limit.
        'query_seconds' => 60,
    ],

    'uploads' => [
        // File uploads per minute for one person; each one is read and hashed whole.
        'per_user' => (int) env('LIMIT_UPLOADS_PER_USER', 10),
    ],

];
