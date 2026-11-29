<?php

namespace NS338;

function takes_int_338(int $i): int {
    return $i;
}

/**
 * @suppress PhanTypeMismatchArgumentReal the dead side of the version check
 */
function dead_ternary_argument_338(): int {
    return takes_int_338(PHP_VERSION_ID < 80000 ? 'bad' : 1);
}

/**
 * @suppress PhanTypeMismatchArgumentReal the dead side of the version check
 */
function dead_else_ternary_argument_338(): int {
    return takes_int_338(PHP_VERSION_ID >= 80000 ? 1 : 'bad');
}

function dead_branch_338(array $a): void {
    if (PHP_VERSION_ID < 80000) {
        // @phan-suppress-next-line PhanUndeclaredFunction
        each($a);
    }
}

function live_338(): int {
    return takes_int_338('still reported');
}
