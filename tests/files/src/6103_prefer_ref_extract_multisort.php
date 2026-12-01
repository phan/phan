<?php
// extract() and array_multisort() take their array "prefer-ref": a non-variable is passed by value.
/** @return array<string,int> */
function data6103(): array { return ['a' => 1]; }
function test6103(): int {
    extract(data6103());
    extract(['b' => 2]);
    $x = [3, 1, 2];
    array_multisort($x);
    array_multisort(data6103(), SORT_DESC, [1, 2]);
    array_shift(explode(',', 'a,b'));  // still reported
    return count($x);
}
