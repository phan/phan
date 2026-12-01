<?php
/** @return positive-int */
function g6107(int $x): int { if ($x > 0) { return (int)$x; } return 1; }
/**
 * @param int<1,10> $y
 * @return positive-int
 */
function h6107(int $y): int {
    $a = (int)$y;
    '@phan-debug-var $a';
    return $a;
}
/** @return positive-int */
function i6107(int $x, ?int $z): int {
    $b = (int)$z;
    '@phan-debug-var $b';
    return $x > 0 ? $b : (int)$x;  // still reported: (int) of a ?int is any int (null is 0)
}
