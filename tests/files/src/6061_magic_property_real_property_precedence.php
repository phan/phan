<?php

namespace NS6061;

/**
 * @property-read int $counter
 * @property-read string $name
 * @property-write int $write_only
 * @property string $typed
 * @property-read int $magic_only
 * @property-read int $public_prop
 * @property-read int $promoted
 */
class C {
    private int $counter = 0;
    protected string $name = 'x';
    private int $write_only = 0;
    private int $typed = 1;
    public int $public_prop = 1;

    public function __construct(private int $promoted = 0) {}

    public function update(): void {
        // The real properties are accessible here: they are written and read with their real types.
        $this->counter++;
        $this->name = 'y';
        $this->write_only = 2;
        echo $this->write_only;
        $this->typed = 5;
        $this->promoted = 3;
        $this->magic_only = 2;  // still reported: there is no real property
    }

    public function realType(): string {
        return $this->typed;  // the real type int is used
    }

    public function __get(string $name): mixed { return $this->$name; }
    public function __set(string $name, mixed $value): void { }
}

class D extends C {
    public function update2(): void {
        $this->name = 'z';      // the real protected property is accessible
        $this->counter = 3;     // still reported: the real property is private to C
        $this->magic_only = 4;  // still reported
    }
}

function outside(C $c): bool {
    // Outside of the class, the magic properties apply.
    $c->counter = 2;
    $c->name = 'q';
    $c->write_only = 3;
    echo $c->write_only;
    $c->typed = 'x';
    $c->typed = 5;
    $c->public_prop = 3;  // the magic property still takes precedence over a public property
    $c->promoted = 4;
    $c->magic_only = 3;
    echo intdiv($c->counter, 2);
    return $c->counter;
}

/**
 * @template T
 * @property-read T $value
 */
class Box {
    /** @var T */
    private $value;
    /** @param T $value */
    public function set($value): void { $this->value = $value; }
    public function __get(string $name): mixed { return $this->$name; }
}

/** @extends Box<int> */
class IntBox extends Box {}

function templated(IntBox $box): string {
    return $box->value;
}

/** @property-read int $declared_in_parent_doc */
abstract class ParentWithDoc {
    public function __get(string $name): mixed { return null; }
}

class ChildWithReal extends ParentWithDoc {
    protected int $declared_in_parent_doc = 0;
    public function inc(): void { $this->declared_in_parent_doc++; }
}

function childOutside(ChildWithReal $c): int {
    $c->declared_in_parent_doc = 1;  // reported: the real property is protected
    return $c->declared_in_parent_doc;
}

class Base {
    /** @var object */
    protected $item;
    public function __construct(object $item) { $this->item = $item; }
}

/**
 * A magic property that a subclass declares for an inherited property (here, to narrow its type) still replaces it.
 * @property \ArrayObject $item
 */
class Narrowed extends Base {
    public function count(): string {
        return $this->item->count();  // \ArrayObject::count() returns int
    }
}

class Model {
    /** @var object */
    protected $db;
}

/**
 * A subclass documents an inherited protected property with a narrower type for read access through __get()
 * @property-read \ArrayObject $db
 */
class NarrowedModel extends Model {
    public function connect(): void {
        $this->db = new \ArrayObject();  // the real property is accessible: not read-only here
    }
    public function size(): string {
        return $this->db->count();  // the narrowed type is used
    }
    public function __get(string $name): mixed { return $this->$name; }
}

class NarrowedModelChild extends NarrowedModel {
    public function reconnect(): void {
        $this->db = new \ArrayObject();
    }
}

function narrowedOutside(NarrowedModel $m): void {
    $m->db = new \ArrayObject();  // still reported
}
