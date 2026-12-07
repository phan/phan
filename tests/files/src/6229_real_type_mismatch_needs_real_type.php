<?php
declare(strict_types=1);

namespace NS6229;

interface Shape {}
class Circle implements Shape {}
class Wrapper {
    public $inner;
    public function __construct(Shape $s) { $this->inner = $s; }
}
/** @return int */
function phpdocInt() { return 1; }

class Holder {
    public Circle $c;
    public string $s;
    public function __construct() { $this->c = new Circle(); $this->s = ''; }
    public function set(Wrapper $w, int $i, Shape $shape, \stdClass $o): void {
        // The type of $w->inner comes only from phpdoc: not a Real mismatch.
        $this->c = $w->inner;
        // phpdoc-only int: not a Real mismatch.
        $this->s = phpdocInt();
        // A real Shape may be a Circle at runtime: not a Real mismatch.
        $this->c = $shape;
        // Still Real: real int assigned to a string property under strict_types.
        $this->s = $i;
        // Still Real: real \stdClass can never be a Circle.
        $this->c = $o;
        // Still Real: null assigned to a non-nullable property.
        $this->c = null;
    }
}
