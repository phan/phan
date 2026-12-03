<?php

namespace NS6170;

class Foo {
    public function ok(): bool { return true; }
}

function useFoo(Foo $x): void {}

// A truthiness check of a value whose real type cannot be falsey does not widen its type
function f1(bool $b): void { if ($b) { $x = new Foo(); if ($x && $x->ok()) { echo 1; } useFoo($x); } }
function f2(bool $b): void { if ($b) { $x = new Foo(); if (!$x || !$x->ok()) { echo 1; } useFoo($x); } }
function f3(bool $b): void { if ($b) { $x = new Foo(); if (!($x && $x->ok())) { echo 1; } useFoo($x); } }
function f4(bool $b): void { if ($b) { $x = new Foo(); if (!$x) { echo 1; } useFoo($x); } }
function f5(bool $b): void { if ($b) { $x = new Foo(); $y = ($x && $x->ok()) ? 1 : 2; useFoo($x); echo $y; } }
function f6(bool $b): void { if ($b) { $x = new Foo(); while ($x && $x->ok()) { break; } useFoo($x); } }
function f7(bool $b): void { if ($b) { $x = new Foo(); if (empty($x) || $b) { echo 1; } useFoo($x); } }
function f8(Foo $x, bool $b): void { if ($b) { if ($x && $x->ok()) { echo 1; } useFoo($x); } }
function f9(Foo $x): void { if (!$x || !$x->ok()) { echo 1; } useFoo($x); }
function f10(Foo $x): void { if (!$x) { '@phan-debug-var $x'; $x->ok(); } }
function f11(\SimpleXMLElement $x, bool $b): void { if ($b) { if ($x && $x->child) { echo 1; } '@phan-debug-var $x'; } }

// Types that can be falsey, phpdoc-only types and possibly undefined variables are narrowed as before
function g1(?Foo $x, bool $b): void {
    if ($b) {
        if ($x && $x->ok()) {
            '@phan-debug-var $x';
        } elseif (!$x) {
            '@phan-debug-var $x';
        }
        '@phan-debug-var $x';
    }
}
/** @param Foo $x */
function g2($x, bool $b): void { if ($b) { if ($x && $x->ok()) { echo 1; } '@phan-debug-var $x'; } }
function g3(int $x, bool $b): void { if ($b) { if (!$x) { '@phan-debug-var $x'; } } }
function g4(bool $b): void { if ($b) { $x = new Foo(); } if ($b) { if ($x && $x->ok()) { echo 1; } '@phan-debug-var $x'; } }
