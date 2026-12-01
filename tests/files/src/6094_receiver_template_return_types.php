<?php
// The return types of methods called on generic objects, for several kinds of receivers
// (each type of a union is the object for its own result; `static` and `$this` keep the template arguments of the object).
namespace NS6094;

'@phan-file-suppress PhanUnusedVariable, PhanGenericConstructorTypes';
interface I {}
class NA {} class NB {} class NE {}
/** @template T */
class Box {}


/** @template T */
class C {
    /** @return static */
    public function mStatic() { return $this; }
    /** @return Box<static>|self */
    public function mBoxStaticSelf() { return $this; }
    /** @return Box<static>|T */
    public function mBoxStaticT() { throw new \Exception(); }
    /**
     * @template U
     * @param U $x
     * @return Box<static>|U
     */
    public function mBoxStaticU($x) { return $x; }
    /** @return Box<$this> */
    public function mBoxThis() { return new Box(); }
    /** @return ($x is null ? static : self) */
    public function mCondParam(?int $x) { return $this; }
    /** @return (T is 'a' ? NA : NB) */
    public function mCondClass() { return new NA(); }
    /**
     * @template U
     * @param U $x
     * @return (U is null ? static : self)
     */
    public function mCondMethodStatic($x) { return $this; }
    /**
     * @template T
     * @param T $x
     * @return (T is 'a' ? NA : NB)
     */
    public function mCondShadow($x) { return new NA(); }
    /** @return (T is 'a' ? NA : (T is 'b' ? NB : NE)) */
    public function mNested() { return new NA(); }
}

/** @template T = 'a' */
class CD {
    /** @return static */
    public function mStatic() { return $this; }
    /** @return Box<static>|self */
    public function mBoxStaticSelf() { return $this; }
    /** @return Box<static>|T */
    public function mBoxStaticT() { throw new \Exception(); }
    /**
     * @template U
     * @param U $x
     * @return Box<static>|U
     */
    public function mBoxStaticU($x) { return $x; }
    /** @return Box<$this> */
    public function mBoxThis() { return new Box(); }
    /** @return ($x is null ? static : self) */
    public function mCondParam(?int $x) { return $this; }
    /** @return (T is 'a' ? NA : NB) */
    public function mCondClass() { return new NA(); }
    /**
     * @template U
     * @param U $x
     * @return (U is null ? static : self)
     */
    public function mCondMethodStatic($x) { return $this; }
    /**
     * @template T
     * @param T $x
     * @return (T is 'a' ? NA : NB)
     */
    public function mCondShadow($x) { return new NA(); }
    /** @return (T is 'a' ? NA : (T is 'b' ? NB : NE)) */
    public function mNested() { return new NA(); }
}

/** @template T */
class D {
    /** @return static */
    public function mStatic() { return $this; }
    /** @return Box<static>|self */
    public function mBoxStaticSelf() { return $this; }
    /** @return Box<static>|T */
    public function mBoxStaticT() { throw new \Exception(); }
    /**
     * @template U
     * @param U $x
     * @return Box<static>|U
     */
    public function mBoxStaticU($x) { return $x; }
    /** @return Box<$this> */
    public function mBoxThis() { return new Box(); }
    /** @return ($x is null ? static : self) */
    public function mCondParam(?int $x) { return $this; }
    /** @return (T is 'a' ? NA : NB) */
    public function mCondClass() { return new NA(); }
    /**
     * @template U
     * @param U $x
     * @return (U is null ? static : self)
     */
    public function mCondMethodStatic($x) { return $this; }
    /**
     * @template T
     * @param T $x
     * @return (T is 'a' ? NA : NB)
     */
    public function mCondShadow($x) { return new NA(); }
    /** @return (T is 'a' ? NA : (T is 'b' ? NB : NE)) */
    public function mNested() { return new NA(); }
}

/** @extends C<'b'> */
class S extends C {}

/** @param C<'a'> $r */
function t_inst($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

/** @param C<'a'>|C<'b'> $r */
function t_two($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

/** @param CD<'b'>|CD $r */
function t_instBareDefault($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

/** @param D<'b'>|C<'a'> $r */
function t_unrelatedRev($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

/** @param D<'b'>|(C<'a'>&I) $r */
function t_interRev($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

/** @param S $r */
function t_sub($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

/** @param ?C<'a'> $r */
function t_nullable($r, ?int $maybe): void {
    $mStatic_0 = $r->mStatic(); '@phan-debug-var $mStatic_0';
    $mBoxStaticSelf_0 = $r->mBoxStaticSelf(); '@phan-debug-var $mBoxStaticSelf_0';
    $mBoxStaticT_0 = $r->mBoxStaticT(); '@phan-debug-var $mBoxStaticT_0';
    $mBoxStaticU_0 = $r->mBoxStaticU($r); '@phan-debug-var $mBoxStaticU_0';
    $mBoxThis_0 = $r->mBoxThis(); '@phan-debug-var $mBoxThis_0';
    $mCondParam_0 = $r->mCondParam(null); '@phan-debug-var $mCondParam_0';
    $mCondParam_1 = $r->mCondParam(1); '@phan-debug-var $mCondParam_1';
    $mCondParam_2 = $r->mCondParam($maybe); '@phan-debug-var $mCondParam_2';
    $mCondClass_0 = $r->mCondClass(); '@phan-debug-var $mCondClass_0';
    $mCondMethodStatic_0 = $r->mCondMethodStatic(null); '@phan-debug-var $mCondMethodStatic_0';
    $mCondMethodStatic_1 = $r->mCondMethodStatic(1); '@phan-debug-var $mCondMethodStatic_1';
    $mCondShadow_0 = $r->mCondShadow('a'); '@phan-debug-var $mCondShadow_0';
    $mCondShadow_1 = $r->mCondShadow('b'); '@phan-debug-var $mCondShadow_1';
    $mNested_0 = $r->mNested(); '@phan-debug-var $mNested_0';
}

// The cases of review round 3
interface Marker {}
/** @template T */
final class A2 { public function get(): bool { return true; } }
/** @template T */
final class B2 { /** @return T */ public function get() { throw new \Exception(); } }
/** @param B2<string>|(A2<int>&Marker) $u */
function intersectionMember($u): void { $g = $u->get(); '@phan-debug-var $g'; }

/** @template T */
class Generic2 {
    /**
     * @template TArg
     * @param TArg $x
     * @return (TArg is null ? static : self)
     */
    public function m($x): self { return $this; }
}
/** @param Generic2<int> $g */
function methodTemplateSubject(Generic2 $g): void { $r = $g->m(null); '@phan-debug-var $r'; $s = $g->m(1); '@phan-debug-var $s'; }

/** @template T of 'array'|'scalar' = 'array' */
class Tree2 {
    /** @return (T is 'array' ? NA : NB) */
    public function root(): object { return new NA(); }
}
/** @param Tree2<'scalar'>|Tree2 $t */
function bareMember($t): void { $n = $t->root(); '@phan-debug-var $n'; }

class C2 {
    /**
     * @template T
     * @param T $x
     * @return Box<static>|T
     */
    public function m($x) { return $x; }
}
function argumentGivesTheClass(C2 $c): void { $r = $c->m($c); '@phan-debug-var $r'; }

/** @param Tree2<'scalar'>|(Tree2&Marker) $t */
function bareMemberInIntersection($t): void { $n = $t->root(); '@phan-debug-var $n'; }
/** @param (Tree2&Marker)|Tree2<'scalar'> $t */
function bareMemberInIntersectionFirst($t): void { $n = $t->root(); '@phan-debug-var $n'; }

/**
 * @template T
 * @param T $x
 * @return (T is null ? null : T)
 */
function identityOrNull($x) { return $x; }
function unknownSubject($unknown, ?int $maybe, int $i): void {
    // Nothing is known about the argument: the result is unknown, not null
    $a = identityOrNull($unknown); '@phan-debug-var $a';
    $b = identityOrNull($maybe); '@phan-debug-var $b';
    $c = identityOrNull($i); '@phan-debug-var $c';
    $d = identityOrNull(null); '@phan-debug-var $d';
}
