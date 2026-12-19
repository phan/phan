<?php

declare(strict_types=1);

namespace NS6253;

// The array spread operator keeps string keys: the real type of `[...$x]` is a list only if the real type of $x says its keys are int.
function takesString(string $s): void {}
function takesInts(int ...$i): void {}

/** @extends \Traversable<string> */
interface StringTraversable extends \Traversable {}

class IntKeyIterPhpdoc implements \Iterator {
    public function current(): string { return 'x'; }
    /** @return int */
    public function key(): mixed { return 0; }
    public function next(): void {} public function rewind(): void {}
    public function valid(): bool { return false; }
}

final class IntKeyIter implements \Iterator {
    public function current(): string { return 'x'; }
    public function key(): int { return 0; }
    public function next(): void {} public function rewind(): void {}
    public function valid(): bool { return false; }
}

class AggGenInt implements \IteratorAggregate {
    public const LIST = ['a', 'b'];
    /** @return \Generator<int,string> */
    public function getIterator(): \Generator { yield 'x'; }
}

class AggPhpdocIter implements \IteratorAggregate {
    /** @return IntKeyIter */
    public function getIterator(): \Traversable { return new IntKeyIter(); }
}

class AggRealIter implements \IteratorAggregate {
    public function getIterator(): IntKeyIter { return new IntKeyIter(); }
}

/** @return list<string> */
function listFromPhpdoc(): array { return ['a']; }

/** @return array{0:string} */
function shapeFromPhpdoc(): array { return ['a']; }

// Real list: array_is_list() is redundant and the int key is a Real mismatch.
function real_list(array $x): void {
    $a = [...\array_values($x)];
    '@phan-debug-var $a';
    foreach ($a as $k => $_) { takesString($k); }
    if (\array_is_list($a)) { echo 1; }
}

// Not a real list: an `array` may have string keys whatever its phpdoc says (no redundant condition, no Real mismatch).
/** @param list<string> $x */
function phpdoc_list(array $x): void {
    $a = [...$x];
    '@phan-debug-var $a';
    foreach ($a as $k => $_) { takesString($k); }
    if (\array_is_list($a)) { echo 1; }
}

// Not a real list: the int keys are phpdoc only.
/** @param array<int,string> $x */
function phpdoc_int_keys(array $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: an `iterable` may have string keys.
/** @param list<string> $x */
function phpdoc_list_iterable(iterable $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: nothing is known about $x.
function untyped($x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: the keys of a Traversable are unknown.
/** @param \Traversable<string> $x */
function traversable_values(\Traversable $x): void {
    $a = [...$x];
    '@phan-debug-var $a';
    foreach ($a as $k => $_) { takesString($k); }
    if (\array_is_list($a)) { echo 1; }
}

// Not a real list: the int keys are phpdoc only.
/** @param \Traversable<int,string> $x */
function traversable_int_keys(\Traversable $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: the int keys are phpdoc only.
/** @param \Generator<int,string> $x */
function generator_int_keys(\Generator $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: the keys of a Traversable are unknown.
function interface_values(StringTraversable $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: key() returns int only in phpdoc.
function iterator_phpdoc_key(IntKeyIterPhpdoc $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: getIterator() returns \Generator<int,string> only in phpdoc.
function aggregate_phpdoc_key(AggGenInt $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: listFromPhpdoc() really returns `array`.
function phpdoc_return(): array { $a = [...listFromPhpdoc()]; '@phan-debug-var $a'; return $a; }

// Not a real list: a value before the spread does not change that.
/** @param list<string> $x */
function value_and_phpdoc_list(array $x): array { $a = [1, ...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: one operand is a real list, the other one is not.
/** @param list<string> $x */
function real_and_phpdoc_list(array $x, array $y): array { $a = [...\array_values($y), ...$x]; '@phan-debug-var $a'; return $a; }

// Not a real list: getIterator() returns IntKeyIter only in phpdoc.
function aggregate_phpdoc_iterator(AggPhpdocIter $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Not a real array shape: the keys of an `array` are not known from its phpdoc array shape.
/** @param array{0:string} $x */
function phpdoc_shape(array $x): void {
    $a = [...$x];
    '@phan-debug-var $a';
    if (\array_is_list($a)) { echo 1; }
}

// Not a real array shape, but really non-empty.
/** @param array{0:string} $x */
function phpdoc_shape_and_value(array $x): array { $a = [...$x, 'z']; '@phan-debug-var $a'; return $a; }

// Not a real array shape: shapeFromPhpdoc() really returns `array`.
function phpdoc_shape_return(): array { $a = [...shapeFromPhpdoc()]; '@phan-debug-var $a'; return $a; }

// Not a real array shape: a real array shape next to a phpdoc one.
/** @param array{0:string} $x */
function real_and_phpdoc_shape(array $x, string $s): array { $r = [$s]; $a = [...$r, ...$x]; '@phan-debug-var $a'; return $a; }

// Real array shape: the array shape of $r is real, so array_is_list() is redundant.
function real_shape(string $s): void {
    $r = [$s];
    $a = [...$r];
    '@phan-debug-var $a';
    if (\array_is_list($a)) { echo 1; }
}

// Real list: getIterator() really returns IntKeyIter.
function aggregate_real_iterator(AggRealIter $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Real list: a list built with `$l[] = ...`.
function appended(string $s): array { $l = []; $l[] = $s; $l[] = $s; $a = [...$l]; '@phan-debug-var $a'; return $a; }

// Real list: explode() really returns a list.
function exploded(string $s): array { $a = [...\explode(',', $s)]; '@phan-debug-var $a'; return $a; }

// Real list: key() of a final class really returns int.
function iterator_real_key(IntKeyIter $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Real list: a class constant list (Phan folds the spread of a constant into an array shape).
function class_constant(): array { $a = [...AggGenInt::LIST]; '@phan-debug-var $a'; return $a; }

// Real list: two real lists.
function two_real_lists(array $x, string $s): array { $a = [...\array_values($x), ...\explode(',', $s)]; '@phan-debug-var $a'; return $a; }

// Real list: an empty array or a list.
function empty_or_list(bool $b): array { $a = [...($b ? [] : ['x'])]; '@phan-debug-var $a'; return $a; }

// Real list: the spread renumbers the int key 5, giving list<'a'> (not a shape).
function int_key_literal(): array { $a = [...[5 => 'a']]; '@phan-debug-var $a'; return $a; }

// Unchanged: an array with a string key is never a list.
/** @param list<int> $x */
function string_key_and_list(array $x): array { $a = ['a' => 1, ...$x]; '@phan-debug-var $a'; return $a; }

// Unchanged: an operand with string keys.
/** @param array<string,int> $x */
function string_keys(array $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }

// Unchanged: argument unpacking of a phpdoc list is not reported.
/** @param list<int> $x */
function argument_unpack(array $x): void { takesInts(...$x); }

// Not a real array shape: the explicit key 0 replaces the element of the phpdoc array shape, but $x can have string keys.
/** @param array{0:string} $x */
function phpdoc_shape_and_explicit_key(array $x): void {
    $a = [...$x, 0 => 'a'];
    '@phan-debug-var $a';
    if (\array_is_list($a)) { echo 1; }
}

// Not a real array shape: the same with two explicit keys.
/** @param array{0:string} $x */
function phpdoc_shape_and_explicit_keys(array $x): array { $a = [...$x, 1 => 'b', 0 => 'a']; '@phan-debug-var $a'; return $a; }

// Real array shape: the array shape of $r is real, and the explicit key 0 replaces its element.
function real_shape_and_explicit_key(string $s): void {
    $r = [$s];
    $a = [...$r, 0 => 'a'];
    '@phan-debug-var $a';
    if (\array_is_list($a)) { echo 1; }
}

class AggUnionIter implements \IteratorAggregate {
    /** @return IntKeyIter */
    public function getIterator(): IntKeyIter|\ArrayIterator { return new IntKeyIter(); }
}

// Not a real list: getIterator() can really return an \ArrayIterator, which can have string keys.
function aggregate_union_iterator(AggUnionIter $x): array { $a = [...$x]; '@phan-debug-var $a'; return $a; }
