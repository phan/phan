<?php

/**
 * Tests `internal_access_ignored_directory_list`: the `@internal` elements declared in third_party/acme/lib/
 * may be used anywhere, while the ones of the other packages are checked as before.
 */
$config = require __DIR__ . '/config.php';
$config['internal_access_ignored_directory_list'] = ['third_party/acme/lib/'];
return $config;
