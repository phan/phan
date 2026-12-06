<?php

namespace NS6207;

// AllowDynamicProperties is declared from PHP 8.2 (the attribute parses on PHP 8.1)
// @phan-file-suppress PhanUndeclaredClassAttribute

// A class with __get(): an undeclared property is read through __get() (or is what that object was given).
// A write elsewhere does not give the property a type for every read.
#[\AllowDynamicProperties]
class Input {
    /** @return mixed */
    public function __get($k) { return null; }
}

function setFilters(Input $in): void {
    $in->filters = ["q" => "x"];
}
function readFilters(Input $in): void {
    foreach ($in->filters as $fi) {
        echo html_entity_decode($fi["comparator"]);  // no PhanTypeMismatchDimFetch
    }
}

function setGroups(Input $in, int $groups): void {
    $in->groups = $groups;
}
function readGroups(Input $in): void {
    foreach ($in->groups as $g) {  // no PhanTypeMismatchForeach
        echo $g["key"];
    }
}

// In the same scope, the assigned value is known
function sameScope(Input $in): void {
    $in->x = [1];
    foreach ($in->x as $v) {
        echo intdiv($v, 1);
    }
    $in->y = 2;
    foreach ($in->y as $_) {  // still reported: $in->y is 2 here
        echo $_;
    }
}

// The same through __set() and through a reference parameter
class WithSet {
    /** @return mixed */
    public function __get($k) { return null; }
    public function __set($k, $v) { }
}
function writeOthers(WithSet $w, Input $in): void {
    $w->count = 5;
    preg_match('/a/', 'a', $in->matches);
}
function readOthers(WithSet $w, Input $in): void {
    foreach ($w->count as $_) {  // no PhanTypeMismatchForeach
        echo $_;
    }
    echo strlen($in->matches);  // no PhanTypeMismatchArgumentInternal
}

// A class without __get(): the types of the writes are still inferred for the dynamic property (unchanged)
#[\AllowDynamicProperties]
class Bag {
}
function setBag(Bag $b): void {
    $b->size = 3;
}
function readBag(Bag $b): void {
    foreach ($b->size as $_) {  // still reported
        echo $_;
    }
}

// Declared properties and (at)property magic properties are unchanged
/** @property int $magic */
#[\AllowDynamicProperties]
class Declared {
    public ?string $name = null;
    /** @return mixed */
    public function __get($k) { return null; }
}
function setDeclared(Declared $d): void {
    $d->magic = 3;
}
function readDeclared(Declared $d): void {
    foreach ($d->name as $_) {  // still reported
        echo $_;
    }
    foreach ($d->magic as $_) {  // still reported
        echo $_;
    }
}
