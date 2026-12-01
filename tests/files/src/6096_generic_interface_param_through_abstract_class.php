<?php
namespace NS6096;

class Model {}
final class Album extends Model {}
final class Song extends Model {}

/** @template T of Model */
interface Contract {
    /** @param T $entity */
    public function save(Model $entity): void;
    /** @param T $entity */
    public function saveUntyped($entity): void;
    /** @param T $entity */
    public function saveWithoutInheritDoc(Model $entity): void;
    /** @param T ...$entities */
    public function saveAll(Model ...$entities): void;
}

/**
 * @template T of Model
 * @implements Contract<T>
 */
abstract class Repository implements Contract {
    /** @inheritDoc */
    public function save(Model $entity): void {}
    public function saveUntyped($entity): void {}
    // A real parameter type without (at)inheritDoc does not inherit the phpdoc type
    public function saveWithoutInheritDoc(Model $entity): void {}
    /** @inheritDoc */
    public function saveAll(Model ...$entities): void {}
}

/** @extends Repository<Album> */
final class AlbumRepository extends Repository {}

function test(AlbumRepository $r): void {
    $r->save(new Album());
    $r->save(new Song());  // should warn
    $r->saveUntyped(new Album());
    $r->saveUntyped(new Song());  // should warn
    $r->saveWithoutInheritDoc(new Song());
    $r->saveAll(new Album(), new Album());
    $r->saveAll(new Album(), new Song());  // should warn
}

// A subclass without template arguments accepts any model (the bound of the template type)
class PlainRepository extends Repository {}
/**
 * @template TEntity of Model
 * @extends Repository<TEntity>
 */
abstract class MiddleRepository extends Repository {}
class PlainMiddleRepository extends MiddleRepository {}

function testUnbound(PlainRepository $p, PlainMiddleRepository $m): void {
    $p->save(new Song());
    $p->save(new Album());
    $p->saveUntyped(new Song());
    $p->saveUntyped('not a model');  // should warn
    $p->saveAll(new Song(), new Album());
    $m->save(new Song());
    $m->saveUntyped(new Song());
}

// A parameter that accepts null keeps accepting it when its (at)param type is inherited through the parent.
class NModel6096 {}
class NAlbum6096 extends NModel6096 {}
class NSong6096 extends NModel6096 {}
/** @template T of NModel6096 */
interface NContract6096 {
    /** @param T|null $m */
    public function keep(?NModel6096 $m = null): void;
    /** @param T $m */
    public function opt(NModel6096 $m = null): void;
}
/**
 * @template T of NModel6096
 * @implements NContract6096<T>
 */
abstract class NRepo6096 implements NContract6096 {
    /** @inheritDoc */
    public function keep(?NModel6096 $m = null): void {}
    /** @inheritDoc */
    public function opt(NModel6096 $m = null): void {}
}
/** @extends NRepo6096<NAlbum6096> */
class NAlbumRepo6096 extends NRepo6096 {}
function nullable_6096(NAlbumRepo6096 $a): void {
    $a->keep(null);
    $a->keep();
    $a->opt(null);
    $a->opt();
    $a->opt(new NAlbum6096());
    $a->opt(new NSong6096());  // should warn
    $a->keep(new NSong6096());  // should warn
}
