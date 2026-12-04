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
    // No config/app.php, and the application extends the container: no default aliases
    \DB::select('select 1');
    // Package aliases are registered (PackageManifest reads installed.json in any application that registers facades)
    \Debugbar::info('a package alias');
    // No config/auth.php, and the application extends the container: as declared
    $user = auth()->user();                    '@phan-debug-var $user';
}

function custom_container_keys(): void
{
    // 'auth' is a core key, which this application may bind to anything: not the facade alias \Auth
    $auth = app('auth');                       '@phan-debug-var $auth';
    // The container looks up the exact string: 'Auth' is the alias, 'debugbar' is not 'Debugbar'
    $facade = app('Auth');                     '@phan-debug-var $facade';
    $lowercase = app('debugbar');              '@phan-debug-var $lowercase';
    $debugbar = app('Debugbar');               '@phan-debug-var $debugbar';
}
