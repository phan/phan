<?php
function isset_ternary6188(mixed $p) {
    $x = isset($p) ? $p : null;
    '@phan-debug-var $p';
    echo $p['a'];
    return $x;
}
function isset_if6188(mixed $p) {
    if (isset($p)) {
        echo 1;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}
function is_null_if6188(mixed $p) {
    if (is_null($p)) {
        echo 1;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}
function identical_null_if6188(mixed $p) {
    if ($p === null) {
        echo 1;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}
function not_identical_null_if6188(mixed $p) {
    if ($p !== null) {
        echo 1;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}
/**
 * @param ?mixed $p
 */
function explicit_nullable_mixed6188($p) {
    '@phan-debug-var $p';
    echo $p['a'];
}
class Foo6188 {
    public $a = 1;
}
function nullable_object6188(?Foo6188 $p) {
    if (isset($p)) {
        echo 1;
    }
    '@phan-debug-var $p';
    echo $p->a;
}
// mixed in a union already includes null: the other types of the union do not become nullable.
function union_with_mixed6188(mixed $p) {
    if (!empty($p['k'])) {
        echo 1;
    }
    if (isset($p)) {
        echo 2;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}
// true and false in a union with mixed and null are bool, not ?bool.
function bools_with_mixed6188(mixed $p) {
    if (rand(0, 1)) {
        $p = true;
    } elseif (rand(0, 1)) {
        $p = false;
    } elseif (rand(0, 1)) {
        $p = null;
    }
    '@phan-debug-var $p';
    echo $p['a'];
}
// A boolean that is already nullable from an earlier merge with an assigned null stays ?bool (unchanged).
function nested_bools_with_mixed6188(mixed $p, bool $c) {
    if ($c) {
        if (rand(0, 1)) {
            $p = true;
        } else {
            $p = null;
        }
    } elseif (rand(0, 1)) {
        $p = false;
    }
    '@phan-debug-var $p';
}
