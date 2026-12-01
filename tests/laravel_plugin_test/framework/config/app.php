<?php

use Illuminate\Support\Facades\Facade;

// The framework's base configuration (Laravel 11+ merges it under the application's config/app.php)
return [
    'name' => env('APP_NAME', 'Laravel'),
    'aliases' => Facade::defaultAliases()->merge([
        // 'Example' => App\Facades\Example::class,
    ])->toArray(),
];
