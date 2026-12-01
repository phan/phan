<?php
/** @param negative-int $n */
function neg6108(int $n): void { echo $n; }
/** @param positive-int $n */
function pos6108(int $n): void { echo $n; }
/**
 * @param positive-int $p
 * @param negative-int $q
 * @param non-zero-int $z
 */
function t6108(int $p, int $q, int $z, int $i): void {
    neg6108($p);  // mismatch
    pos6108($q);  // mismatch
    neg6108($q);
    pos6108($p);
    neg6108($z);
    pos6108($z);
    neg6108($i);
    pos6108($i);
}
/**
 * @param positive-int $p
 * @return negative-int
 */
function r6108(int $p): int { return $p; }  // mismatch
