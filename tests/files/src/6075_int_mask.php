<?php

namespace NS6075;

// `int-mask<1, 2, 4>` (PHPStan and Psalm) is 0 or a combination of the flags: `0|1|2|3|4|5|6|7`.
// With other type arguments, or with too many flags, it is `int`. `int-mask-of<...>` is `int`.
class Flags {
    const READ = 1;
    const WRITE = 2;
    const EXECUTE = 4;

    /**
     * @param int-mask<1, 2, 4> $a
     * @param int-mask<self::READ, self::WRITE> $b
     * @param int-mask-of<self::*> $c
     * @param int-mask-of<Flags::READ|Flags::WRITE> $d
     * @param int-mask<1, 2, 4, 8, 16, 32> $e
     * @param ?int-mask<1, 2> $f
     * @param int-mask<0> $g
     * @phpstan-param int-mask<1, 2> $h
     */
    public static function test($a, $b, $c, $d, $e, $f, $g, int $h): void {
        '@phan-debug-var $a, $b, $c, $d, $e, $f, $g, $h';
    }

    /** @param int-mask<1, 2, 4> $mode */
    public static function open(int $mode): void {}
}

function test(int $mode): void {
    Flags::open($mode);
    Flags::open(0);
    Flags::open(Flags::READ | Flags::WRITE);
    Flags::open(7);
    Flags::open(8);  // reported
}
