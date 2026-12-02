<?php
// Where `$x = cond ? expr : null` is truthy, cond was truthy.

final class Deployment6141 {
    public ?object $source = null;
    public ?Deployment6141 $next = null;
}
function find6141(): ?Deployment6141 { return null; }
function take6141(Deployment6141 $d): void {}
function modify6141(?Deployment6141 &$d): void { $d = null; }

function dependent6141(): void {
    $deployment = find6141();
    $source = $deployment ? $deployment->source : null;
    if (!$source) {
        return;
    }
    take6141($deployment);
}

function dependent_not_null6141(?Deployment6141 $deployment): void {
    $source = $deployment !== null ? $deployment->source : false;
    if ($source) {
        take6141($deployment);
    }
}

function instanceof6141(?object $o): void {
    $source = $o instanceof Deployment6141 ? $o->source : null;
    if ($source) {
        take6141($o);
    }
}

// Negative cases

function reassigned_result6141(?object $other): void {
    $deployment = find6141();
    $source = $deployment ? $deployment->source : null;
    $source = $other;
    if ($source) {
        take6141($deployment);  // should warn: $source was reassigned
    }
}

function reassigned_condition6141(): void {
    $deployment = find6141();
    $source = $deployment ? $deployment->source : null;
    $deployment = find6141();
    if ($source) {
        take6141($deployment);  // should warn: $deployment was reassigned
    }
}

function by_reference6141(): void {
    $deployment = find6141();
    $source = $deployment ? $deployment->source : null;
    modify6141($deployment);
    if ($source) {
        take6141($deployment);  // should warn: modified by reference
    }
}

function loop6141(array $items): void {
    $deployment = find6141();
    $source = $deployment ? $deployment->source : null;
    foreach ($items as $item) {
        if ($source) {
            take6141($deployment);  // should warn: a previous iteration may have set $deployment
        }
        $deployment = $item instanceof Deployment6141 ? null : find6141();
    }
}

function truthy_else6141(): void {
    $deployment = find6141();
    $source = $deployment ? $deployment->source : 'default';
    if ($source) {
        take6141($deployment);  // should warn: the else value is truthy
    }
}

function property6141(Deployment6141 $d): void {
    $source = $d->next ? $d->next->source : null;
    if ($source) {
        take6141($d->next);  // should warn: properties are not tracked
    }
}

function or_condition6141(?Deployment6141 $a, ?Deployment6141 $b): void {
    $source = ($a || $b) ? 'x' : null;
    if ($source) {
        take6141($a);  // should warn: only one of them is truthy
    }
}

function assigned_in_arm6141(?Deployment6141 $d): void {
    $r = $d ? (($d = null) ?? 'yes') : null;
    if ($r) {
        take6141($d);  // should warn: the arm set $d to null
    }
}

class A6141 {}
class B6141 {}
function takeB6141(B6141 $b): void {}
function assigned_in_arm_after6141(A6141|B6141 $v): void {
    $r = $v instanceof A6141 ? ($v = new B6141()) : null;
    if ($r) {
        takeB6141($v);  // $v is the B6141 of the arm
    }
}

function loop_condition6141(?Deployment6141 $d): void {
    $source = $d ? $d->source : null;
    while ($source) {
        take6141($d);  // should warn: a previous iteration set $d to null
        $d = null;
    }
}

class Foo6141 {}
function takeFoo6141(Foo6141 $f): void {}
function reassigned_boolean6141(?Deployment6141 $a, ?Foo6141 $b): void {
    $ok = $a ? $a->source : null;
    $ok = $b instanceof Foo6141;
    if ($ok) {
        takeFoo6141($b);  // the condition of the second assignment applies
    }
}

function stale_boolean6141(?Foo6141 $b, bool $other): void {
    $ok = $b instanceof Foo6141;
    $ok = $other;
    if ($ok) {
        takeFoo6141($b);  // should warn: $ok is no longer `$b instanceof Foo6141`
    }
}

function stale_boolean_list6141(?Foo6141 $b, array $values): void {
    $ok = $b instanceof Foo6141;
    [$ok] = $values;
    if ($ok) {
        takeFoo6141($b);  // should warn: $ok is no longer `$b instanceof Foo6141`
    }
}
