<?php

namespace NS6207;

// AllowDynamicProperties is declared from PHP 8.2 (the attribute parses on PHP 8.1)
// @phan-file-suppress PhanUndeclaredClassAttribute

// A class with __get(): an undeclared property is read through __get() (or is what that object was given).
// A write elsewhere adds its type to the type of __get(), whichever of the read and the write is analyzed first.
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

// In the same scope, the type of the write is added to the type of __get()
function sameScope(Input $in): void {
    $in->x = [1];
    foreach ($in->x as $v) {
        echo intdiv($v, 1);
    }
    $in->y = 2;
    foreach ($in->y as $_) {  // not reported: the type is mixed|2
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

// A getter with a declared type: a write on a class without __set() creates a real property, so the written type is kept as well
#[\AllowDynamicProperties]
class Strings {
    public function __get(string $k): string { return ''; }
}
function setList(Strings $s): void {
    $s->list = [1, 2];
}
function readList(Strings $s): void {
    foreach ($s->list as $v) {  // no PhanTypeMismatchForeach
        echo $v;
    }
    foreach ($s->other as $v) {  // still reported: never written
        echo $v;
    }
}
function appendInScope(Strings $s): int {
    $s->items = [];
    $s->items[] = 1;
    return count($s->items);  // no PhanTypeMismatchArgumentInternalReal
}

// A getter that returns static: the type is that of the class of the property, not of the class in which the write is analyzed
#[\AllowDynamicProperties]
class Receiver {
    public function __get(string $k): static { return $this; }
}
class Writer {
    public function write(Receiver $r): void {
        $r->alias = $r;
    }
}
function readAlias(Receiver $r): void {
    $alias = $r->alias;
    '@phan-debug-var $alias';  // \NS6207\Receiver, without \NS6207\Writer
}
