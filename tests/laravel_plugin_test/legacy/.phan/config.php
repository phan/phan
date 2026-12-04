<?php

// An application with the bootstrap/app.php of Laravel 10 and older (new Application(...)) on Laravel 11+, and a config/app.php
// without 'aliases': the framework still merges its base configuration, so the default aliases are used
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', '../framework'],
    'exclude_analysis_directory_list' => ['../framework/'],
    'plugins' => ['LaravelPlugin'],
];
