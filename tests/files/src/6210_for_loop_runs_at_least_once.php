<?php

// The condition is true for the initial value: the body runs at least once, so $code is defined after the loop.
function for_once_smaller(): array {
    for ($i = 0; $i < 4; $i++) {
        $code[] = 0;
    }
    return $code;
}

function for_once_smaller_or_equal(): array {
    for ($i = 1; $i <= 4; $i++) {
        $code[] = $i;
    }
    return $code;
}

function for_once_decreasing(): int {
    for ($i = 3; $i >= 0; $i--) {
        $last = $i;
    }
    return $last;
}

function for_once_reversed_operands(): int {
    for ($i = 0; 4 > $i; $i++) {
        $last = $i;
    }
    return $last;
}

function for_once_not_identical(): int {
    for ($i = 0; $i !== 10; $i++) {
        $last = $i;
    }
    return $last;
}

// Still possibly undeclared below.
function for_unknown_bound(int $n): int {
    for ($i = 0; $i < $n; $i++) {
        $last = $i;
    }
    return $last;
}

function for_never_runs_zero(): int {
    for ($i = 0; $i < 0; $i++) {
        $last = $i;
    }
    return $last;
}

function for_never_runs_five(): int {
    for ($i = 5; $i < 4; $i++) {
        $last = $i;
    }
    return $last;
}

function g(): int {
    return 0;
}

function for_init_not_literal(): int {
    for ($i = g(); $i < 4; $i++) {
        $last = $i;
    }
    return $last;
}

function for_multiple_conditions(int $n): int {
    for ($i = 0, $j = 0; $i < 4, $j < $n; $i++, $j++) {
        $last = $i;
    }
    return $last;
}

function for_no_init(int $i): int {
    for (; $i < 4; $i++) {
        $last = $i;
    }
    return $last;
}

function for_break_before_assignment(bool $b): int {
    for ($i = 0; $i < 4; $i++) {
        if ($b) {
            break;
        }
        $last = $i;
    }
    return $last;
}

function for_continue_before_assignment(bool $b): int {
    for ($i = 0; $i < 4; $i++) {
        if ($b) {
            continue;
        }
        $last = $i;
    }
    return $last;
}

function for_assignment_in_if(bool $b): int {
    for ($i = 0; $i < 4; $i++) {
        if ($b) {
            $last = $i;
        }
    }
    return $last;
}

// `===` is not used to decide: if $i is a reference to a typed property, `$i = 0` may store 0.0, and `0.0 === 0` is false
function identical6210(): int {
    for ($i = 0; $i === 0; $i++) {
        $last = 1;
    }
    return $last;  // still reported
}
// `!==` is only used when the values differ
function notIdenticalSameValue6210(): int {
    for ($i = 0; $i !== 0.0; $i++) {
        $last = 1;
        break;
    }
    return $last;  // still reported
}
// An initial value with a fraction is not used to decide: if $x is a reference to an int property, `$x = 1.5` may store 1
function fraction6210(): int {
    for ($x = 1.5; $x > 1; $x--) {
        $last = 1;
    }
    return $last;  // still reported
}
// Nor is an integer that a float cannot represent: if $i is a reference to a float property, 2**53 + 1 is stored as 2**53
function largeInt6210(): int {
    for ($i = 9007199254740993; $i > 9007199254740992; $i--) {
        $last = 1;
    }
    return $last;  // still reported
}
// A float with a whole value is used
function wholeFloat6210(): int {
    for ($x = 0.0; $x < 1.0; $x += 0.25) {
        $last = 1;
    }
    return $last;
}
