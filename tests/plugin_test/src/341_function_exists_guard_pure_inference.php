<?php
// With infer_pure_methods, the calls of a function are resolved before its body is analyzed. That must not report a call guarded by function_exists().
function guarded341(): int {
    if (function_exists('undeclared341_guarded')) {
        return undeclared341_guarded();
    }
    return 1;
}
function unguarded341(): int {
    return undeclared341_unguarded();
}
echo guarded341(), unguarded341();
