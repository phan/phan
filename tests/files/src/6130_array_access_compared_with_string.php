<?php
// An object implementing ArrayAccess is not compared like an array (PhanTypeComparisonFromArray "array to string comparison").
class S6130 implements Stringable, ArrayAccess {
    public function __construct(private string $v) {}
    public function __toString(): string { return $this->v; }
    public function offsetExists($o): bool { return false; }
    public function offsetGet($o): mixed { return null; }
    public function offsetSet($o, $v): void {}
    public function offsetUnset($o): void {}
}
function compare_array_access_6130(S6130 $s, array $arr): array {
    $a = $s === 'inactive';
    $b = $s != '';
    $c = $s == 'x';
    $d = $arr == 'x';  // still reported
    return [$a, $b, $c, $d];
}
