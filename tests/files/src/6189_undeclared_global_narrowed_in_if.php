<?php
// A global variable that this file never assigns (e.g. set by a file that includes this one)
// must not keep the type narrowed by `!empty($x['key'])` after an `if` without `else`.
if (!empty($project['x'])) {
    '@phan-debug-var $project';
}
'@phan-debug-var $project';
if (!empty($nested['x']['y'])) {
    echo 1;
} else {
}
'@phan-debug-var $nested';
if (empty($other['x'])) {
    echo 2;
}
'@phan-debug-var $other';
if (rand(0, 1)) {
    $assigned = 1;
}
'@phan-debug-var $assigned';
