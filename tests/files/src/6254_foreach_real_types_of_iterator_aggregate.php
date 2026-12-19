<?php

declare(strict_types=1);

namespace NS6254;

// The key and value of foreach over an IteratorAggregate have the real types of the methods of its iterator
// only if getIterator() really returns that iterator class.
function takesInt(int $i): void {}
function takesString(string $s): void {}

final class IntKeyIter implements \Iterator {
    public function current(): string { return 'x'; }
    public function key(): int { return 0; }
    public function next(): void {}
    public function rewind(): void {}
    public function valid(): bool { return false; }
}

class AggPhpdoc implements \IteratorAggregate {
    /** @return IntKeyIter */
    public function getIterator(): \Traversable { return new IntKeyIter(); }
}

class AggReal implements \IteratorAggregate {
    public function getIterator(): IntKeyIter { return new IntKeyIter(); }
}

class SubPhpdoc extends AggPhpdoc {}

class SubReal extends AggReal {}

class AggGenerator implements \IteratorAggregate {
    /** @return \Generator<int,string> */
    public function getIterator(): \Generator { yield 'x'; }
}

class AggArrayIterator implements \IteratorAggregate {
    /** @return \ArrayIterator<int,string> */
    public function getIterator(): \ArrayIterator { return new \ArrayIterator(['x']); }
}

// Not real: getIterator() returns IntKeyIter only in phpdoc (non-Real mismatches, no redundant condition).
function phpdoc_iterator(AggPhpdoc $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

// Real: getIterator() really returns IntKeyIter (Real mismatches, redundant condition).
function real_iterator(AggReal $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

// Not real: the inherited getIterator() returns IntKeyIter only in phpdoc.
function inherited_phpdoc_iterator(SubPhpdoc $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

// Real: the inherited getIterator() really returns IntKeyIter.
function inherited_real_iterator(SubReal $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

// Not real: the types of the keys and values of a \Generator are phpdoc only.
function generator_iterator(AggGenerator $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

// Not real: the types of the keys and values of an \ArrayIterator are phpdoc only.
function array_iterator(AggArrayIterator $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

function takesArray(array $a): void {}

class AggUnion implements \IteratorAggregate {
    /** @return IntKeyIter */
    public function getIterator(): IntKeyIter|\ArrayIterator { return new IntKeyIter(); }
}

// Not real: getIterator() can really return an \ArrayIterator, whose keys and values can be of any type.
function union_iterator(AggUnion $x): void {
    foreach ($x as $k => $v) {
        '@phan-debug-var $k, $v';
        takesString($k);
        takesInt($v);
        assert(\is_int($k));
    }
}

// Not real: the values of $x are known only from phpdoc, so the value 1 of the array is not the real type of $v.
function phpdoc_iterator_or_array(bool $b, AggPhpdoc $x): void {
    foreach ($b ? $x : [1] as $v) {
        '@phan-debug-var $v';
        takesArray($v);
    }
}

// Not real: the value of the array is known only from phpdoc.
/** @param string $s */
function phpdoc_value_or_array(bool $b, $s): void {
    foreach ($b ? [$s] : [1] as $v) {
        '@phan-debug-var $v';
        takesArray($v);
    }
}

// Real: getIterator() really returns IntKeyIter.
function real_iterator_or_array(bool $b, AggReal $x): void {
    foreach ($b ? $x : [1] as $v) {
        '@phan-debug-var $v';
        takesArray($v);
    }
}

// Real: two arrays with real values.
function two_arrays(bool $b, string $s): void {
    foreach ($b ? [$s] : [1] as $v) {
        '@phan-debug-var $v';
        takesArray($v);
    }
}

// Real: an empty array has no values.
function empty_array_or_array(bool $b): void {
    foreach ($b ? [] : [1] as $v) {
        '@phan-debug-var $v';
        takesArray($v);
    }
}
