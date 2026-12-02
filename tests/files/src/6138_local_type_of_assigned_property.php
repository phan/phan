<?php
// In the function that assigns a property with a declared type, the property has the assigned type
// (`$this->prop` and `$obj->prop`, also for destructuring and for `$obj->prop[] = ...`), while its declared type is unchanged.
namespace NS6138;

class Base {}
class Derived extends Base { public function derivedOnly(): void {} }
class Other {}

class Box {
    public ?string $p = null;
    public ?array $items = null;
    public Base $value;
    public static ?string $s = null;
    public ?Box $inner = null;

    public function __construct() { $this->value = new Base(); }

    public function reset(): void { $this->value = new Base(); }

    public function destructureThis(): void {
        [$this->p] = ['x'];
        takesString($this->p);
    }

    public function appendThis(): void {
        $this->items[] = 1;
        echo count($this->items);
    }

    public function staticProperty(): void {
        [self::$s] = ['x'];
        takesString(self::$s);
        self::$s = 'y';
        takesString(self::$s);
    }
}

function takesString(string $s): void { echo $s; }
function modify(Box $box): void { $box->value = new Base(); }

function destructure(Box $obj): void {
    [$obj->p] = ['x'];
    takesString($obj->p);
}

function destructureKeyed(Box $obj): void {
    ['k' => $obj->p] = ['k' => 'x'];
    takesString($obj->p);
}

function destructureNullable(Box $obj, ?string $maybe): void {
    [$obj->p] = [$maybe];
    takesString($obj->p);  // reported: the value may be null
}

function append(Box $obj): void {
    $obj->items[] = 1;
    echo count($obj->items);
}

function subtype(Box $box): void {
    $box->value = new Derived();
    $box->value->derivedOnly();
}

function subtypeThenMethodCall(Box $box): void {
    $box->value = new Derived();
    $box->reset();
    // Not reported, as for `$this->value` after `$this->reset()`: reset() may assign the property, so its type is widened
    // to what was inferred and the declared type (Derived|Base), not replaced.
    $box->value->derivedOnly();
}

function subtypeThenPassed(Box $box): void {
    $box->value = new Derived();
    modify($box);
    // Not reported, as for `$this->value` after `modify($this)`: passing the object to a function does not forget what was inferred
    $box->value->derivedOnly();
}

function subtypeThenReassigned(Box $box, Box $other): void {
    $box->value = new Derived();
    $box = $other;
    $box->value->derivedOnly();  // reported: $box is another object
}

function subtypeInBranch(Box $box, bool $cond): void {
    if ($cond) {
        $box->value = new Derived();
    }
    $box->value->derivedOnly();  // reported: only assigned in one branch
}

function incompatible(Box $box): void {
    $box->value = new Other();  // reported as a mismatch
    $box->value->derivedOnly();  // reported: the declared type is used, not Other
}

function nested(Box $box): void {
    $box->inner->p = 'x';  // receiver that is not a variable: the declared type is used
    takesString($box->inner->p);
}

/** @param list<Box> $boxes */
function inLoop(array $boxes): void {
    foreach ($boxes as $box) {
        $box->value->derivedOnly();  // reported: assigned after this, for another object
        $box->value = new Derived();
    }
}
