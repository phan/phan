<?php

// An application without config/app.php and config/auth.php: the framework's base configuration is used (Laravel 11+)
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', '../framework'],
    'exclude_analysis_directory_list' => ['../framework/'],
    'plugins' => ['LaravelPlugin'],
];
