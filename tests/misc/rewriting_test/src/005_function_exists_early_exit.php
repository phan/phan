<?php
// simplify_ast rewrites `if (!C) {X}` to `if (C) {} else {X}`: the early exit still guards the call after it.
function early_exit_guard5(bool $flag): void {
    if (!function_exists('accepted5_return')) {
        return;
    }
    accepted5_return();
    if (!(function_exists('accepted5_not_and') && $flag)) {
        throw new RuntimeException('x');
    }
    accepted5_not_and();
    if (!function_exists('declined5_else')) {
        return;
    } else {
        echo 'x';
    }
    declined5_else();
    if (!function_exists('declined5_no_exit')) {
        echo 'x';
    }
    declined5_no_exit();
}
