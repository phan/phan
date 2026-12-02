<?php
namespace NS6145;

function takesInt(int $i): void {}
function takesString(string $s): void {}

class IntBox { public int $p = 0; public ?string $s = null; }
class FloatBox { public float $p = 0.0; public ?string $s = null; }

// The value stored in the property of each class that the variable may be an instance of: 1 or 1.0
function unionReceiver(IntBox|FloatBox $box): void {
    $box->p = 1;
    $value = $box->p;
    '@phan-debug-var $value';  // 1|1.0
    if ($box instanceof IntBox) {
        takesInt($box->p);  // not reported
    }
}

function unionReceiverNullable(IntBox|FloatBox $box): void {
    $box->s = 'x';
    takesString($box->s);  // not reported: both properties are 'x'
    $box->s = null;
    takesString($box->s);  // reported
}

// Destructuring and a by-reference output store the value in the property of either class, as an assignment does
function unionReceiverDestructuring(IntBox|FloatBox $box): void {
    [$box->p] = [1];
    if ($box instanceof IntBox) {
        takesInt($box->p);  // not reported: 1 (or 1.0 for a FloatBox)
    }
}

class Matches1 { public array $m = []; }
class Matches2 { public ?array $m = null; }
function unionReceiverByReference(Matches1|Matches2 $box): int {
    \preg_match('/x/', 'x', $box->m);
    return \count($box->m);  // not reported: an array in either class
}
