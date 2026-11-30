<?php
// The body of a function with a parameter passed by reference is analyzed again with the types of a call's arguments.
// A declared type of a by-reference parameter is kept for that analysis, the same as for a by-value parameter.
namespace NS6066;

abstract class Node {
    /**
     * @template T of self
     * @template TList of array<T>|null
     * @param TList $list
     * @return \Generator<T>
     */
    protected static function &walk(?array &$list): \Generator
    {
        if ($list === null) {
            return;
        }
        foreach ($list as &$item) {
            yield $item;
        }
        $list = array_values(array_filter($list, fn(?self $item) => $item !== null));
    }
}

final class Leaf extends Node {}

final class Parent_ extends Node {
    /** @var Leaf[] */
    public array $children = [];

    /** @return \Generator<Leaf> */
    public function &getIterator(): \Generator {
        foreach (self::walk($this->children) as &$item) {
            yield $item;
        }
    }
}

/** @param ?array $list */
function countIt(?array &$list): int {
    if ($list === null) {  // not an impossible comparison: $list is declared as ?array
        return 0;
    }
    return count($list);
}

class P {
    public array $children = [];
    public function f(): int {
        return countIt($this->children);
    }
}

/**
 * @return \Generator<int>
 */
function &genuineYieldMismatch(array &$values): \Generator {
    $s = 'x';
    yield $s;  // should warn: string is not int
    foreach ($values as &$v) {
        yield $v;
    }
}

function callGenuine(): void {
    $strings = ['a', 'b'];
    foreach (genuineYieldMismatch($strings) as $_) {
    }
}

function declaredIntByRef(int &$x): void {
    $x->method();  // should warn: $x is an int
}

function untypedByRef(&$x): void {
    $x->method();  // should warn in the analysis with the caller's argument (an int)
}

function callByRef(): void {
    $i = 1;
    declaredIntByRef($i);
    $j = 2;
    untypedByRef($j);
}
