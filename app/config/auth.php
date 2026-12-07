<?php

use App\Models\User;

return [

    'defaults' => [
        'guard' => 'api',
        'passwords' => 'users',
    ],

    // The middleware that reads the bearer token sets this guard's user.
    'guards' => [
        'api' => [
            'driver' => 'api-token',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
    ],

];
