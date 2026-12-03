<?php

/**
 * @template T
 */
class Box6186 {
    /** @var ?array<T> */
    public $prop;

    /**
     * @param mixed $out
     * @param-out ?array<T> $out
     */
    public function out(&$out): void { $out = null; }

    /** @return ?array<T> */
    public function nullableArray() { return null; }

    /** @return ?T[] */
    public function nullableBracketArray() { return null; }

    /** @return ?list<T> */
    public function nullableList() { return null; }

    /** @return ?non-empty-array<T> */
    public function nullableNonEmptyArray() { return null; }

    /** @return array<T> */
    public function nonNullableArray() { return []; }

    /** @return list<T> */
    public function nonNullableList() { return []; }
}

/**
 * @template T
 * @param T $x
 * @return ?array<T>
 */
function wrap6186($x) { return $x ? [$x] : null; }

/**
 * @param Box6186<int> $b
 * @param Box6186<?int> $n
 * @param Box6186<int|string> $u
 */
function test6186(Box6186 $b, Box6186 $n, Box6186 $u): void {
    $b->out($o);
    '@phan-debug-var $o';
    $p = $b->prop;
    '@phan-debug-var $p';
    $a1 = $b->nullableArray();
    '@phan-debug-var $a1';
    $a2 = $b->nullableBracketArray();
    '@phan-debug-var $a2';
    $a3 = $b->nullableList();
    '@phan-debug-var $a3';
    $a4 = $b->nullableNonEmptyArray();
    '@phan-debug-var $a4';
    $a5 = $b->nonNullableArray();
    '@phan-debug-var $a5';
    $a6 = $b->nonNullableList();
    '@phan-debug-var $a6';
    $f = wrap6186(new ArrayObject());
    '@phan-debug-var $f';
    $n1 = $n->nullableArray();
    '@phan-debug-var $n1';
    $n2 = $n->nonNullableArray();
    '@phan-debug-var $n2';
    $u1 = $u->nullableArray();
    '@phan-debug-var $u1';
    $u2 = $u->nonNullableArray();
    '@phan-debug-var $u2';
    echo array_sum($b->nullableArray());
    echo array_sum($b->nonNullableArray());
    var_export([$p, $a1, $a2, $a3, $a4, $a5, $a6, $f, $n1, $n2, $u1, $u2]);
}
