<?php

// An application whose config/app.php and config/auth.php exist but cannot be read statically:
// the framework's base configuration must not be used instead.
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', '../framework'],
    'exclude_analysis_directory_list' => ['../framework/'],
    'plugins' => ['LaravelPlugin'],
];
