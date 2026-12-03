<?php
// After the branches of a falsey check on mixed are merged, the value is mixed again (not a nullable union).
function test6181Negation(mixed $m) {
    if (!$m) {
        '@phan-debug-var $m';
        echo "none";
    }
    '@phan-debug-var $m';
    echo $m['open'];
}

function test6181Empty(mixed $m) {
    if (empty($m)) {
        echo "no data";
    } else {
        '@phan-debug-var $m';
        echo count($m);
    }
    '@phan-debug-var $m';
    echo $m['open'];
}

/** @param mixed $m */
function test6181PhpdocMixed($m) {
    if (!$m) {
        echo "none";
    }
    '@phan-debug-var $m';
    echo $m['open'];
}

function test6181EarlyReturn(mixed $m) {
    if (!$m) {
        return;
    }
    '@phan-debug-var $m';
    echo $m['open'];
}

function test6181AssignNull(mixed $m) {
    if (!$m) {
        $m = null;
    }
    '@phan-debug-var $m';
    echo $m['open'];
}

function test6181FalseyOnly(mixed $m) {
    if (!$m) {
        '@phan-debug-var $m';
        echo $m['open'];
    }
}
