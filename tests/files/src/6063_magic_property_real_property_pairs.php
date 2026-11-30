<?php

namespace NS6063;

// The restrictions of the real property apply where a subclass annotation for it is waived.
class P1 { public function __construct(protected readonly int $id) {} }
/** @property-read int $id */
class C1 extends P1 {
    public function set(): void { $this->id = 5; }  // still reported: readonly
}

// An inherited magic property gets the template types of the parent.
/**
 * @template T
 * @property-read T $value
 */
class P2 { public function __get(string $n): mixed { return null; } }
/** @extends P2<int> */
class C2 extends P2 { protected $value; }
function t2(C2 $c): string { return $c->value; }

// A subclass that declares the property again keeps the magic property of the parent.
/** @property-read string $name */
class P3 { protected string $name = ''; public function __get(string $n): mixed { return $this->$n; } }
class C3 extends P3 { protected string $name = 'x'; }
function t3(C3 $c): int {
    $c->name = 'y';  // still reported
    return $c->name;
}

// The magic property of a parent is used for a subclass, without the type of the real property.
/** @property string $typed */
class P4 { private int $typed = 0; public function __get(string $n): mixed { return (string)$this->$n; } public function __set(string $n, mixed $v): void {} }
class C4 extends P4 {}
function t4(C4 $d, P4 $p): array { return [$d->typed, $p->typed]; }
function t4b(C4 $d): int { return $d->typed; }

// @mixin uses the magic property for an inaccessible real property.
/** @property-read int $count */
class M5 { private int $count = 0; public function __get(string $n): mixed { return $this->$n; } }
/**
 * @mixin M5
 * @phan-forbid-undeclared-magic-properties
 */
class W5 { public function __get(string $n): mixed { return null; } }
function t5(W5 $w): string { return $w->count; }

/**
 * @property-read int $counter
 * @property-read ?array $list
 * @property-read Undeclared6063 $bad
 * @phan-forbid-undeclared-magic-properties
 */
class C6 {
    private int $counter = 0;
    /** @var ?array */
    private $list = null;
    private int $bad = 0;
    public function f(): void {
        $this->list[] = 1;
        if ($this->counter >= 0) {
            $this->counter++;
        }
        $self = $this;
        echo $self?->counter;
    }
    public function __get(string $n): mixed { return $this->$n; }
    public function __isset(string $n): bool { return true; }
    public function __unset(string $n): void { }
}
function t6(C6 $c, ?C6 $n): void {
    if (isset($c->counter)) {
        echo intdiv($c->counter, 1);
    }
    echo strlen($n?->counter);
    $c->list[] = 2;      // reported
    unset($c->counter);  // goes through __unset()
    echo $c->nope;       // reported
}

/** @property-read string $id */
interface HasId {}
class Impl implements HasId {
    private string $id = 'x';
    public function s(): void { $this->id = 'y'; }
    public function __get(string $n): mixed { return $this->$n; }
}
function t7(Impl $i): int {
    $i->id = 'z';  // reported
    return $i->id;
}

/**
 * @template T
 * @property-read T $val
 */
trait TT {
    /** @var T */
    protected $val;
    /** @param T $v */
    public function setVal($v): void { $this->val = $v; }
}
class UsesT {
    /** @use TT<int> */
    use TT;
    public function __get(string $n): mixed { return $this->$n; }
}
function t8(UsesT $u): string { return $u->val; }
