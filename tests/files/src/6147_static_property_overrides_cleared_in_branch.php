<?php
namespace NS6147;

function takesArray(array $a): void {}

class G {
    /** @var mixed */
    public static $p;
    public static ?array $items = null;

    // `self::$$n` in a branch may write any static property: the type inferred in the scope that contains the branch does not apply
    public static function m(string $n): void {
        self::$p = 'str';
        if (\rand(0, 1)) {
            self::$p = [1];
            self::$$n = 2;
            echo \count(self::$p);  // not reported: self::$p is not known
        }
    }

    public static function afterBranch(string $n): void {
        self::$items = [];
        if (\rand(0, 1)) {
            self::$$n = null;
        }
        takesArray(self::$items);  // reported: self::$items may be null
    }

    public static function notInBranch(): void {
        self::$items = [];
        if (\rand(0, 1)) {
            self::$p = null;
        }
        takesArray(self::$items);  // not reported
    }
}
