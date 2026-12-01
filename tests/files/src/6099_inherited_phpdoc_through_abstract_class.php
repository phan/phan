<?php
namespace NS6099;

// The same without template types: the copies of the methods of the abstract class
// get the phpdoc types that the abstract class inherits from the interface.
class Model {}
final class Album extends Model {}
final class Song extends Model {}

interface Contract {
    /** @return Album|null */
    public function find(): ?Model;
    /** @param Album $entity */
    public function save(Model $entity): void;
}
abstract class Repository implements Contract {
    public function find(): ?Model { return null; }
    /** @inheritDoc */
    public function save(Model $entity): void {}
}
abstract class Middle extends Repository {}
final class AlbumRepository extends Middle {}

function takeSong(Song $s): void {}

function test(AlbumRepository $r): void {
    $x = $r->find();
    '@phan-debug-var $x';
    if ($x) {
        takeSong($x);  // should warn
    }
    $r->save(new Album());
    $r->save(new Song());  // should warn
}
