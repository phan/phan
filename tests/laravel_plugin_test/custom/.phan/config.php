<?php

// An application with its own subclass of Illuminate\Foundation\Application, which rebinds core container keys,
// its own bootstrap and no config/app.php or config/auth.php: the framework's container keys and base configuration are not used.
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', 'deps', '../framework'],
    'exclude_analysis_directory_list' => ['deps/', '../framework/'],
    'plugins' => ['LaravelPlugin'],
];
