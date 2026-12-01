<?php

namespace NS6078;

// Other syntax of PHPStan and Psalm: `__benevolent<T>`, `pure-callable(...)`, and assertions of pseudo-types that Phan reads as wider types.

/**
 * @param __benevolent<int|false> $benevolent
 * @param __benevolent<array<string, int>|null> $nested
 * @param pure-callable(int): string $pure_callable
 * @param pure-Closure(string): int $pure_closure
 */
function misc($benevolent, $nested, $pure_callable, $pure_closure): void {
    '@phan-debug-var $benevolent, $nested, $pure_callable, $pure_closure';
}

/** @phpstan-assert view-string $value */
function assertView(mixed $value): void {}

/** @phpstan-assert !view-string $value */
function assertNotView(mixed $value): void {}

/** @phpstan-assert-if-true html-escaped-string $value */
function isEscaped(mixed $value): bool { return \is_string($value); }

/**
 * @param string|int $a
 * @param string|int $b
 * @param string|int $c
 */
function test($a, $b, $c): void {
    assertView($a);
    // (Not every string is a view name: a string is not removed from the type of $b)
    assertNotView($b);
    if (isEscaped($c)) {
        '@phan-debug-var $c';
    } else {
        '@phan-debug-var $c';
    }
    '@phan-debug-var $a, $b';
}

// The opposite of a type that Phan reads as a wider one is not used, with any spelling of it.
/** @phpstan-assert !\view-string $value */
function assertNotQualifiedView(mixed $value): void {}

/** @phpstan-assert !?view-string $value */
function assertNotNullableView(mixed $value): void {}

/** @phpstan-assert !view-string|null $value */
function assertNotViewOrNull(mixed $value): void {}

/** @phpstan-assert !list<view-string> $value */
function assertNotViewList(mixed $value): void {}

/** @phpstan-assert !float $value */
function assertNotFloat(mixed $value): void {}

/**
 * @param string|int $a
 * @param string|int $b
 * @param string|int|null $c
 * @param list<string>|int $d
 * @param int<1, 5>|string $e
 */
function testNegations($a, $b, $c, $d, $e): void {
    assertNotQualifiedView($a);
    assertNotNullableView($b);
    assertNotViewOrNull($c);
    assertNotViewList($d);
    // (A range is not a float, even though it can be passed where a float is expected)
    assertNotFloat($e);
    '@phan-debug-var $a, $b, $c, $d, $e';
}
