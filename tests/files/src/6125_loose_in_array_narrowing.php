<?php
// A loose in_array() only narrows the needle when loose comparison can't match an element of another type.
const DATABASE_TYPES_6125 = ['postgresql', 'redis', 'mysql'];
class Str6125 {
    public function __construct(private string $v) {}
    public function value(): string { return $this->v; }
    public function __toString(): string { return $this->v; }
}
function loose_in_array_6125(Str6125 $type, string $s, ?string $ns, int $i, string $numeric): void {
    if (in_array($type, DATABASE_TYPES_6125)) {
        echo $type->value();  // an object with __toString() can loosely equal a string
    }
    if (in_array($type, DATABASE_TYPES_6125, true)) {
        echo $type->value();  // impossible: strict comparison of an object with strings
    }
    if (in_array($s, DATABASE_TYPES_6125)) {
        '@phan-debug-var $s';
    }
    if (in_array($ns, DATABASE_TYPES_6125)) {
        '@phan-debug-var $ns';
    }
    if (in_array($ns, ['', 'a'])) {
        '@phan-debug-var $ns';  // null == ''
    }
    if (in_array($i, [1, 2])) {
        '@phan-debug-var $i';
    }
    if (in_array($numeric, [1, 2])) {
        '@phan-debug-var $numeric';  // '1' == 1
    }
    if (in_array($ns, ['', 'a'], strict: true)) {
        '@phan-debug-var $ns';  // a named strict argument
    }
}
