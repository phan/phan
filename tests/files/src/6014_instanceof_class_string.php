<?php

// $x instanceof $class, where $class is a class-string<T>: $x is a T (and what it was, for a template type).
// The template type of class-string<T> of a property that a class inherits is the one that the class gives.

namespace NS6014;
interface Stub {}
class Real { public function hello(): string { return 'x'; } }
final class Factory {
    /** @return Stub */
    private function make(string $type): object { return new $type(); }
    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T&Stub
     */
    public function create(string $type): object {
        $stub = $this->make($type);
        assert($stub instanceof $type);
        '@phan-debug-var $stub';
        return $stub;
    }
    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    public function plain(string $type, object $o): object {
        if ($o instanceof $type) {
            '@phan-debug-var $o';
            return $o;
        }
        throw new \Exception();
    }
    /** @param class-string<Real> $type */
    public function concrete(string $type, object $o): string {
        if ($o instanceof $type) {
            '@phan-debug-var $o';
            return $o->hello();
        }
        return '';
    }
}
/** @template T of object */
abstract class Builder {
    /** @var class-string<T> */
    protected string $type;
    /** @var ?T */
    protected $last = null;
    /** @param class-string<T> $type */
    public function __construct(string $type) { $this->type = $type; }
}
class Other {}
/**
 * @template M of object
 * @template-extends Builder<M>
 */
final class MockBuilder extends Builder {
    public function probe(): void {
        $t = $this->type; $l = $this->last;
        '@phan-debug-var $t, $l';
    }
}
/** @template-extends Builder<Other> */
final class RealBuilder extends Builder {
    public function probe(): void {
        $t = $this->type; $l = $this->last;
        '@phan-debug-var $t, $l';
    }
}
// Not narrowed: a string that is not a class-string with a class.
function plainString(string $class, object $o): void {
    if ($o instanceof $class) {
        '@phan-debug-var $o';
    }
}
// Still reported: a value that cannot be an object.
function notAnObject(string $class, int $i): bool {
    return $i instanceof $class;
}

// An intersection type keeps its parts, and the real type is an object that is not null.
interface Extra {}
/**
 * @template T of object
 * @param Stub&Extra $x
 * @param ?Stub $y
 * @param Stub|string $z
 * @param class-string<T> $type
 */
function narrow($x, ?Stub $y, Stub|string $z, string $type): void {
    if ($x instanceof $type) { '@phan-debug-var $x'; }
    if ($y instanceof $type) { '@phan-debug-var $y'; }
    if ($z instanceof $type) { '@phan-debug-var $z'; }
}

// Another template type is kept as well.
/**
 * @template U of Stub
 * @template T of Extra
 * @param U $x
 * @param class-string<T> $class
 * @return U
 */
function bothTemplates($x, string $class) {
    if ($x instanceof $class) { '@phan-debug-var $x'; return $x; }
    return $x;
}

// One of two template types: as for a string, what $x was is not combined with them.
/**
 * @template T of Extra
 * @template U of Extra
 * @param class-string<T>|class-string<U> $class
 */
function oneOfTwo(Stub $x, string $class): Stub {
    if ($x instanceof $class) { '@phan-debug-var $x'; return $x; }
    return $x;
}
