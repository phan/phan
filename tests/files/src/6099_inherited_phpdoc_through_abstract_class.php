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

// A conditional return type that an untyped parent method inherits from its interface reaches the subclass as well.
class Album6099 {}
class Song6099 {}
interface Getter6099 {
    /** @return ($flag is true ? Album6099 : Song6099) */
    public function get(bool $flag);
}
abstract class BaseGetter6099 implements Getter6099 {
    public function get(bool $flag) { return $flag ? new Album6099() : new Song6099(); }
}
class ChildGetter6099 extends BaseGetter6099 {}
function conditional6099(ChildGetter6099 $c, bool $unknown): Album6099 {
    $a = $c->get(true);
    '@phan-debug-var $a';
    $b = $c->get($unknown);
    '@phan-debug-var $b';
    if ($unknown) {
        return $c->get(false);  // should warn
    }
    return $c->get(true);
}
