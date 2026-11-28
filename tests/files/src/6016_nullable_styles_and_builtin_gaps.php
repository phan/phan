<?php
final class NullableStyles6016 {
    /** @param ?int $m */
    public function param(int|string|null $m): void { var_dump($m); }
    /** @return ?int */
    public function fits(int|string|null $m): int|string|null { return is_int($m) ? $m : null; }
    /** @return ?float still reported: float is not one of the types */
    public function otherType(int|string|null $m): int|string|null { return $m; }
    /** @return ?int still reported: null is not one of the types */
    public function notNullable(int|string $m): int|string { return $m; }
    /** @param ?float $m still reported */
    public function otherParam(int|string|null $m): void { var_dump($m); }
}
function test6016(DateInterval $interval, RegexIterator $iterator, string $pattern): void {
    echo $interval->f;
    // A property of a built-in class with a type and null as its default is of its type
    if (isset($iterator->replacement)) {
        echo 'replacement: ' . $iterator->replacement;
    }
    $replacement = $iterator->replacement;
    '@phan-debug-var $replacement';
    if (sys_getloadavg() === false) {
        echo 'unknown';
    }
    // A check of whether the pattern is valid
    if (@preg_match($pattern, '') === false) {
        echo 'invalid';
    }
    // Still reported
    if (preg_match($pattern, 'abc')) {
        echo 'reversed';
    }
}
