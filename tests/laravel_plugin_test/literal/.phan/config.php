<?php

// An application with a literal 'aliases' array in config/app.php (as before Laravel 11),
// and a user model in config/auth.php that cannot be read statically.
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', '../framework'],
    'exclude_analysis_directory_list' => ['../framework/'],
    'plugins' => ['LaravelPlugin'],
];
