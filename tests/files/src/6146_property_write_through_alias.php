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
