<?php
/** @param array<string, mixed> $opts */
function f6105(array $opts): int {
    $forms = $opts['forms'] ?? [];
    \assert(\is_iterable($forms));
    '@phan-debug-var $forms';
    $n = 0;
    foreach ($forms as $_) { $n++; }
    return $n;
}
function g6105(int $flag): int {
    $empty = $flag ? [] : 'x';
    if (\is_iterable($empty)) {
        '@phan-debug-var $empty';
        foreach ($empty as $_) {}  // still reported
    }
    return 0;
}
