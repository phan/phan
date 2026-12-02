<?php
namespace NS6146;

function takesArray(array $a): void {}

class D {
    public array $data = [];
    public ?array $maybe = null;
}

// `$b = $a;` refers to the same object: a write through $b also changes $a->data
function alias(D $a): void {
    $a->data = ['old' => 'x'];
    $b = $a;
    $b->data = ['new' => 'y'];
    echo $a->data['new'];  // not reported: $a->data may be ['new' => 'y']
    echo $a->data['other'];  // reported: neither of the values has this key
}

function aliasNull(D $a, D $b): void {
    $a->maybe = ['x'];
    $b->maybe = null;  // $b may be the same object as $a
    takesArray($a->maybe);  // reported
}

function aliasNonNull(D $a, D $b): void {
    $a->maybe = ['x'];
    $b->maybe = ['y'];
    takesArray($a->maybe);  // not reported: either value is an array
}

function aliasReference(D $a, D $b): void {
    $a->maybe = ['x'];
    $r = &$b->maybe;  // anything may be written to $a->maybe through $r
    $r = null;
    takesArray($a->maybe);  // reported: the declared type
}

class Self6146 {
    public ?array $p = null;
    public function m(Self6146 $other): void {
        $this->p = ['x'];
        $other->p = null;  // $other may be $this
        takesArray($this->p);  // reported
    }
}

// A receiver whose class cannot be that of the written object is not changed: two unrelated classes, or a final class
final class FinalA6146 { public string $p = ''; }
final class FinalB6146 { public ?string $p = null; }
class OtherA6146 { public string $p = ''; }
class OtherB6146 { public ?string $p = null; }
interface Marker6146 {}
function disjointClasses(FinalA6146 $a, FinalB6146 $b, OtherA6146 $c, OtherB6146 $d): void {
    $a->p = 'x';
    $c->p = 'y';
    $b->p = null;
    $d->p = null;
    echo \strlen($a->p);  // not reported: $b is not $a
    echo \strlen($c->p);  // not reported: $d is not $c (no class extends both)
}
class Base6146 { public ?string $p = null; }
class Child6146 extends Base6146 {}
function relatedClasses(Base6146 $base, Child6146 $child, Marker6146 $marker): void {
    $base->p = 'x';
    $child->p = null;  // $base may be $child
    echo \strlen($base->p);  // reported
}

// Not tracked (current behaviour, a limitation): a write through another variable by a method call,
// or to a property with a name that is not known, does not change what was inferred for `$a->data`
class Replaces6146 {
    public array $data = [];
    public function replace(): void { $this->data = ['new' => 'y']; }
}
function aliasMethodCall(Replaces6146 $a): void {
    $a->data = ['old' => 'x'];
    $b = $a;
    $b->replace();
    echo $a->data['new'];  // reported, although $a->data is ['new' => 'y']
}
function aliasUnknownName(Replaces6146 $a, string $name): void {
    $a->data = ['old' => 'x'];
    $b = $a;
    $b->$name = ['new' => 'y'];
    echo $a->data['new'];  // reported, although $name may be 'data'
}
function aliasUnknownNameNull(D $obj, string $name): void {
    $obj->maybe = [];
    $alias = $obj;
    $alias->$name = null;
    echo \count($obj->maybe);  // not reported, although $name may be 'maybe' (as on v6)
}
