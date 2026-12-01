<?php

namespace NS6074;

// `int<min, max>` of PHPStan and Psalm is the same as `int-range<min, max>`.
// A range without a lower or an upper bound is read as the type that Phan has for it, or as a wider one.
/**
 * @param int<1, 10> $a
 * @param int<-5, -1> $b
 * @param int<0, max> $c
 * @param int<1, max> $d
 * @param int<5, max> $e
 * @param int<-5, max> $f
 * @param int<min, -1> $g
 * @param int<min, 0> $h
 * @param int<min, 5> $i
 * @param int<min, max> $j
 * @param ?int<0, 100> $k
 * @param array<string, int<0, 100>> $l
 * @param int-range<0, max> $m
 * @param positive-int $n
 * @param negative-int $o
 * @param non-negative-int $p
 * @param non-positive-int $q
 * @param non-zero-int $r
 */
function ranges($a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, $n, $o, $p, $q, $r): void {
    '@phan-debug-var $a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, $n, $o, $p, $q, $r';
}

/** @param int<1, 10> $x */
function oneToTen(int $x): void {}

/** @param int<0, max> $x */
function nonNegative(int $x): void {}

/** @return int<0, 100> */
function percent(): int {
    return 150;  // reported
}

function test(int $n): void {
    oneToTen(5);
    oneToTen($n);  // (as for a literal int, only an int that is known is checked)
    oneToTen(11);  // reported
    oneToTen(0);  // reported
    nonNegative(0);
    nonNegative(42);
    nonNegative($n);
    nonNegative(-1);  // reported
}

// A range can be used where an int, or an int type that has all of its values, is expected.
function needInt(int $x): void {}

/** @param positive-int $x */
function needPositive(int $x): void {}

/** @param string|int<min, -1>|int<1, max> $x */
function nonZero($x): void {}

interface HasPriority {
    /** @return int<1, 100> */
    public function getPriority(): int;
}

class Priority implements HasPriority {
    public function getPriority(): int {
        return 10;
    }
}

/**
 * @param int<1, 30> $limit
 * @param int<-3, 3> $offset
 */
function useRange($limit, $offset, string $file): void {
    needInt($limit);
    needPositive($limit);
    intdiv($limit, 2);
    oneToTen($limit);  // reported: 11 to 30 are not in the range
    if ($mtime = filemtime($file)) {
        nonZero($mtime);
    }
    nonZero($offset);  // reported: 0 is in the range
    nonZero(0);  // reported
}

// Nullable values are still checked.
/** @param positive-int|negative-int $x */
function nonZeroOnly(int $x): void {}

/** @param positive-int|negative-int|null $x */
function nonZeroOrNull(?int $x): void {}

/**
 * @param ?non-zero-int $maybe_non_zero
 * @param ?int<1, 5> $maybe_range
 */
function useNullable($maybe_non_zero, $maybe_range, ?int $maybe_int): void {
    nonZeroOnly($maybe_non_zero);  // reported
    nonZeroOrNull($maybe_non_zero);
    needInt($maybe_range);  // reported
    oneToTen($maybe_int);  // reported
}

// A literal float accepts a range only if the range has its value.
/**
 * @param 1.5 $a
 * @param 99.0 $b
 * @param 3.0 $c
 */
function literalFloats(float $a, float $b, float $c): void {}

/** @param int<1, 5> $r */
function passRange($r, int $i): void {
    literalFloats($r, $r, $r);  // reported for 1.5 and 99.0
    literalFloats($i, $i, $i);  // (an int for a literal float is not checked, as before)
}

/**
 * @param 9007199254740992.0 $big
 * @param 10000000000000000000.0 $too_big
 */
function bigFloats(float $big, float $too_big): void {}

/**
 * @param int<9007199254740990, 9007199254740999> $r
 */
function passBigRange($r): void {
    bigFloats($r, $r);  // reported for 10000000000000000000.0, which is not an int
}

/** @param int<9007199254740993, 9007199254740995> $r */
function passRoundedRange($r): void {
    bigFloats($r, $r);  // 9007199254740993 is 9007199254740992.0 as a float: reported for 1.0E+19 only
}

// The int types that Phan infers from conditions can be passed where a range that has some of their values is expected:
// only a type that has none of them is rejected.
/** @param int<0, 255> $b */
function takesByte(int $b): void {}

function fromOrd(string $s): void {
    if ($n = ord($s)) {
        takesByte($n);
    }
    takesByte(ord($s));
    takesByte(strlen($s));
}

function fromTruthy(int $n): void {
    if ($n) {
        takesByte($n);
    }
}

function fromPositive(int $n): void {
    if ($n > 0) {
        takesByte($n);
    }
}

function fromNonNegative(int $n): void {
    if ($n >= 0) {
        takesByte($n);
    }
}

function fromNegative(int $n): void {
    if ($n < 0) {
        takesByte($n);  // reported: no negative int is in the range
    }
}

function fromCount(array $a): void {
    takesByte(count($a));
}
