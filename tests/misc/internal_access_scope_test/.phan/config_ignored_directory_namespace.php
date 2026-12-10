<?php

/**
 * Tests `internal_access_ignored_directory_list` with `internal_access_scope` set to `'namespace'`.
 */
$config = require __DIR__ . '/config_ignored_directory.php';
$config['internal_access_scope'] = 'namespace';
return $config;
