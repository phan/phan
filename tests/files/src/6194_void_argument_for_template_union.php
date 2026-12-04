<?php
function v6194(): void {}
/**
 * @template T
 * @param T|int $x
 * @return T
 */
function t6194($x) { return $x; }
/**
 * @template T
 * @param T|string|null $x
 * @return T
 */
function u6194($x) { return $x; }
function test6194(): void {
    $a = t6194(v6194());
    '@phan-debug-var $a';
    $b = u6194(v6194());
    '@phan-debug-var $b';
    $c = t6194(1);
    '@phan-debug-var $c';
}
