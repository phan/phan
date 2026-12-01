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
