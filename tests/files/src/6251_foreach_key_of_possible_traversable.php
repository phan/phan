<?php

declare(strict_types=1);

namespace NS6251;

// The key of foreach over an object that is a \Traversable is not the name of a property (string).

function takesInt(int $i): void {}

/** @psalm-assert iterable<int,\stdClass> $value */
function assertIntKeyed(mixed $value): void {}

interface OnlyTraversable extends \Traversable {}

class Plain {
    public int $a = 0;
}

final class FinalPlain {
    public int $a = 0;
}

// A Plain with the keys 0 and 1
class PlainWithIntKeys extends Plain implements \IteratorAggregate {
    /** @return \ArrayIterator<int,string> */
    public function getIterator(): \ArrayIterator {
        return new \ArrayIterator(['a', 'b']);
    }
}

enum Suit {
    case Hearts;
}

// A \Countable narrowed to a \Traversable: the keys are unknown.
function countableNarrowedToTraversable(\Countable $c): void {
    if ($c instanceof \Traversable) {
        foreach ($c as $k => $_) {
            '@phan-debug-var $k';
            takesInt($k);
        }
    }
}

// An interface that extends only \Traversable: the keys are unknown.
function onlyTraversable(OnlyTraversable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
    }
}

// A \Countable narrowed to an \Iterator: the keys are those of \Iterator::key().
function countableNarrowedToIterator(\Countable $c): void {
    if ($c instanceof \Iterator) {
        foreach ($c as $k => $_) {
            '@phan-debug-var $k';
            takesInt($k);
        }
    }
}

// A native intersection type: the keys come from the \Traversable part only.
function nativeIntersection(\Countable&\Traversable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
    }
}

// A phpdoc intersection type: the keys come from the \Traversable part only.
/** @param \Countable&\Traversable<int,\stdClass> $c */
function phpdocIntersection(\Countable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
    }
}

// The same for the values.
/** @param \Countable&\Traversable<int,\stdClass> $c */
function phpdocIntersectionValue(\Countable $c): void {
    foreach ($c as $v) {
        '@phan-debug-var $v';
        echo $v->prop;
    }
}

// A \Countable asserted to be an iterable<int,\stdClass> is a \Countable&\Traversable<int,\stdClass>.
function assertedIterable(\Countable $c): void {
    assertIntKeyed($c);
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
    }
}

// A non-final class that is not a \Traversable: the keys are property names, but a subclass can be a \Traversable (no real type).
function nonFinalClass(Plain $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
        assert(\is_string($k));  // Not redundant: the keys of a PlainWithIntKeys are integers
    }
}

// An interface that is not a \Traversable: the same.
function interfaceNotTraversable(\Countable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
        assert(\is_string($k));  // Not redundant
    }
}

// \stdClass is not final either.
function stdClassObject(\stdClass $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
    }
}

// A final class that is not a \Traversable: the keys are property names.
function finalClass(FinalPlain $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
        assert(\is_string($k));  // Redundant
    }
}

// An enum is final.
function enumCase(Suit $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesInt($k);
    }
}

// The real key type of an array or a \Countable is unknown, not int|string.
/** @param array<int,\stdClass>|\Countable $c */
function arrayOrCountable(array|\Countable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        if (\is_int($k)) {
            echo "int\n";
        }
    }
}

function takesString(string $s): void {}

/** @extends \Traversable<string,int> */
interface StringKeyed extends \Traversable {}

// An array or a \Traversable whose keys are not known: the keys are not known to be those of the array.
/** @param array<int,string>|OnlyTraversable $c */
function arrayOrOnlyTraversable(array|OnlyTraversable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesString($k);
    }
}

// The same for \Traversable itself.
/** @param array<int,string>|\Traversable $c */
function arrayOrTraversable(array|\Traversable $c): void {
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesString($k);
    }
}

// A list or a \Traversable whose keys are known from phpdoc only: the real type of the key is not that of the list.
/** @param array<string,int> $a */
function listOrStringKeyed(array $a, StringKeyed $s, bool $b): void {
    $c = $b ? \array_values($a) : $s;
    foreach ($c as $k => $_) {
        '@phan-debug-var $k';
        takesString($k);
    }
}
