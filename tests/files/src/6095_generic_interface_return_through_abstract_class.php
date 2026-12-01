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
