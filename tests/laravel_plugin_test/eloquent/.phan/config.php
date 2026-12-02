<?php

// Eloquent models: calls that models forward to their query builder, local scopes, relation properties.
// (The framework is the stand-in in ../framework, with doc comments copied in shape from laravel/framework 13.x.)
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', '../framework'],
    'exclude_analysis_directory_list' => ['../framework/'],
    'plugins' => ['LaravelPlugin'],
    // (A relation property is not known to be non-null: no PhanRedundantCondition for `$user->profile?->isPublic()`)
    'redundant_condition_detection' => true,
];
