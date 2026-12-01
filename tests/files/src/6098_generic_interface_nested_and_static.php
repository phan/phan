<?php
namespace NS6098;

class Model {}
final class Album extends Model {}
final class Song extends Model {}

/** @template T of Model */
interface Contract {
    /** @return list<T> */
    public function all(): array;
    /** @return \ArrayObject<int, T> */
    public function collection(): \ArrayObject;
    /** @return class-string<T> */
    public function modelClass(): string;
    /** @param \Closure(T):void $callback */
    public function each(\Closure $callback): void;
    /** @return T */
    public static function make(): Model;
    /** @return T */
    public function first(): Model;
}

/**
 * @template T of Model
 * @implements Contract<T>
 */
abstract class Repository implements Contract {
    public function all(): array { return []; }
    public function collection(): \ArrayObject { return new \ArrayObject(); }
    public function modelClass(): string { return Model::class; }
    /** @inheritDoc */
    public function each(\Closure $callback): void {}
    public static function make(): Model { throw new \RuntimeException(); }
    public function first(): Model { throw new \RuntimeException(); }
}

/** @extends Repository<Album> */
final class AlbumRepository extends Repository {}

/** @extends Repository<Album> */
final class OverridingRepository extends Repository {
    /** @return Song */
    public function first(): Model { return new Song(); }
}

function test(AlbumRepository $r, OverridingRepository $o): void {
    $all = $r->all();
    '@phan-debug-var $all';
    $collection = $r->collection();
    '@phan-debug-var $collection';
    $class = $r->modelClass();
    '@phan-debug-var $class';
    $r->each(function (Album $a): void {});
    $r->each(function (Song $s): void {});  // should warn
    $made = AlbumRepository::make();
    '@phan-debug-var $made';
    $first = $o->first();
    '@phan-debug-var $first';
}

// A parameter that the copy gets as `callable` is checked as a callable
/** @template T */
interface Runner {
    /** @param T $callback */
    public function run($callback): void;
}
/**
 * @template T
 * @implements Runner<T>
 */
abstract class BaseRunner implements Runner {
    /** @inheritDoc */
    public function run($callback): void {}
}
/** @extends BaseRunner<callable> */
class CallableRunner extends BaseRunner {}
class SubCallableRunner extends CallableRunner {}
/** @extends BaseRunner<string> */
class StringRunner extends BaseRunner {}

function testRunner(CallableRunner $r, SubCallableRunner $s, StringRunner $t): void {
    $r->run('no_such_function_6098');  // should warn
    $r->run('strlen');
    $s->run('no_such_function_6098');  // should warn
    $t->run('no_such_function_6098');  // a string, not a callable
}

// Template types that the interface method declares itself are not the template types of the class,
// also when they have the same name
interface Ident {
    /**
     * @template T
     * @param T $x
     * @return T
     */
    public function id($x): mixed;
    /**
     * @template TItem
     * @param TItem $x
     * @return list<TItem>
     */
    public function wrap($x): array;
}
/**
 * @template T
 */
abstract class IdBase implements Ident {
    /** @inheritDoc */
    public function id($x): mixed { return $x; }
    /** @inheritDoc */
    public function wrap($x): array { return [$x]; }
}
/** @extends IdBase<int> */
class IdChild extends IdBase {}
abstract class IdNoTemplates implements Ident {
    /** @inheritDoc */
    public function id($x): mixed { return $x; }
    /** @inheritDoc */
    public function wrap($x): array { return [$x]; }
}
class IdNoTemplatesChild extends IdNoTemplates {}

function testMethodTemplates(IdChild $c, IdNoTemplatesChild $n): void {
    $r1 = $c->id('text');
    '@phan-debug-var $r1';
    $r2 = $c->wrap('text');
    '@phan-debug-var $r2';
    $r3 = $n->id('text');
    '@phan-debug-var $r3';
}

// A conditional return type inherited through an untyped method keeps working when an intermediate class renames the template type.
class CondAlbum6098 {}
/** @template T */
interface CondFinder6098 {
    /** @return ($flag is true ? T : null) */
    public function find(bool $flag);
}
/**
 * @template T
 * @implements CondFinder6098<T>
 */
abstract class CondBase6098 implements CondFinder6098 {
    public function find(bool $flag) { return null; }
}
/**
 * @template U
 * @extends CondBase6098<U>
 */
abstract class CondMiddle6098 extends CondBase6098 {}
/** @extends CondMiddle6098<CondAlbum6098> */
class CondChild6098 extends CondMiddle6098 {}
function cond_renamed_6098(CondChild6098 $c): int {
    $x = $c->find(true);
    '@phan-debug-var $x';
    $n = $c->find(false);
    '@phan-debug-var $n';
    return $c->find(true);  // should warn
}
