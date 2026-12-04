<?php

// The bootstrap of the Laravel 10 skeleton, which Laravel 11+ still supports (Application::configure() is not called)
$app = new Illuminate\Foundation\Application(
    $_ENV['APP_BASE_PATH'] ?? dirname(__DIR__)
);

$app->singleton(
    Illuminate\Contracts\Http\Kernel::class,
    App\Http\Kernel::class
);

return $app;
