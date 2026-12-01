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
