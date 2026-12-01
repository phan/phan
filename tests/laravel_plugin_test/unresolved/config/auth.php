<?php

// Two returns: which one gives the configuration is only known at run time
if (file_exists(__DIR__ . '/auth-local.php')) {
    return require __DIR__ . '/auth-local.php';
}

return [
    'defaults' => ['guard' => 'web'],
    'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],
    'providers' => ['users' => ['driver' => 'eloquent', 'model' => App\Models\User::class]],
];
