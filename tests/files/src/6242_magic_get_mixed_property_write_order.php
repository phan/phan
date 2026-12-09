<?php

namespace NS6242;

// AllowDynamicProperties is declared from PHP 8.2 (the attribute parses on PHP 8.1)
// @phan-file-suppress PhanUndeclaredClassAttribute, PhanUnusedVariable

// A class with __get() of type mixed: a property that it does not declare has the type mixed at every read.
// Assignments add nothing to it (mixed already includes their types), so a read has that type whether a write
// is analyzed before it (a function above it in this file) or after it.
#[\AllowDynamicProperties]
class Input {
    /** @return mixed */
    public function __get($k) { return null; }
}

function writeFirst(Input $in, ?int $maybe): void {
    $in->nullable = $maybe;
    $in->scalar = 5;
    $in->list = ['a' => 'b'];
    $in->none = null;
}
function readAfterWrite(Input $in): void {
    $nullable = $in->nullable;
    $scalar = $in->scalar;
    $list = $in->list;
    $none = $in->none;
    '@phan-debug-var $nullable, $scalar, $list, $none';  // mixed (not ?int|mixed, int|mixed, array<string,string>|mixed, mixed|null)
}

function readBeforeWrite(Input $in): void {
    $nullable = $in->lateNullable;
    $none = $in->lateNone;
    '@phan-debug-var $nullable, $none';  // mixed, as above
}
function writeAfterRead(Input $in, ?int $maybe): void {
    $in->lateNullable = $maybe;
    $in->lateNone = null;
}

// Other forms of writes
function setByRef(&$x): void { $x = null; }
function writeOtherForms(Input $in): void {
    $in->concat .= 'x';
    $in->coalesce ??= 5;
    $in->offset['k'] = 1;
    $in->appended[] = 1;
    preg_match('/a/', 'a', $in->matches);
    setByRef($in->byRef);
    [$in->destructured] = [null];
    foreach ([1, 2] as $in->foreachValue) {}
    $in->increment++;
}
function readOtherForms(Input $in): void {
    $concat = $in->concat;
    $coalesce = $in->coalesce;
    $offset = $in->offset;
    $appended = $in->appended;
    $matches = $in->matches;
    $by_ref = $in->byRef;
    $destructured = $in->destructured;
    $foreach_value = $in->foreachValue;
    $increment = $in->increment;
    '@phan-debug-var $concat, $coalesce, $offset, $appended, $matches, $by_ref, $destructured, $foreach_value, $increment';  // mixed
}

// A write through $this
class Child extends Input {
    public function write(): void {
        $this->own = null;
    }
}
function readOwn(Child $c): void {
    $own = $c->own;
    '@phan-debug-var $own';  // mixed
}

// A native mixed, ?mixed, and a __get() whose type is unknown
#[\AllowDynamicProperties]
class NativeMixed {
    public function __get(string $k): mixed { return null; }
}
#[\AllowDynamicProperties]
class NullableMixed {
    /** @return ?mixed */
    public function __get(string $k) { return null; }
}
#[\AllowDynamicProperties]
class UnknownType {
    private $values;
    public function __get($k) { return $this->values[$k]; }
}
function writeVariants(NativeMixed $a, NullableMixed $b, UnknownType $c): void {
    $a->p = null;
    $b->p = 5;
    $c->p = 5;
}
function readVariants(NativeMixed $a, NullableMixed $b, UnknownType $c): void {
    $native = $a->p;
    $nullable = $b->p;
    $unknown = $c->p;
    '@phan-debug-var $native, $nullable, $unknown';  // mixed, ?mixed, and unknown (not int)
    $unknown->method();  // no PhanNonClassMethodCall
}

// Unchanged: a declared property, a class without __get(), a __get() of another type, and non-null-mixed (which does not include null)
#[\AllowDynamicProperties]
class Declared {
    public ?int $count = null;
    /** @return mixed */
    public function __get($k) { return null; }
}
#[\AllowDynamicProperties]
class Bag {
}
#[\AllowDynamicProperties]
class Strings {
    public function __get(string $k): string { return ''; }
}
#[\AllowDynamicProperties]
class NonNull {
    /** @return non-null-mixed */
    public function __get(string $k) { return 1; }
}
function writeControls(Declared $d, Bag $b, Strings $s, NonNull $n): void {
    $d->count = 3;
    $b->size = 3;
    $s->length = 3;
    $n->p = null;
}
function readControls(Declared $d, Bag $b, Strings $s, NonNull $n): void {
    foreach ($d->count as $_) {  // still reported
        echo $_;
    }
    foreach ($b->size as $_) {  // still reported
        echo $_;
    }
    $length = $s->length;
    $non_null = $n->p;
    '@phan-debug-var $length, $non_null';  // int|string, non-null-mixed|null
}

// In the scope of the write
class Thing {
    public function known(): void {}
}
function sameScopeVariable(Input $in): void {
    $in->thing = new Thing();
    $in->thing->missing();  // not reported: the type is mixed, and what an undeclared property of a variable was assigned is not tracked in the scope
}
class ThingHolder extends Input {
    public function sameScopeThis(): void {
        $this->thing = new Thing();
        $this->thing->missing();  // reported: the type assigned to a property of $this is tracked in the scope
    }
}

// A destructuring assignment to a property that a write before it created does not replace the type either
function writeThenDestructure(Input $in, UnknownType $u): void {
    $in->listed = 1;
    [$in->listed] = [null];
    $in->keyed = 1;
    ['k' => $in->keyed] = ['k' => 'x'];
    $in->listCall = 1;
    list($in->listCall) = [null];
    $in->looped = 1;
    foreach ([[null]] as [$in->looped]) {
    }
    $u->listed = 1;
    [$u->listed] = [null];
}
function readAfterDestructure(Input $in, UnknownType $u): void {
    $listed = $in->listed;
    $keyed = $in->keyed;
    $list_call = $in->listCall;
    $looped = $in->looped;
    $unknown = $u->listed;
    '@phan-debug-var $listed, $keyed, $list_call, $looped, $unknown';  // mixed, and unknown (not null, 'x', null, null, null)
}
