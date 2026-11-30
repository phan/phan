<?php

namespace NS6064;

class B1 {
    protected int $n { get => 1; }
    protected int $s { set => $value; }
}

/**
 * A subclass annotation does not make the inherited get-only virtual property writable.
 * @property-read int $n
 * @property-read int $s
 */
final class C1 extends B1 {
    public function set(): void {
        $this->n = 2;  // reported, as for D1
        $this->s = 3;  // the set hook is used
    }
}

final class D1 extends B1 {
    public function set(): void {
        $this->n = 2;  // reported
    }
}

/** @property int $p */
class E1 {
    private int $p { get => 1; }
    public function __get(string $name): mixed { return 1; }
    public function __set(string $name, mixed $value): void {}
}

function outside(E1 $e): void {
    $e->p = 2;  // through __set()
}

class B2 {
    public int $n { get => 1; }
}
/**
 * The annotation hides a redeclaration with a set hook: a write through B2 may succeed.
 * @property int $n
 */
class C2 extends B2 {
    public int $n { get => 2; set { } }
}
function writeThroughBase(B2 $b): void {
    $b->n = 2;
}
