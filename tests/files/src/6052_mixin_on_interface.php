<?php
// `@mixin` on an interface describes the objects of that interface type:
// the copies are not abstract, and the classes implementing the interface do not inherit them.
class Model6052 {
    /** @return static */
    public static function query() { return new static(); }
    public function save(): bool { return true; }
    public string $name = '';
}
/** @mixin Model6052 */
interface HasMedia6052 {
    public function media(): array;
}
class Workspace6052 extends Model6052 implements HasMedia6052 {
    public function media(): array { return []; }
}
// Implements the interface without extending the mixin class: it gets nothing from the `@mixin`
class Plain6052 implements HasMedia6052 {
    public function media(): array { return []; }
}
function test6052(HasMedia6052 $m, Plain6052 $p): void {
    $w = Workspace6052::query();  // no PhanAbstractStaticMethodCall
    '@phan-debug-var $w';
    $ok = $m->save();
    '@phan-debug-var $ok';
    echo $m->name;
    $m->undefinedMethod6052();  // warns
    HasMedia6052::query();  // warns: an interface has no static methods
    $m::query();
    $p->save();  // warns: Plain6052 has no save()
}

// Laravel's contracts: a chain of interfaces with `@mixin`, implemented by a class that declares the methods
/** @template TV */
class BaseCol6052 {}
/**
 * @template TV
 * @extends BaseCol6052<TV>
 */
class EloquentCol6052 extends BaseCol6052 {}
/** @mixin QueryBuilder6052 */
interface QueryBuilderContract6052 {}
/** @mixin EloquentBuilder6052 */
interface EloquentBuilderContract6052 extends QueryBuilderContract6052 {}
class QueryBuilder6052 {
    /** @return BaseCol6052<\stdClass> */
    public function get(array $columns = ['*']) { return new BaseCol6052(); }
    public function toSql(): string { return ''; }
}
/**
 * @template TModel
 * @mixin QueryBuilder6052
 */
class EloquentBuilder6052 implements EloquentBuilderContract6052 {
    /** @return EloquentCol6052<TModel> */
    public function get(array $columns = ['*']) { return new EloquentCol6052(); }
    public function __call(string $method, array $args) { return null; }
}
/** @extends EloquentBuilder6052<\stdClass> */
class CacheableBuilder6052 extends EloquentBuilder6052 {
    public function get(array $columns = ['*']) {  // no PhanParamSignatureMismatch
        return parent::get($columns);
    }
}
function test6052b(CacheableBuilder6052 $c, EloquentBuilderContract6052 $e, QueryBuilderContract6052 $q): void {
    $r = $c->get();
    '@phan-debug-var $r';
    $s = $e->get();  // the `@mixin` of EloquentBuilderContract6052 takes precedence over the one it inherits
    '@phan-debug-var $s';
    $t = $q->get();
    '@phan-debug-var $t';
    $u = $e->toSql();
    '@phan-debug-var $u';
    $e->undefinedMethod6052();  // warns
}

// A method of a class implementing an interface with `@mixin` is not checked against the `@mixin` methods
class X6052 { public function foo(): string { return ''; } }
/** @mixin X6052 */
interface I6052 {}
class P6052 { public function foo(): int { return 1; } }
class C6052 extends P6052 implements I6052 {
    public function foo(): int { return 2; }  // no PhanParamSignaturePHPDocMismatchReturnType
}
class D6052 implements I6052 {
    public function foo(): int { return 2; }
}
