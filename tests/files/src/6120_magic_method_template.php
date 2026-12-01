<?php
/**
 * @method static T applyFilters<T>(string $filter, T $value, mixed ...$args)
 * @method T pick<T>(T $value)
 * @method T first<T>(list<T> $values)
 * @method T only<T of \Countable>(T $value)
 * @method array{0:K,1:V} pair<K, V>(K $key, V $value)
 */
class Hooks6120 {
    public static function __callStatic(string $n, array $a): mixed { return $a[1] ?? null; }
    public function __call(string $n, array $a): mixed { return $a[0] ?? null; }
}
final class SubHooks6120 extends Hooks6120 {}

function test6120(Hooks6120 $h, SubHooks6120 $s, ArrayObject $ao): void {
    $x = Hooks6120::applyFilters('f', 42);
    echo strlen($x);  // should warn: int
    $y = $h->pick('s');
    echo intdiv($y, 2);  // should warn: string
    $z = $s->first([1.5, 2.5]);
    echo strlen($z);  // should warn: float
    $c = $h->only($ao);
    '@phan-debug-var $c';
    $h->only('not countable');  // should warn
    $p = $h->pair('k', 2);
    '@phan-debug-var $p';
    $h->undeclaredMagic();
}
/**
 * @method U pick<T of int, U of T>(T $a, U $b)
 * @method V later<V of W, W of \Countable>(V $v, W $w)
 */
class Bounds6120 { public function __call(string $n, array $a): mixed { return $a[0]; } }
function test_bounds_6120(Bounds6120 $b, ArrayObject $ao): void {
    $r = $b->pick(1, 2);
    '@phan-debug-var $r';
    $b->pick(1, 'x');  // should warn: U of T of int
    $l = $b->later($ao, $ao);
    '@phan-debug-var $l';
    $b->later('x', $ao);  // should warn
}
/**
 * @template T
 * @method T pick<T>(T $value)
 * @method T get()
 */
class Base6120 { public function __call(string $n, array $a): mixed { return $a[0] ?? null; } }
/** @extends Base6120<string> */
class Child6120 extends Base6120 {}
/**
 * @template T
 * @method T pickT<T>(T $value)
 * @method T getT()
 */
trait Picks6120 {}
class UsesTrait6120 {
    /** @use Picks6120<string> */
    use Picks6120;
    public function __call(string $n, array $a): mixed { return $a[0] ?? null; }
}
/** @mixin Base6120<string> */
class Mixin6120 { public function __call(string $n, array $a): mixed { return $a[0] ?? null; } }
function test_shadow_6120(Child6120 $c, UsesTrait6120 $u, Mixin6120 $m): void {
    $a = $c->pick(42);
    '@phan-debug-var $a';
    echo intdiv($c->get(), 2);  // should warn: the class's T is string
    $b = $u->pickT(42);
    '@phan-debug-var $b';
    echo intdiv($u->getT(), 2);  // should warn
    $d = $m->pick(42);
    '@phan-debug-var $d';
    echo intdiv($m->get(), 2);  // should warn
}

/**
 * A bound with commas of its own.
 * @method T keep<T of array{a:int,b:string}, U of int>(T $value, U $count)
 */
class ShapeBound6120 {
    /** @param list<mixed> $args */
    public function __call(string $name, array $args): mixed { return $args[0]; }
}
function shape_bound_6120(ShapeBound6120 $k): void {
    $r = $k->keep(['a' => 1, 'b' => 'x'], 2);
    '@phan-debug-var $r';
    $k->keep(5, 2);  // should warn
    $k->keep(['a' => 1, 'b' => 'x'], 'no');  // should warn
}
