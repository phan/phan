<?php
// A template type of a function is inferred from an argument whose class inherits from the class of the parameter
// through `@extends` or `@implements` (at any depth) with the template arguments of those annotations.

/** @template T = string */
class Box6185 {}

/** @extends Box6185<float> */
class FloatBox6185 extends Box6185 {}

/** @extends FloatBox6185 */
class FloatBoxChild6185 extends FloatBox6185 {}

// Without `@extends`: the default of the template type of the parent class
class PlainBox6185 extends Box6185 {}

/**
 * @template V
 * @extends Box6185<V>
 */
class PassBox6185 extends Box6185 {}

/**
 * @template A
 * @template B
 * @extends Box6185<B>
 */
class SecondBox6185 extends Box6185 {}

/** @template T */
class Unrelated6185 {}

class UnrelatedPlain6185 {}

/** @template X */
interface Holder6185 {}

/** @implements Holder6185<bool> */
class BoolHolder6185 implements Holder6185 {}

/** @template T */
class Level1_6185 {}

/**
 * @template T2
 * @extends Level1_6185<array<T2>>
 */
class Level2_6185 extends Level1_6185 {}

/** @extends Level2_6185<int> */
class Level3_6185 extends Level2_6185 {}

class Item6185 {}

/** @extends ArrayObject<int, Item6185> */
class ItemList6185 extends ArrayObject {}

/**
 * @template U = int
 * @param Box6185<U> $box
 * @return U
 */
function unwrap6185(Box6185 $box) { throw new Exception(); }

/**
 * @template U = int
 * @param ?Box6185<U> $box
 * @return U
 */
function unwrap_nullable6185(?Box6185 $box) { throw new Exception(); }

/**
 * @template U
 * @param Holder6185<U> $holder
 * @return U
 */
function unhold6185(Holder6185 $holder) { throw new Exception(); }

/**
 * @template U
 * @param Level1_6185<U> $level
 * @return U
 */
function unlevel6185(Level1_6185 $level) { throw new Exception(); }

/**
 * @template TKey
 * @template TValue
 * @param ArrayObject<TKey, TValue> $object
 * @return array<TKey, TValue>
 */
function to_array6185(ArrayObject $object) { throw new Exception(); }

/**
 * @template K
 * @template V
 * @param Iterator<K, V> $iterator
 * @return array<K, V>
 */
function iterator_to_array6185(Iterator $iterator) { throw new Exception(); }

/**
 * @param PassBox6185<bool> $pass
 * @param SecondBox6185<bool, string> $second
 * @param FloatBox6185|Box6185<bool> $union
 * @param Box6185<bool> $explicit
 * @param Unrelated6185<bool> $unrelated
 * @param ArrayIterator<string, Item6185> $array_iterator
 * @param Generator<int, Item6185> $generator
 */
function test6185(
    FloatBox6185 $float,
    FloatBoxChild6185 $child,
    PlainBox6185 $plain,
    $pass,
    $second,
    $union,
    ?FloatBox6185 $nullable,
    $explicit,
    $unrelated,
    UnrelatedPlain6185 $unrelated_plain,
    BoolHolder6185 $holder,
    Level3_6185 $level,
    ItemList6185 $list,
    $array_iterator,
    $generator
) {
    $a = unwrap6185($float);
    '@phan-debug-var $a';
    $b = unwrap6185($child);
    '@phan-debug-var $b';
    $c = unwrap6185($plain);
    '@phan-debug-var $c';
    $d = unwrap6185($pass);
    '@phan-debug-var $d';
    $e = unwrap6185($second);
    '@phan-debug-var $e';
    $f = unwrap6185($union);
    '@phan-debug-var $f';
    $g = unwrap_nullable6185($nullable);
    '@phan-debug-var $g';
    $h = unwrap6185($explicit);
    '@phan-debug-var $h';
    // Unchanged for classes that do not inherit from Box6185
    $i = unwrap6185($unrelated);
    '@phan-debug-var $i';
    $j = unwrap6185($unrelated_plain);
    '@phan-debug-var $j';
    $k = unhold6185($holder);
    '@phan-debug-var $k';
    $l = unlevel6185($level);
    '@phan-debug-var $l';
    $m = to_array6185($list);
    '@phan-debug-var $m';
    $n = iterator_to_array6185($array_iterator);
    '@phan-debug-var $n';
    $o = iterator_to_array6185($generator);
    '@phan-debug-var $o';
    return [$a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, $n, $o];
}
