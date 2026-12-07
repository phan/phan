<?php

namespace NS6231;

class MemC { public function listAll(array $a) { return 1; } }

function testCallable(?MemC $m, MemC $n): void {
    // $m may be a MemC, so [$m, 'listAll'] may be callable: not a Real mismatch.
    call_user_func_array([$m, 'listAll'], [[]]);
    call_user_func_array([$n, 'listAll'], [[]]);
    // Still Real: these arrays are never callable.
    call_user_func_array([null, 'listAll'], [[]]);
    call_user_func_array([1, 'listAll'], [[]]);
}
