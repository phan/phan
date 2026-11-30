<?php
// The template arguments of `@mixin Builder<TModel>` are used in the copies of the methods and properties
class Model6053 {}
class Product6053 extends Model6053 {}
/** @template TModel of Model6053 */
class EloquentBuilder6053 {
    /** @var ?TModel */
    public $model;
    /** @return TModel */
    public function firstOrFail() { throw new \RuntimeException(); }
    /** @return $this */
    public function where(string $c) { return $this; }
    /** @return list<TModel> */
    public function all(): array { return []; }
    /** @param TModel $m */
    public function add($m): void {}
}
/**
 * @template TRelatedModel of Model6053
 * @mixin EloquentBuilder6053<TRelatedModel>
 */
class HasMany6053 {
    public function __call(string $method, array $args) { return null; }
}
/** @mixin EloquentBuilder6053 */
class Untyped6053 {}
class Plain6053 {
    /** @return int */
    public function count() { return 0; }
}
/** @mixin Plain6053 */
class UsesPlain6053 {}
class Category6053 extends Model6053 {
    /** @return HasMany6053<Product6053> */
    public function products(): HasMany6053 { throw new \RuntimeException(); }
}
function takesProduct6053(Product6053 $p): void {}
function test6053(Category6053 $c, Untyped6053 $u, UsesPlain6053 $p): void {
    $first = $c->products()->firstOrFail();
    '@phan-debug-var $first';
    takesProduct6053($first);
    $chained = $c->products()->where('a')->firstOrFail();
    '@phan-debug-var $chained';
    $all = $c->products()->all();
    '@phan-debug-var $all';
    $model = $c->products()->model;
    '@phan-debug-var $model';
    $c->products()->add(new Model6053());  // warns
    $c->products()->add(new Product6053());
    // Without template arguments, the template types of the mixin class are unknown (not the raw template type)
    $x = $u->firstOrFail();
    '@phan-debug-var $x';
    $y = $u->model;
    '@phan-debug-var $y';
    $n = $p->count();
    '@phan-debug-var $n';
    $p->missing6053();  // warns
}

// In the parameters of a `@mixin` method, `static` is the mixin class (the object that the call is forwarded to)
/** @template TModel */
class QB6053 {
    /**
     * @param (\Closure(static): mixed)|string $column
     * @return $this
     */
    public function where($column) { return $this; }
    /** @param static $other */
    public function merge($other): void {}
}
/**
 * @template TRelated
 * @mixin QB6053<TRelated>
 */
class Rel6053 {
    /** @return $this */
    public function __call(string $n, array $a) { return $this; }
}
/** @param Rel6053<Model6053> $r */
function test6053b(Rel6053 $r, QB6053 $b): void {
    $r->where(function (QB6053 $q): void {});
    $r->where(fn (Rel6053 $q) => 1);  // warns: the closure is called with a QB6053
    $x = $r->where('a');
    '@phan-debug-var $x';
    $r->merge($b);
    $r->merge($r);  // warns
}

// Resolving `static` in a `@mixin` copy does not change the method of the mixin class (or the other copies of a trait method)
/** @template T */
class Box6053 {}
trait Searches6053 {
    /** @param Box6053<static> $query */
    public static function withdraw(Box6053 $query): void {}
}
class Contact6053 { use Searches6053; }
class Entity6053 { use Searches6053; }
/** @mixin Contact6053 */
class ContactResource6053 {
    public static function __callStatic(string $n, array $a): void {}
}
/**
 * @param Box6053<Contact6053> $c
 * @param Box6053<Entity6053> $e
 */
function test6053c(Box6053 $c, Box6053 $e): void {
    Entity6053::withdraw($e);
    Contact6053::withdraw($c);
    Contact6053::withdraw($e);  // warns
    ContactResource6053::withdraw($c);
}

// `@mixin Builder<static>`: a `static` in the template arguments is the class with the `@mixin`,
// and a `static` parameter of the mixin class is the mixin class
/** @template T */
class SB6053 {
    /** @param T $item */
    public function push($item): void {}
    /** @param static $other */
    public function merge($other): void {}
    /**
     * @template TOwn
     * @param TOwn $x
     * @return TOwn
     */
    public function ident($x) { return $x; }
}
/** @mixin SB6053<static> */
class SModel6053 {
    public function __call(string $n, array $a): void {}
}
/** @mixin SB6053<Product6053> */
class SColl6053 {
    public function __call(string $n, array $a): void {}
}
function test6053d(SModel6053 $m, SColl6053 $c, SB6053 $b): void {
    $m->push($m);
    $m->merge($b);
    $m->merge($m);  // warns
    $c->push(new Product6053());
    $c->push(5);  // warns
    $i = $c->ident(5);  // the method's own template type
    '@phan-debug-var $i';
}
