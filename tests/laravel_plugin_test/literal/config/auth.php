<?php

return [
    'defaults' => [
        'guard' => 'web',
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
            // Only set in the environment: not known statically
            'model' => env('AUTH_MODEL'),
        ],
    ],
];
