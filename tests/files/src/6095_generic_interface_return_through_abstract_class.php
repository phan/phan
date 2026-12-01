<?php
namespace NS6095;

class Model {}
final class Album extends Model {}
final class Song extends Model {}

/** @template T of Model */
interface Contract {
    /** @return T|null */
    public function viaInheritDoc(array $p): ?Model;
    /** @return T|null */
    public function viaNoDoc(array $p): ?Model;
    /** @return T|null */
    public function viaParamDoc(array $p): ?Model;
    /** @return T */
    public function getOne(int $id): Model;
}

/**
 * @template T of Model
 * @implements Contract<T>
 */
abstract class Repository implements Contract {
    /** @inheritDoc */
    public function viaInheritDoc(array $p): ?Model { return null; }
    public function viaNoDoc(array $p): ?Model { return null; }
    /** @param array<string,mixed> $p */
    public function viaParamDoc(array $p): ?Model { return null; }
    public function getOne(int $id): Model { throw new \RuntimeException(); }

    public function inside(): void {
        $x = $this->viaInheritDoc([]);
        '@phan-debug-var $x';
    }
}

/** @extends Repository<Album> */
final class AlbumRepository extends Repository {
    public function inConcrete(): Album {
        $x = $this->viaNoDoc([]);
        '@phan-debug-var $x';
        return $this->getOne(1);
    }
    public function wrong(): Song {
        return $this->getOne(1);
    }
}

function takeAlbum(Album $a): void {}
function takeSong(Song $s): void {}

function outside(AlbumRepository $r): void {
    $a = $r->viaInheritDoc([]);
    '@phan-debug-var $a';
    $b = $r->viaNoDoc([]);
    '@phan-debug-var $b';
    $c = $r->viaParamDoc([]);
    '@phan-debug-var $c';
    if ($a && $b && $c) {
        takeAlbum($a);
        takeAlbum($b);
        takeAlbum($c);
        takeSong($a);  // should warn
    }
    takeAlbum($r->getOne(1));
    takeSong($r->getOne(1));  // should warn
}

// A subclass without template arguments for the template type (PhanGenericMissingParameters):
// the template type is its bound, never less precise than the declared type.
class PlainRepository extends Repository {}
/**
 * @template TEntity of Model
 * @extends Repository<TEntity>
 */
abstract class MiddleRepository extends Repository {}
class PlainMiddleRepository extends MiddleRepository {}
/**
 * @template T of Model = Album
 * @implements Contract<T>
 */
abstract class DefaultRepository implements Contract {
    public function viaInheritDoc(array $p): ?Model { return null; }
    public function viaNoDoc(array $p): ?Model { return null; }
    public function viaParamDoc(array $p): ?Model { return null; }
    public function getOne(int $id): Model { throw new \RuntimeException(); }
}
class PlainDefaultRepository extends DefaultRepository {}
/**
 * @template K
 * @template V of Model
 */
interface Pair {
    /** @return array<K, V> */
    public function pairs(): array;
    /** @return V|null */
    public function second(): ?Model;
}
/**
 * @template A
 * @template B of Model
 * @implements Pair<A, B>
 */
abstract class PairBase implements Pair {
    public function pairs(): array { return []; }
    public function second(): ?Model { return null; }
}
/** @extends PairBase<string> */
class HalfPair extends PairBase {}
/**
 * @template T
 */
interface Unbounded {
    /** @return T|null */
    public function get(): mixed;
}
/**
 * @template T
 * @implements Unbounded<T>
 */
abstract class UnboundedBase implements Unbounded {
    public function get(): mixed { return null; }
}
class PlainUnbounded extends UnboundedBase {}

function unbound(PlainRepository $p, PlainMiddleRepository $m, PlainDefaultRepository $d, HalfPair $h, PlainUnbounded $u): void {
    $a = $p->viaNoDoc([]);
    '@phan-debug-var $a';
    $b = $m->viaInheritDoc([]);
    '@phan-debug-var $b';
    $c = $d->viaNoDoc([]);
    '@phan-debug-var $c';
    $e = $h->pairs();
    '@phan-debug-var $e';
    $f = $h->second();
    '@phan-debug-var $f';
    $g = $u->get();
    '@phan-debug-var $g';
    takeSong($p->getOne(1));  // should warn (a Model)
}

// The method of the abstract class has no return type of its own: the copies use its (inherited) return type
/** @template T of Model */
interface UntypedContract {
    /** @return T|null */
    public function find(int $id);
}
/**
 * @template T of Model
 * @implements UntypedContract<T>
 */
abstract class UntypedRepository implements UntypedContract {
    public function find(int $id) { return null; }
}
class PlainUntypedRepository extends UntypedRepository {}
/** @extends UntypedRepository<Album> */
class AlbumUntypedRepository extends UntypedRepository {}
/**
 * @template TEntity of Model
 * @extends UntypedRepository<TEntity>
 */
abstract class MiddleUntypedRepository extends UntypedRepository {}
class PlainMiddleUntypedRepository extends MiddleUntypedRepository {}
class PlainPlainUntypedRepository extends PlainUntypedRepository {}
/**
 * @template T of Model = Album
 * @implements UntypedContract<T>
 */
abstract class DefaultUntypedRepository implements UntypedContract {
    public function find(int $id) { return null; }
}
class PlainDefaultUntypedRepository extends DefaultUntypedRepository {}
/** @template T */
interface UnboundedUntyped {
    /** @return T|null */
    public function find(int $id);
}
/**
 * @template T
 * @implements UnboundedUntyped<T>
 */
abstract class UnboundedUntypedBase implements UnboundedUntyped {
    public function find(int $id) { return null; }
}
class PlainUnboundedUntyped extends UnboundedUntypedBase {}

function untypedParent(
    PlainUntypedRepository $p,
    AlbumUntypedRepository $a,
    PlainMiddleUntypedRepository $m,
    PlainPlainUntypedRepository $pp,
    PlainDefaultUntypedRepository $d,
    PlainUnboundedUntyped $u
): void {
    $x1 = $p->find(1);
    '@phan-debug-var $x1';
    $x2 = $a->find(1);
    '@phan-debug-var $x2';
    $x3 = $m->find(1);
    '@phan-debug-var $x3';
    $x4 = $pp->find(1);
    '@phan-debug-var $x4';
    $x5 = $d->find(1);
    '@phan-debug-var $x5';
    $x6 = $u->find(1);
    '@phan-debug-var $x6';
}

// A class without template arguments under an intermediate class with a narrower bound gets that bound,
// for a method without a return type of its own and for one with a return type
class Song2 extends Model {}
class AlbumWithTitle extends Model { public function title(): string { return ''; } }
/**
 * @template U of AlbumWithTitle
 * @extends UntypedRepository<U>
 */
abstract class NarrowUntypedRepository extends UntypedRepository {}
class PlainNarrowUntypedRepository extends NarrowUntypedRepository {}
/**
 * @template U of AlbumWithTitle
 * @extends Repository<U>
 */
abstract class NarrowRepository extends Repository {}
class PlainNarrowRepository extends NarrowRepository {}
/**
 * @template A of AlbumWithTitle
 * @extends NarrowRepository<A>
 */
abstract class NarrowerRepository extends NarrowRepository {}
class PlainNarrowerRepository extends NarrowerRepository {}
/** @extends UntypedRepository<AlbumWithTitle> */
abstract class ConcreteUntypedRepository extends UntypedRepository {}
class PlainConcreteUntypedRepository extends ConcreteUntypedRepository {}

function narrowerIntermediate(
    PlainNarrowUntypedRepository $u,
    PlainNarrowRepository $t,
    PlainNarrowerRepository $three,
    PlainConcreteUntypedRepository $c
): void {
    $x1 = $u->find(1);
    '@phan-debug-var $x1';
    echo $x1?->title();
    $x2 = $t->viaNoDoc([]);
    '@phan-debug-var $x2';
    echo $x2?->title();
    $x3 = $three->viaInheritDoc([]);
    '@phan-debug-var $x3';
    $x4 = $c->find(1);
    '@phan-debug-var $x4';
}
