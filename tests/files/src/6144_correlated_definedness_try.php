<?php
// A local variable assigned once by a statement of the body of a `try` statement of the function body is tracked
// where it is certainly assigned: in the body of the `try` after the assignment, and after a `try` whose `catch` blocks don't proceed.
function use16144(...$a): void {}
function work6144(): void {}
function e6144(): string { return 'a'; }

function inside6144(): void {  // defined
    try {
        $s = e6144();
        if ($s === 'a') { $v = 1; }
        if ($s === 'a') { use16144($v); }
    } catch (Exception) {}
}
function after_try_catch_continues6144(): void {
    try {
        $s = e6144();
        if ($s === 'a') { $v = 1; }
    } catch (Exception) {}
    if ($s === 'a') { use16144($v); }       // must report $v (and $s)
}
function after_try_catch_returns6144(): void {  // defined: the code after the try only runs if the body of the try completed
    try {
        $s = e6144();
        if ($s === 'a') { $v = 1; }
    } catch (Exception) { return; }
    if ($s === 'a') { use16144($v); }
}
function throw_between_first_statement6144(): void {
    try {
        $s = 'a';
        work6144();
        if ($s === 'a') { $v = 1; }
    } catch (Exception) {}
    if ($s === 'a') { use16144($v); }       // must report $v: work6144() may throw
}
function in_catch6144(): void {
    try {
        $s = e6144();
        work6144();
        if ($s === 'a') { $v = 1; }
    } catch (Exception) {
        if ($s === 'a') { use16144($v); }   // must report
    }
}
function in_finally6144(): void {
    try {
        $s = e6144();
        work6144();
        if ($s === 'a') { $v = 1; }
    } finally {
        if ($s === 'a') { use16144($v); }   // must report
    }
}
function in_finally_first6144(): void {
    try {
        $s = 'a';
        work6144();
        if ($s === 'a') { $v = 1; }
    } finally {
        if ($s === 'a') { use16144($v); }   // must report
    }
}
function test_in_finally_use_after6144(): void {
    try {
        $s = 'a';
        work6144();
    } finally {
        if ($s === 'a') { $v = 1; }
    }
    if ($s === 'a') { use16144($v); }      // still reported: Phan treats $s as possibly undefined in finally
}
function assigned_in_catch6144(): void {
    try {
        $s = e6144();
    } catch (Exception) {
        $s = 'b';
    }
    if ($s === 'a') { $v = 1; }
    if ($s === 'a') { use16144($v); }      // reported (two writes)
}
function nested_try6144(): void {
    try {
        try {
            $s = e6144();
            if ($s === 'a') { $v = 1; }
            if ($s === 'a') { use16144($v); }   // reported (not covered)
        } catch (Exception) {}
    } catch (Exception) {}
}
function try_in_loop6144(array $xs): void {
    foreach ($xs as $_) {
        try {
            $s = e6144();
            if ($s === 'a') { $v = 1; }
            if ($s === 'a') { use16144($v); }   // reported (not covered)
        } catch (Exception) {}
    }
}
function try_in_branch6144(bool $c): void {
    if ($c) {
        try {
            $s = e6144();
            if ($s === 'a') { $v = 1; }
            if ($s === 'a') { use16144($v); }   // reported (not covered)
        } catch (Exception) {}
    }
}

function guarded_in_try_used_after6144(): void {
    try {
        $s = e6144();
        if ($s === 'a') { $v = 1; }
        work6144();
    } catch (Exception) {
        return;
    }
    if ($s === 'a') { use16144($v); }  // defined: only reached when the whole body of the try ran
}
function guarded_after_subject_in_try6144(): void {
    try {
        $s = e6144();
    } catch (Exception) {
        return;
    }
    if ($s === 'a') { $v = 1; }
    if ($s === 'a') { use16144($v); }  // defined
}
function guarded_before_try6144(bool $c): void {
    if ($c) { $v = 1; }
    try {
        $s = e6144();
        if ($s === 'a') { use16144($v); }  // should warn: the condition on $s says nothing about $v
    } catch (Exception) {}
}
function subject_used_before_try6144(): void {
    echo isset($s) ? 1 : 2;
    try {
        $s = e6144();
        if ($s === 'a') { $v = 1; }
        if ($s === 'a') { use16144($v); }  // should warn: $s is used before the assignment
    } catch (Exception) {}
}
function second_assignment_in_finally6144(): void {
    try {
        $s = e6144();
        if ($s === 'a') { $v = 1; }
    } finally {
        $s = 'a';
    }
    if ($s === 'a') { use16144($v); }  // should warn: two assignments
}
