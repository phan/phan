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
