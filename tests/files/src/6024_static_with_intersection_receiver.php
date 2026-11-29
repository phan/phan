<?php
/**
 * @template TKey of array-key
 * @template TValue
 */
abstract class Coll6024 {
    /**
     * @template TMapValue
     * @param callable(TValue, TKey): TMapValue $callback
     * @return static<TKey, TMapValue>
     */
    abstract public function map(callable $callback);
    public function all(): array { return []; }
}
/** @return Coll6024&iterable<string> */
function getColl6024(): Coll6024 { throw new RuntimeException(); }
/** @return ?(Coll6024&iterable<string>) */
function getNullableColl6024(): ?Coll6024 { throw new RuntimeException(); }
/** @return Coll6024&Countable */
function getCountableColl6024(): Coll6024 { throw new RuntimeException(); }
function getPlainColl6024(): Coll6024 { throw new RuntimeException(); }
function consume6024(array $a): void { var_dump($a); }
function f6024(): void {
    // This used to crash with EmptyFQSENException
    consume6024(getColl6024()->map(fn (string $s) => 1)->all());
    $x = getColl6024()->map(fn (string $s) => 1);
    '@phan-debug-var $x';
    $all = $x->all();
    '@phan-debug-var $all';
    $y = getNullableColl6024()?->map(fn (string $s) => 1);
    '@phan-debug-var $y';
    // Two class parts: the template parameters are dropped
    $c = getCountableColl6024()->map(fn (string $s) => 1);
    '@phan-debug-var $c';
    // A plain class receiver is unchanged
    $z = getPlainColl6024()->map(fn (string $s) => 1);
    '@phan-debug-var $z';
    var_dump($all, $y, $c, $z);
}

/**
 * A receiver that has template parameters already, and another class: they are not kept for the result
 * @param Coll6024<int,string>&Countable $c
 */
function test_parameterized_6024($c): void {
    $mapped = $c->map(fn (string $s) => 1);
    '@phan-debug-var $mapped';
}
/**
 * The other part of the receiver says nothing about the result
 * @param Coll6024<int,string>&iterable<string> $c
 */
function test_other_part_6024($c): void {
    $mapped = $c->map(fn (string $s) => 1);
    '@phan-debug-var $mapped';
}
