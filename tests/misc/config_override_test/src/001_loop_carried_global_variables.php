<?php
// With ignore_undeclared_variables_in_global_scope, reads of variables that a loop assigns are not reported in the global scope
foreach ([1, 2] as $x) {
    echo $y;
    $y = $x;
    unset($y);
}
foreach ([1, 2] as $v) {
    echo $memo ?? 'default';
    $memo = $v;
    unset($memo);
}
function loop_carried_in_function001(array $xs): void {
    foreach ($xs as $x) {
        echo $z;  // still reported in a function: not set on a path to the next iteration
        $z = $x;
        return;
    }
}
