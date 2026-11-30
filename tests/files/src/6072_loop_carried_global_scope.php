<?php
// Loop-carried variables in the global scope
namespace NS6072;

foreach ([1, 2] as $v) {
    echo $memo ?? 'default';  // not reported in the global scope, as for any undefined variable
    $memo = $v;
    unset($memo);
}
foreach ([1, 2] as $x) {
    echo $y;  // should warn: unset before the next iteration
    $y = $x;
    unset($y);
}
$first = true;
foreach ([1, 2] as $x) {
    if (!$first) {
        echo $prev['k'];  // set by the previous iteration
    }
    $prev = ['k' => $x];
    $first = false;
}
