<?php

// A Laravel 11+ application: config/app.php merges its aliases into Facade::defaultAliases(),
// config/auth.php has two guards with different models, and an installed package has an alias.
// (The framework is the minimal stand-in in ../framework.)
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', 'deps', '../framework'],
    'exclude_analysis_directory_list' => ['deps/', '../framework/'],
    'plugins' => ['LaravelPlugin'],
];
