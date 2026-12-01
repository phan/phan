<?php

// The framework's base configuration (Laravel 11+ merges it under the application's config/auth.php)
return [
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
    ],
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],
    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', App\Models\User::class),
        ],
    ],
];
