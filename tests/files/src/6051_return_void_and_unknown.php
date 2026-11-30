<?php

namespace NS6051;

class Helper {
    public static function dynamicCall($obj, $fn) {
        return $obj->$fn();
    }
    public static function voidFirst($obj, $fn, bool $cond) {
        if ($cond) {
            return;
        }
        return self::dynamicCall($obj, $fn);
    }
    public static function unknownFirst($obj, $fn, bool $cond) {
        if ($cond) {
            return self::dynamicCall($obj, $fn);
        }
        return;
    }
    public static function onlyVoid(bool $cond) {
        if ($cond) {
            return;
        }
        echo "x";
    }
    public static function voidOrInt(bool $cond) {
        if ($cond) {
            return;
        }
        return 1;
    }
}

function use_helpers($obj, $fn): void {
    $a = Helper::voidFirst($obj, $fn, false);
    $b = Helper::unknownFirst($obj, $fn, false);
    if (!is_string($a)) {
        var_dump($a, $b);
    }
    $c = Helper::voidOrInt(false);
    '@phan-debug-var $a, $b, $c';
    $d = Helper::onlyVoid(false);  // must still be reported
}
