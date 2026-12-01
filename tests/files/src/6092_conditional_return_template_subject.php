<?php

namespace NS6092;

class Node {}
class ArrayNode extends Node { public function children(): int { return 1; } }
class ScalarNode extends Node {}

/** @template T of 'array'|'scalar' = 'array' */
class Tree {
    /** @param T $type */
    public function __construct(string $type = 'array') {}
    /** @return (T is 'array' ? ArrayNode : ScalarNode) */
    public function root(): Node { return new ArrayNode(); }
    /** @return (T is not 'array' ? ScalarNode : (T is 'scalar' ? Node : ArrayNode)) */
    public function nested(): Node { return new ArrayNode(); }
    /** @return (U is 'array' ? ArrayNode : ScalarNode) */
    public function notATemplate(): Node { return new ArrayNode(); }
    public function inside(): void {
        $r = $this->root();  // T is not known here
        '@phan-debug-var $r';
    }
}

/** @template T of 'array'|'scalar' */
class NoDefault {
    /** @return (T is 'array' ? ArrayNode : ScalarNode) */
    public function root(): Node { return new ArrayNode(); }
}

/**
 * @template T of 'array'|'scalar'
 * @param T $type
 * @return (T is 'array' ? ArrayNode : ScalarNode)
 */
function make(string $type): Node { return $type === 'array' ? new ArrayNode() : new ScalarNode(); }

class Factory {
    /**
     * @template T of 'array'|'scalar'
     * @param T $type
     * @return (T is 'array' ? ArrayNode : ScalarNode)
     */
    public function make(string $type): Node { return $type === 'array' ? new ArrayNode() : new ScalarNode(); }
}

/**
 * @param NoDefault<'scalar'> $scalar
 */
function test(Tree $bare, NoDefault $unknown, NoDefault $scalar, string $str, Factory $factory): void {
    $a = (new Tree())->root();
    '@phan-debug-var $a';
    echo $a->children();
    $b = (new Tree('scalar'))->root();
    '@phan-debug-var $b';
    echo $b->children();  // still reported
    $c = $bare->root();  // the default of T
    '@phan-debug-var $c';
    $d = $unknown->root();
    '@phan-debug-var $d';
    $e = $scalar->root();
    '@phan-debug-var $e';
    $f = make('array');
    '@phan-debug-var $f';
    $g = make('scalar');
    '@phan-debug-var $g';
    $h = make($str);
    '@phan-debug-var $h';
    $i = (new Tree('scalar'))->nested();
    '@phan-debug-var $i';
    $j = (new Tree())->nested();
    '@phan-debug-var $j';
    $k = $factory->make('scalar');
    '@phan-debug-var $k';
}

/** @extends Tree<'scalar'> */
class ScalarTree extends Tree {}

/**
 * @template U of 'array'|'scalar'
 * @extends Tree<U>
 */
class GenericTree extends Tree {}

/** @param GenericTree<'array'> $generic */
function testInherited(ScalarTree $scalar, GenericTree $generic): void {
    $a = $scalar->root();
    '@phan-debug-var $a';
    $b = $generic->root();
    '@phan-debug-var $b';
}

class ErrorNode extends Node {}

/** @template T of 'array'|'scalar'|'other' */
class ThreeWay {
    /** @return (T is 'array' ? ArrayNode : (T is 'scalar' ? ScalarNode : ErrorNode)) */
    public function root(): Node { return new ArrayNode(); }
}

/** @template T = int */
class Shadowing {
    /**
     * @template T
     * @param T $x
     * @return (T is string ? string : int)
     */
    public function f($x) { return \is_string($x) ? $x : 1; }
}

/**
 * @param ThreeWay<'array'|'scalar'> $two
 * @param ThreeWay<'scalar'|'other'> $other
 */
function testNarrowingAndShadowing(ThreeWay $two, ThreeWay $other, Shadowing $s): void {
    $a = $two->root();  // not ErrorNode
    '@phan-debug-var $a';
    $b = $other->root();  // not ArrayNode
    '@phan-debug-var $b';
    $c = $s->f('x');  // the T of the method, not the default of the T of the class
    '@phan-debug-var $c';
    $d = $s->f(1);
    '@phan-debug-var $d';
    var_dump($a, $b, $c, $d);
}
