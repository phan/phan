<?php
// A strict in_array() that is false against a literal list containing null, false or true removes them from the needle's type
function negated_in_array_probe(string $t): ?string { return $t === '' ? null : $t; }
function negated_in_array_probe_bool(string $t): string|bool|null { return $t === '' ? null : ($t === 'a' ? false : ($t === 'b' ? true : $t)); }
function negated_in_array_takes_string(string $s): void { echo $s; }

/** @param array<string,string> $map */
function negated_in_array_null(string $t, array $map): void {
    $m = negated_in_array_probe($t);
    if (!in_array($m, ['other', null], true)) {
        '@phan-debug-var $m';  // string
        negated_in_array_takes_string($m);
    } else {
        '@phan-debug-var $m';  // 'other'|null
    }
    if (in_array($m, ['other', null], true)) {
        return;
    }
    '@phan-debug-var $m';  // string
    echo $map[$m];
    negated_in_array_takes_string($m);

    $b = negated_in_array_probe_bool($t);
    if (!in_array($b, [false, NULL, TRUE], true)) {
        '@phan-debug-var $b';  // string
    }
    if (!in_array($b, [false], true)) {
        '@phan-debug-var $b';  // ?string|?true
    }
}

function negated_in_array_null_not_narrowed(string $t, array $unknown): void {
    $n = negated_in_array_probe($t);
    if (!in_array($n, ['x', null])) {
        // Not strict: a loose comparison does not show that $n is not null, so null is not removed
        '@phan-debug-var $n';
        negated_in_array_takes_string($n);
    }
    if (!in_array($n, ['x', 'y'], true)) {
        // null is not in the haystack
        '@phan-debug-var $n';
        negated_in_array_takes_string($n);
    }
    if (!in_array($n, $unknown, true)) {
        // The haystack's elements are unknown
        negated_in_array_takes_string($n);
    }
    if (!in_array($n, [namespace\null], true)) {
        // A constant of the namespace, not the built-in null
        negated_in_array_takes_string($n);
    }
}

function negated_in_array_keys(string $t): void {
    $n = negated_in_array_probe($t);
    // Not narrowed: an entry with a key may overwrite another entry, so this array does not contain null
    if (!in_array($n, [null, 0 => 'x'], true)) {
        negated_in_array_takes_string($n);
    }
    $overrides = ['k' => 'x'];
    if (!in_array($n, ['k' => null, ...$overrides], true)) {
        negated_in_array_takes_string($n);
    }
}
