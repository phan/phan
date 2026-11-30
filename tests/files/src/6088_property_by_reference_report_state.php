<?php
// The "reported once per call" state of PhanTypeMismatchPropertyByRef(Real): only issues that are emitted count,
// and nothing is kept from the analysis of the same call for another caller.
namespace NS6088;

class S {
    public string $v = '';
}

function guarded(&$ref): void {
    if (PHP_VERSION_ID < 80000) {
        $ref = 1;  // cannot run on any targeted version: its issue is hidden
    }
    $ref = [];  // reported for the call
}

function callGuarded(S $s): void {
    guarded($s->v);  // should warn about `[]`
}

function change(string &$v): void {
    $v = 42;
}

function relay($o): void {
    change($o->value);  // should warn for StrP (an int is assigned to a string property)
}

class IntP {
    public int $value = 0;
}

class StrP {
    public string $value = '';
}

function callers(): void {
    relay(new IntP());
    relay(new StrP());
}

function two(&$a, &$b): void {
    $a = 1;
    $b = 2;
}

function samePropertyTwice(S $s): void {
    two($s->v, $s->v);  // one report for each parameter
}

function changeArray(array &$v): void {
    $v = 'x';
}

function relayArray($o): void {
    // IntQ: the call reports the mismatch of the property and the parameter (and the assignment is not reported again).
    // ArrQ: should warn about the assignment of 'x' (nothing is kept from the analysis for IntQ)
    changeArray($o->value);
}

class IntQ {
    public int $value = 0;
}

class ArrQ {
    public array $value = [];
}

function arrayCallers(): void {
    relayArray(new IntQ());
    relayArray(new ArrQ());
}
