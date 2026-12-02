<?php
namespace NS6155;

function takesArray(array $a): void {}
function resetRegistry(): void { Reg::$items = null; }
function resetRegistryLater(): \Generator { Reg::$items = null; yield 1; }

// A: creating a closure from a callable, or a generator, does not run the body: what it assigns does not apply yet
// (A generator method that may be overridden is treated as a call: see 6006)
final class Reg {
    public static ?array $items = null;
    public ?array $p = null;
    public static function reset(): void { Reg::$items = null; }
    public static function resetLater(): \Generator { self::$items = null; yield 1; }
    public function clear(): void { $this->p = null; }
    public function clearLater(): \Generator { $this->p = null; yield 1; }

    public static function closures(Reg $o): void {
        Reg::$items = [];
        $a = resetRegistry(...);
        $b = Reg::reset(...);
        $c = self::reset(...);
        $d = $o->clear(...);
        takesArray(Reg::$items);  // not reported
        $o->p = [];
        $e = $o->clear(...);
        takesArray($o->p);  // not reported
        $a();
        takesArray(Reg::$items);  // reported: calling the closure runs resetRegistry()
    }

    public static function generators(Reg $o): void {
        Reg::$items = [];
        $g1 = resetRegistryLater();
        $g2 = self::resetLater();
        $g3 = Reg::resetLater();
        takesArray(Reg::$items);  // not reported
        $o->p = [];
        $g4 = $o->clearLater();
        takesArray($o->p);  // not reported
    }

    public function closuresOnThis(): void {
        $this->p = [];
        $f = $this->clear(...);
        $g = $this->clearLater();
        takesArray($this->p);  // not reported
        $this->clear();
        takesArray($this->p);  // reported: clear() assigns null
    }
}

// B: a call through `self::` updates the static properties of other classes, as the other calls do
class B4 { public static array $data = []; }
class A4 {
    public static function m(): void {
        B4::$data = ['old' => 1];
        self::resetB();
        echo B4::$data['new'];  // not reported: resetB() may assign it
    }
    public static function resetB(): void { B4::$data = ['new' => 2]; }
}

// C: an untracked write to a property of a generic receiver gives the type of a read of it (with the template type of the receiver)
class Base {}
class Child extends Base {}
/** @template T of Base */
class Box {
    /** @var array<T> */
    public $items = [];
}
/** @param Child[] $c */
function takesChildren(array $c): void {}
/** @param Box<Child> $box */
function genericReceiver(Box $box): void {
    \sort($box->items);
    takesChildren($box->items);  // not reported
}

// D: an untracked write to a property of a receiver that may be an instance of several classes forgets what was inferred
class A6 {
    /** @var list<string> */
    public $p = [];
}
class B6 {
    /** @var list<array> */
    public $p = [];
}
function unionReceiver(A6|B6 $box): void {
    \sort($box->p);
    if ($box instanceof B6) {
        echo \count($box->p[0]);  // not reported
    }
}

// E (current behaviour, not consistent): a method declared before the caller was analyzed first, and what it assigns (null) is added
// to what was inferred (`array{}|null`, which is accepted where `array` is expected); one declared after it is not analyzed yet,
// and the declared type is added (`?array|?array{}`, which is not). (Making both `?array{}` reports the setters of 0798 and 5960)
class R3 {
    public static ?array $items = null;
    public static function before(): void { self::$items = null; }
    public static function c1(): void { self::$items = []; self::before(); echo \count(self::$items); }  // not reported
    public static function c2(): void { self::$items = []; self::after(); echo \count(self::$items); }  // reported
    public static function after(): void { self::$items = null; }
}

// F: a foreach target that is an offset of a property writes inside the property
class O {
    public ?array $items = null;
}
function foreachIntoOffset(O $obj, array $values): void {
    $obj->items = [];
    foreach ($values as $obj->items[]) {
    }
    echo \count($obj->items);  // not reported
}

// G: receivers of the same generic class with other template arguments may be the same object
/** @template-covariant T */
class CBox {
    public array $data = [];
}
/**
 * @param CBox<Child> $a
 * @param CBox<Base> $b
 */
function covariantAlias(CBox $a, CBox $b): void {
    $a->data = ['old' => 1];
    $b->data = ['new' => 2];
    echo $a->data['new'];  // not reported: $b may be $a
}
