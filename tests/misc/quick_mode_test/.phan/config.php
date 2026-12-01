<?php
// Analysis with --quick (quick_mode), which does not keep the nodes of functions after parsing.
return [
    'directory_list' => ['src'],
    'quick_mode' => true,
    'error_prone_truthy_condition_detection' => true,
    'plugins' => [
        'UnusedSuppressionPlugin',
        'AddNeverReturnTypePlugin',
        'PossiblyStaticMethodPlugin',
    ],
];
