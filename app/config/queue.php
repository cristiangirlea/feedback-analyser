<?php

return [

    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        // On the application's own connection, so a job is queued only if its transaction commits.
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => env('QUEUE_NAME', 'default'),
            'retry_after' => (int) env('QUEUE_RETRY_AFTER', 90),
            'after_commit' => false,
        ],

    ],

    // The framework's store keeps the payload and the exception text. The application keeps
    // its own record of a failure, without either, in the failed_jobs table.
    'failed' => [
        'driver' => 'null',
    ],

    // Touched by every turn of the worker's loop and read by the container's health check,
    // which fails once the file is older than the age. The age must exceed the longest job.
    'heartbeat' => [
        'file' => env('QUEUE_HEARTBEAT_FILE', '/tmp/feedback-worker-heartbeat'),
        'max_age' => (int) env('QUEUE_HEARTBEAT_MAX_AGE', 120),
    ],

];
