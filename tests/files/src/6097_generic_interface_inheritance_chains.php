<?php
namespace NS6097;

class Model {}
final class Album extends Model {}
final class Song extends Model {}

/** @template T of Model */
interface Contract {
    /** @return T|null */
    public function find(): ?Model;
}

// interface -> abstract class -> abstract class (template renamed) -> concrete class
/**
 * @template T of Model
 * @implements Contract<T>
 */
abstract class Base implements Contract {
    public function find(): ?Model { return null; }
}
/**
 * @template TEntity of Model
 * @extends Base<TEntity>
 */
abstract class Middle extends Base {}
/** @extends Middle<Album> */
final class AlbumRepository extends Middle {}

// interface extending a generic interface -> abstract class -> concrete class
/**
 * @template TModel of Model
 * @extends Contract<TModel>
 */
interface SubContract extends Contract {}
/**
 * @template TE of Model
 * @implements SubContract<TE>
 */
abstract class SubBase implements SubContract {
    /** @inheritDoc */
    public function find(): ?Model { return null; }
}
/** @extends SubBase<Song> */
final class SongRepository extends SubBase {}

// implemented by a method of a trait used by the abstract class
trait FindsNothing {
    public function find(): ?Model { return null; }
}
/**
 * @template T of Model
 * @implements Contract<T>
 */
abstract class TraitBase implements Contract {
    use FindsNothing;
}
/** @extends TraitBase<Album> */
final class TraitRepository extends TraitBase {}

// partially bound and reordered template types
/**
 * @template K
 * @template V of Model
 */
interface Pair {
    /** @return array<K, V> */
    public function pairs(): array;
    /** @return V */
    public function second(): Model;
}
/**
 * @template T of Model
 * @implements Pair<int, T>
 */
abstract class IntPair implements Pair {
    public function pairs(): array { return []; }
    public function second(): Model { throw new \RuntimeException(); }
}
/** @extends IntPair<Song> */
final class SongPair extends IntPair {}
/**
 * @template A of Model
 * @template B
 * @implements Pair<B, A>
 */
abstract class Swapped implements Pair {
    public function pairs(): array { return []; }
    public function second(): Model { throw new \RuntimeException(); }
    public function inside(): void {
        $x = $this->pairs();
        '@phan-debug-var $x';
    }
}
/** @extends Swapped<Album, string> */
final class AlbumSwapped extends Swapped {}

function takeSong(Song $s): void {}

function test(AlbumRepository $a, SongRepository $s, TraitRepository $t, SongPair $p, AlbumSwapped $w): void {
    $x = $a->find();
    '@phan-debug-var $x';
    $y = $s->find();
    '@phan-debug-var $y';
    $z = $t->find();
    '@phan-debug-var $z';
    $p1 = $p->pairs();
    '@phan-debug-var $p1';
    $w1 = $w->pairs();
    '@phan-debug-var $w1';
    takeSong($p->second());
    takeSong($w->second());  // should warn
    if ($x) {
        takeSong($x);  // should warn
    }
}

// An interface of the subclass narrows the phpdoc type that the parent class inherited:
// the subclass gets the narrower type, and the inherited type of the parent is not a signature mismatch.
interface Item {}
interface CoreItem extends Item {}
interface BaseOrderInterface {
    /** @return \ArrayObject<int, Item> */
    public function getItems(): \ArrayObject;
}
interface CoreOrderInterface extends BaseOrderInterface {
    /** @return \ArrayObject<int, CoreItem> */
    public function getItems(): \ArrayObject;
}
class BaseOrder implements BaseOrderInterface {
    public function getItems(): \ArrayObject { return new \ArrayObject(); }
}
class CoreOrder extends BaseOrder implements CoreOrderInterface {}
function testNarrowedBySubclassInterface(CoreOrder $o): void {
    $items = $o->getItems();
    '@phan-debug-var $items';
}
