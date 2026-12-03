<?php
// A type of a generic class without template arguments gives each template type of the class its default,
// else its bound, else mixed, when a template type of a function is extracted from an argument of that type.

/** @template T = mixed */
class MixedDefault6183 {}

/** @template T = string */
class StringDefault6183 {}

/** @template T */
class Unbounded6183 {}

/** @template T of Countable */
class Bounded6183 {}

/** @extends StringDefault6183<float> */
class FloatSub6183 extends StringDefault6183 {}

/**
 * @template U = int
 * @param MixedDefault6183<U> $box
 * @return U
 */
function unwrap_mixed6183(MixedDefault6183 $box) { throw new Exception(); }

/**
 * @template U = int
 * @param ?StringDefault6183<U> $box
 * @return U
 */
function unwrap_string6183(?StringDefault6183 $box) { throw new Exception(); }

/**
 * @template U
 * @param Unbounded6183<U> $box
 * @return U
 */
function unwrap_unbounded6183(Unbounded6183 $box) { throw new Exception(); }

/**
 * @template U
 * @param Bounded6183<U> $box
 * @return U
 */
function unwrap_bounded6183(Bounded6183 $box) { throw new Exception(); }

/**
 * @param MixedDefault6183 $bare
 * @param MixedDefault6183<int> $explicit
 * @param MixedDefault6183|MixedDefault6183<int> $union
 * @param StringDefault6183 $bare_string
 * @param ?StringDefault6183 $nullable_bare_string
 * @param StringDefault6183<bool> $explicit_string
 * @param Unbounded6183 $unbounded
 * @param Bounded6183 $bounded
 */
function test6183($bare, $explicit, $union, $bare_string, $nullable_bare_string, $explicit_string, $unbounded, $bounded, FloatSub6183 $sub) {
    $a = unwrap_mixed6183($bare);
    '@phan-debug-var $a';
    $b = unwrap_mixed6183(new MixedDefault6183());
    '@phan-debug-var $b';
    $c = unwrap_mixed6183($explicit);
    '@phan-debug-var $c';
    $d = unwrap_mixed6183($union);
    '@phan-debug-var $d';
    $e = unwrap_string6183($bare_string);
    '@phan-debug-var $e';
    $f = unwrap_string6183($nullable_bare_string);
    '@phan-debug-var $f';
    $g = unwrap_string6183($explicit_string);
    '@phan-debug-var $g';
    $h = unwrap_string6183(null);
    '@phan-debug-var $h';
    $i = unwrap_unbounded6183($unbounded);
    '@phan-debug-var $i';
    $j = unwrap_bounded6183($bounded);
    '@phan-debug-var $j';
    // A subclass is not a type of the generic class without template arguments (the template types are not inferred from it)
    $k = unwrap_string6183($sub);
    '@phan-debug-var $k';
    return [$a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k];
}

/**
 * @template U = int
 * @param stringdefault6183<U> $box written in another case than the class
 * @return U
 */
function unwrap_other_case6183($box)
{
    throw new \Exception(\get_class($box));
}

function test_other_case6183(StringDefault6183 $bare): void
{
    // Class names are case-insensitive: still the default of the class (string)
    $x = unwrap_other_case6183($bare);
    '@phan-debug-var $x';
}
