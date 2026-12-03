<?php
// A call of a function that is not declared is not reported after an earlier `if (!function_exists('f')) { return; }`
// in the same or an enclosing statement list of the function body.

namespace NS6174 {
    function namespaced(): void {
        if (!function_exists('NS6174\unqualified6174_a')) {
            return;
        }
        unqualified6174_a();
        // Declined: a fully qualified call of another function than the one checked
        if (!function_exists('fq6174_b')) {
            return;
        }
        \NS6174\fq6174_b();
    }
}

namespace {
    class Exception6174 extends Exception {}

    function accepted_return(): bool {
        accepted6174_return();  // before the guard: reported
        if (!function_exists('accepted6174_return')) {
            return false;
        }
        accepted6174_return();
        return (bool)@accepted6174_return();
    }

    function accepted_throw(string $f): void {
        if (!function_exists('accepted6174_throw')) {
            throw new Exception6174('missing');
        }
        if ($f !== '') {
            foreach ([1] as $_) {
                accepted6174_throw($f);
            }
        }
    }

    function accepted_or(string $f, bool $a, bool $b, bool $c): void {
        if (!function_exists('accepted6174_or') || !$a) {
            exit(1);
        }
        accepted6174_or($f);
        if ($b || !function_exists('accepted6174_or_right')) {
            die();
        }
        accepted6174_or_right();
        if (!(function_exists('accepted6174_not_and') && $c)) {
            return;
        }
        accepted6174_not_and();
    }

    function accepted_loop(array $list): void {
        foreach ($list as $_) {
            if (!function_exists('accepted6174_continue')) {
                continue;
            }
            accepted6174_continue();
        }
        while (true) {
            if (!function_exists('accepted6174_break')) {
                break;
            }
            accepted6174_break();
        }
        switch (count($list)) {
            case 1:
                if (!function_exists('accepted6174_switch')) {
                    break;
                }
                accepted6174_switch();
                break;
        }
    }

    function declined(bool $flag, array $list): void {
        if (!function_exists('declined6174_no_exit')) {
            echo 'x';
        }
        declined6174_no_exit();
        if (!function_exists('declined6174_else')) {
            return;
        } else {
            echo 'x';
        }
        declined6174_else();
        if (!function_exists('declined6174_elseif')) {
            return;
        } elseif ($flag) {
            echo 'x';
        }
        declined6174_elseif();
        if (!function_exists('declined6174_other_name')) {
            return;
        }
        declined6174_different_name();
        if (function_exists('declined6174_not_negated')) {
            return;
        }
        declined6174_not_negated();
        if (!function_exists('declined6174_and') && $flag) {
            return;
        }
        declined6174_and();
        if (!function_exists('declined6174_closure')) {
            return;
        }
        $c = function (): void {
            declined6174_closure();
        };
        $c();
        $d = fn() => declined6174_closure();
        $d();
        foreach ($list as $_) {
            if (!function_exists('declined6174_nested_block')) {
                continue;
            }
            echo 'x';
        }
        declined6174_nested_block();
        if ($flag) {
            if (!function_exists('declined6174_sibling_block')) {
                return;
            }
        } else {
            declined6174_sibling_block();
        }
        if (!function_exists('declined6174_maybe_exit')) {
            if ($flag) {
                return;
            }
        }
        declined6174_maybe_exit();
    }

    function declined_function_boundary(): void {
        if (!function_exists('declined6174_function_boundary')) {
            return;
        }
        function declined6174_function_boundary_user(): void {
            declined6174_function_boundary();
        }
    }

    // Global scope is a body too
    if (!function_exists('accepted6174_global')) {
        return;
    }
    accepted6174_global();
}

namespace Goto6174 {
    // A label between the guard and the call: goto may skip the check
    function label_after_guard(bool $skip): void {
        if ($skip) {
            goto invoke;
        }
        if (!function_exists('declined6174_goto')) {
            return;
        }
        invoke:
        declined6174_goto();
    }
    function nested_label_after_guard(bool $skip): void {
        if ($skip) {
            goto inner;
        }
        if (!function_exists('declined6174_goto_nested')) {
            return;
        }
        if (rand(0, 1)) {
            inner:
            echo 'x';
        }
        declined6174_goto_nested();
    }
    // A label before the guard does not matter
    function label_before_guard(): void {
        start:
        if (!function_exists('accepted6174_goto')) {
            return;
        }
        if (rand(0, 1)) {
            goto start;
        }
        accepted6174_goto();
    }
}
