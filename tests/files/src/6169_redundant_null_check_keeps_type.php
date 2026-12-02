<?php

namespace NS6169;

class Foo {
    public function m(): void {}
}

function useFoo(Foo $x): void {}
function useInt(int $x): void {}

// A redundant check of a value whose real type cannot be null (or false) does not widen its type
function f1(Foo $x): void { if ($x !== null) { echo 1; } useFoo($x); }
function f2(Foo $x): void { if ($x === null) { echo 1; } useFoo($x); }
function f3(Foo $x): void { if ($x != null) { echo 1; } useFoo($x); }
function f4(Foo $x): void { if (!is_null($x)) { echo 1; } useFoo($x); }
function f5(Foo $x): void { if (isset($x)) { echo 1; } useFoo($x); }
function f6(Foo $x): void { if ($x !== null) { echo 1; } else { echo 2; } useFoo($x); }
function f7(int $x): void { if ($x !== null) { echo 1; } useInt($x); }
function f8(): void { $x = new Foo(); if ($x !== null) { echo 1; } useFoo($x); }
function f9(Foo $x): void { if ($x !== false) { echo 1; } useFoo($x); }
function f10(Foo $x): void { if ($x !== null) { return; } useFoo($x); }
function f11(Foo $x): void { if ($x === null) { $x->m(); } useFoo($x); }

class HasProp {
    public Foo $p;
    public static Foo $s;
    public function check(): void {
        if (self::$s !== null) { echo 1; }
        $s = self::$s; '@phan-debug-var $s';
        if ($this->p === null) { $this->p->m(); }
    }
}

// These still narrow and still warn
function g1(?Foo $x): void {
    if ($x !== null) { echo 1; }
    useFoo($x);
    if ($x === null) { return; }
    useFoo($x);
}
function g2(Foo $x): void { if (rand(0, 1)) { $x = null; } if ($x === null) { echo 1; } useFoo($x); }
/** @param Foo $x */
function g3($x): void { if ($x !== null) { echo 1; } useFoo($x); }
/** @param Foo $x */
function g4($x): void { if ($x === null) { echo 1; } '@phan-debug-var $x'; }
function g5(Foo|false $x): void { if ($x !== false) { echo 1; } '@phan-debug-var $x'; }
// A real int or true cannot be false either
function f12(int $x): void { if ($x !== false) { echo 1; } '@phan-debug-var $x'; }
function f13(): void { $x = true; if ($x !== false) { echo 1; } '@phan-debug-var $x'; }
// These still narrow
function g6(bool $x): void { if ($x !== false) { '@phan-debug-var $x'; } else { '@phan-debug-var $x'; } '@phan-debug-var $x'; }
function g7(int|false $x): void { if ($x !== false) { '@phan-debug-var $x'; } else { '@phan-debug-var $x'; } '@phan-debug-var $x'; }
function g8(?int $x): void { if ($x === null) { '@phan-debug-var $x'; } '@phan-debug-var $x'; }
// isset() on a property whose type cannot be null (if it is false, the typed property is uninitialized, not null)
class IssetProp {
    public Foo $p;
    public static Foo $s;
    public ?Foo $n = null;
    /** @var Foo */
    public $doc;
    public function check(): void {
        self::$s = new Foo(); if (isset(self::$s)) { echo 1; } $a = self::$s; '@phan-debug-var $a';
        $this->p = new Foo(); if (isset($this->p)) { echo 1; } $b = $this->p; '@phan-debug-var $b';
        if (!isset($this->n)) { $c = $this->n; '@phan-debug-var $c'; }  // still null
        if (!isset($this->doc)) { $d = $this->doc; '@phan-debug-var $d'; }  // still null
    }
    public static function noAssignment(): void { if (isset(self::$s)) { echo 1; } $e = self::$s; '@phan-debug-var $e'; }
}
