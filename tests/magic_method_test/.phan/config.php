<?php

declare(strict_types=1);

use Phan\Issue;

/**
 * The configuration of the MagicMethodCapability fixture suite (see test.sh).
 */
return [
    'target_php_version' => '8.1',
    'directory_list' => ['src'],
    'minimum_severity' => Issue::SEVERITY_LOW,
    // This is a test of Phan itself
    'cache_polyfill_asts' => false,
    'plugins' => [
        '.phan/plugins/MagicMethodTestPlugin.php',
    ],
];
