<?php
// A call of a function that is not declared is not reported when it is guarded by function_exists() with the same literal name.

namespace NS6172 {
    use function Other6172\imported6172;

    function namespaced_guards(): void {
        // An unqualified call in a namespace calls NS6172\f() if it exists, and the global f() otherwise: both names guard it.
        if (function_exists('unqualified6172_a')) {
            unqualified6172_a();
        }
        if (function_exists('NS6172\unqualified6172_b')) {
            unqualified6172_b();
        }
        if (function_exists('ns6172\FQ6172_c')) {
            \NS6172\fq6172_c();
        }
        if (function_exists('NS6172\relative6172_d')) {
            namespace\relative6172_d();
        }
        // Declined: a fully qualified call of another function than the one checked
        if (function_exists('fq6172_e')) {
            \NS6172\fq6172_e();
        }
        if (function_exists('NS6172\global6172_f')) {
            \global6172_f();
        }
        // Declined: qualified names and imported functions
        if (function_exists('NS6172\Sub\qualified6172_g')) {
            Sub\qualified6172_g();
        }
        if (function_exists('Other6172\imported6172')) {
            imported6172();
        }
    }
}

namespace {
    function accepted_guards(bool $flag, bool $other): void {
        if (function_exists('guarded6172_if')) {
            guarded6172_if();
            foreach ([1] as $_) {
                $x = guarded6172_if(guarded6172_if());
            }
        } elseif (function_exists('guarded6172_elseif')) {
            guarded6172_elseif();
        }
        if (function_exists('guarded6172_and_left') && $flag) {
            guarded6172_and_left();
        }
        if ($flag && function_exists('guarded6172_and_right')) {
            guarded6172_and_right();
        }
        if (($flag && function_exists('guarded6172_nested')) && $other) {
            guarded6172_nested();
        }
        $y = function_exists('guarded6172_ternary') ? guarded6172_ternary() : null;
        function_exists('guarded6172_and_expr') && guarded6172_and_expr();
        function_exists('guarded6172_chain') && $flag && guarded6172_chain();
        if (function_exists('guarded6172_in_cond') && guarded6172_in_cond()) {
        }
        if (function_exists('\GUARDED6172_Case')) {
            \guarded6172_case();
        }
        echo $x ?? null, $y;
    }

    function declined_guards(bool $flag, string $name): void {
        if (function_exists('declined6172_else')) {
        } else {
            declined6172_else();
        }
        if (function_exists('declined6172_other_name')) {
            declined6172_different_name();
        }
        if (function_exists('declined6172_or') || $flag) {
            declined6172_or();
        }
        function_exists('declined6172_or_expr') || declined6172_or_expr();
        if (!function_exists('declined6172_negated')) {
            declined6172_negated();
        }
        $a = function_exists('declined6172_ternary_false') ? null : declined6172_ternary_false();
        $b = function_exists('declined6172_short_ternary') ?: declined6172_short_ternary();
        if (function_exists($name)) {
            declined6172_variable();
        }
        if (function_exists(DECLINED6172_CONSTANT)) {
            declined6172_constant();
        }
        if (is_callable('declined6172_is_callable')) {
            declined6172_is_callable();
        }
        if (function_exists('declined6172_closure')) {
            $c = function () {
                declined6172_closure();
            };
            $d = fn() => declined6172_closure();
        }
        if (function_exists('declined6172_in_callable')) {
            $e = array_map('declined6172_in_callable', []);
        }
        echo $a, $b;
    }

    function declined_early_return(): void {
        if (!function_exists('declined6172_early_return')) {
            return;
        }
        declined6172_early_return();
    }

    const DECLINED6172_CONSTANT = 'declined6172_constant';

    if (function_exists('declined6172_function_boundary')) {
        function declined6172_function_boundary_user(): void {
            declined6172_function_boundary();
        }
        class Declined6172Boundary {
            public function m(): void {
                declined6172_function_boundary();
            }
        }
    }

    // The variable's type is inferred again for the negated condition (from the function's stored body), which must not report the guarded call
    function fallback_guarded(): void {
        $s = function_exists('fallback6172_guarded') ? @fallback6172_guarded() : false;
        if (!$s) {
            echo 'not called';
        }
    }

    function fallback_unguarded(): void {
        $s = fallback6172_unguarded();
        if (!$s) {
            echo 'reported once';
        }
    }
}

namespace ForeachGuard6172 {
    // The type of the iterated call is inferred before the call itself is analyzed
    function foreach_guarded(): void {
        if (function_exists('foreach6172_guarded')) {
            foreach (foreach6172_guarded() as $value) {
                echo $value;
            }
        }
        if (function_exists('foreach6172_nested')) {
            foreach (@foreach6172_nested() as $value) {
                echo $value;
            }
        }
        foreach (function_exists('foreach6172_ternary') ? foreach6172_ternary() : [] as $value) {
            echo $value;
        }
        foreach (@foreach6172_nested_unguarded() as $value) {
            echo $value;
        }
        if (function_exists('foreach6172_other')) {
            foreach (foreach6172_unguarded() as $value) {
                echo $value;
            }
        }
    }
}

namespace ArrayKeyGuard6172 {
    // The type of an array key is inferred before the key itself is analyzed
    function array_key_guarded(array $values): void {
        if (function_exists('key6172_guarded')) {
            $a = [key6172_guarded() => 1];
            [key6172_guarded() => $b] = $values;
            echo count($a), $b;
        }
        $c = [key6172_unguarded() => 1];
        echo count($c);
    }

    // `function_exists(...)` creates a closure, it is not a check
    function first_class_callable_is_not_a_guard(): void {
        if (function_exists(...)) {
            callable6172_unguarded();
        }
    }
}
