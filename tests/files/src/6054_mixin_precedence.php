<?php
// A real method or property that a class declares or inherits takes precedence over a `@mixin` copy,
// whichever is imported first (traits are imported before the parent class).
interface BaseIface6054 { public function inReverse(): static; }
class Base6054 implements BaseIface6054 {
    public function inReverse(): static { return $this; }
    /** @return static */
    public function other() { return $this; }
    public static function find(): static { return new static(); }
    public string $label = '';
}
/** @mixin Base6054 */
trait NestedTrait6054 {}
interface SubIface6054 extends BaseIface6054 {}
// No PhanParamSignaturePHPDocMismatchReturnType for inReverse()
class Child6054 extends Base6054 implements SubIface6054 {
    use NestedTrait6054;
    public function other(): static { return $this; }
}
class Other6054 {
    public function label(): int { return 1; }
    public int $label = 0;
    public function extra(): int { return 2; }
}
/** @mixin Other6054 */
trait OtherTrait6054 {}
class Child2_6054 extends Base6054 {
    use OtherTrait6054;
}
function test6054(Child6054 $c, Child2_6054 $d): void {
    $a = $c->inReverse();
    '@phan-debug-var $a';
    $b = Child6054::find();
    '@phan-debug-var $b';
    $l = $d->label;  // the real property of Base6054, not the `@mixin` copy
    '@phan-debug-var $l';
    $e = $d->extra();
    '@phan-debug-var $e';
    Child2_6054::extra();  // warns: instance method called statically
    $d->undefined6054();  // warns
}

// The `@mixin` of a class takes precedence over a `@mixin` copy that it inherits
class A6054 { public function v(): int { return 1; } }
class B6054 { public function v(): string { return ''; } }
/** @mixin A6054 */
class P6054 { public function __call(string $n, array $a) { return null; } }
/** @mixin B6054 */
class Q6054 extends P6054 {}
function test6054b(Q6054 $q, P6054 $p): void {
    $v = $q->v();
    '@phan-debug-var $v';
    $w = $p->v();
    '@phan-debug-var $w';
}

// A method declared in the class is still checked against the `@mixin` method of the parent class
/** @mixin A6054 */
class R6054 {}
class S6054 extends R6054 {
    public function v(): string { return ''; }  // warns (PHPDoc issue)
}
/** @mixin Missing6054 */
class Bad6054 {}  // warns
