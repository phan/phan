<?php

// Eloquent of Laravel 10 and older (../framework10): the builder and the relations are not generic, and the builder's doc comments
// use `static` for the model. The plugin does not resolve Eloquent calls or relation properties: the results are what they are without it.
// (The rest of the framework is the stand-in in ../framework, without its Database classes.)
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src', 'app', '../framework', '../framework10'],
    'exclude_file_regex' => '@framework[/\\\\]src[/\\\\]Illuminate[/\\\\]Database[/\\\\]@',
    'exclude_analysis_directory_list' => ['../framework/', '../framework10/'],
    'plugins' => ['LaravelPlugin'],
];
