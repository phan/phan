<?php

namespace NS6093;

interface ParentI {}

/** @template TParent of ParentI|null = null */
class Def implements ParentI {
    /** @var ?Builder<static> */
    private $builder = null;
    /** @return Builder<static> */
    public function children(): Builder { return $this->builder ??= new Builder(); }
    /** @return TParent */
    public function end(): ?ParentI { return null; }
}

/** @template TParent of ParentI|null = null */
class Builder implements ParentI {
    /** @var ?Def<$this> */
    private $def = null;
    /** @return Def<$this> */
    public function node(): Def { return $this->def ??= new Def(); }
    /** @return Def<static> */
    public function staticNode(): Def { return $this->def ??= new Def(); }
    /** @return TParent */
    public function end(): ?ParentI { return null; }
}

function test(Def $root): void {
    $b = $root->children();
    '@phan-debug-var $b';
    $n = $b->node();
    '@phan-debug-var $n';
    $back = $n->end();
    '@phan-debug-var $back';
    $up = $back->end();
    '@phan-debug-var $up';
    $up->end();
    $s = $b->staticNode()->end();
    '@phan-debug-var $s';
    $top = $up->end();
    '@phan-debug-var $top';
    $top->end();  // still reported: the root has no parent
}

/** @template T */
class Box {}
class WithSelf {
    /** @return Box<static>|self */
    public function m(): Box|self { return $this; }
}
class A implements ParentI {}
class B implements ParentI {}
/** @template T */
class Gen {
    /** @return static */
    public function same(): static { return $this; }
}

/**
 * @param Builder<A>|Builder<B> $union
 * @param Gen<int>|Gen<string> $gen
 */
function testUnionReceivers(WithSelf $w, Builder $union, Gen $gen): void {
    $r = $w->m();  // the declared `self` is kept
    '@phan-debug-var $r';
    $n = $union->node();
    '@phan-debug-var $n';
    $p = $n->end()->end();
    '@phan-debug-var $p';
    $g = $gen->same();
    '@phan-debug-var $g';
    $p->end();  // still reported: A and B have no end()
    var_dump($r, $g);
}

/** @template T */
class Generic {
    /** @return ($x is null ? static : self) */
    public function m(?int $x): self { return $this; }
}
/** @template T */
class GetsT {
    /** @return T */
    public function get() { throw new \RuntimeException(); }
}
/** @template T */
class GetsBool {
    public function get(): bool { return true; }
}

/**
 * @param Generic<int> $g
 * @param GetsT<int>|GetsBool<string> $u
 * @param GetsT<int>|GetsT<string> $same
 */
function testConditionalStaticAndUnrelatedReceivers(Generic $g, $u, GetsT $same, ?int $maybe): void {
    $r = $g->m(null);  // static
    '@phan-debug-var $r';
    $s = $g->m(1);  // self
    '@phan-debug-var $s';
    $t = $g->m($maybe);  // either
    '@phan-debug-var $t';
    $v = $u->get();  // the T of GetsBool is not the T of GetsT
    '@phan-debug-var $v';
    $w = $same->get();
    '@phan-debug-var $w';
    var_dump($r, $s, $t, $v, $w);
}
