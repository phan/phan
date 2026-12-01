<?php

use App\Environment;

class CustomSettings
{
    public Environment $config;

    public function __construct()
    {
        // The application binds its own class to 'config': the framework's container keys are not used
        $this->config = app('config');
        $config = app('config');               '@phan-debug-var $config';
        echo $config->allowTelemetry;
    }
}

function custom_application(): void
{
    // No config/app.php, and not the Laravel 11+ bootstrap: no default aliases
    \DB::select('select 1');
    // Package aliases are registered (PackageManifest reads installed.json in any application that registers facades)
    \Debugbar::info('a package alias');
    // No config/auth.php, and not the Laravel 11+ bootstrap: as declared
    $user = auth()->user();                    '@phan-debug-var $user';
}
