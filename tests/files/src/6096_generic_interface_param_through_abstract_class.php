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
