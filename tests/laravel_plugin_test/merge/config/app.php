<?php

use App\Support\Helper;
use Illuminate\Support\Facades\Facade;

return [
    'name' => env('APP_NAME', 'Laravel'),

    'aliases' => Facade::defaultAliases()->merge([
        'Helper' => Helper::class,
        // A declared class has precedence over an alias with its name
        'Thing' => App\Support\Thing::class,
    ])->forget([
        'Auth',
    ])->toArray(),
];
