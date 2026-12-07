<?php

return [

    // PostgreSQL is the only supported database, in tests as well.
    'default' => env('DB_CONNECTION', 'pgsql'),

    'connections' => [

        // The application, its queue worker and its console commands. This role owns no table.
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'feedback'),
            'username' => env('DB_USERNAME', 'feedback'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        // The role that owns the tables. Only `php artisan migrate --database=migration` uses it.
        'migration' => [
            'driver' => 'pgsql',
            'url' => env('DB_MIGRATION_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'feedback'),
            'username' => env('DB_MIGRATION_USERNAME', 'feedback_owner'),
            'password' => env('DB_MIGRATION_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

];
