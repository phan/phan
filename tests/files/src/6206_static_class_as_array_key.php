<?php

namespace NS6206;

class M {
    const MAP = [
        Child::class => ['a' => 1],
    ];
}

function h(array $m): int {
    return count($m);
}

/** @param class-string<Base> $c */
function takesClassString(string $c): Base {
    return new $c();
}

class Base {
    public static function f(): int {
        // static::class is the called class (e.g. Child), not the literal 'NS6206\Base'
        return h(M::MAP[static::class]);
    }

    public static function viaSelf(): int {
        // self::class is always 'NS6206\Base': the missing key is still reported
        return h(M::MAP[self::class]);
    }

    public static function asClassString(): Base {
        $x = static::class;
        '@phan-debug-var $x';
        $o = new (static::class)();
        '@phan-debug-var $o';
        return takesClassString(static::class);
    }

    public function instanceMethod(): int {
        return h(M::MAP[static::class]);
    }
}

class Child extends Base {}

final class Fin {
    public static function f(): int {
        // In a final class, static::class can only be 'NS6206\Fin': the missing key is still reported
        $x = static::class;
        '@phan-debug-var $x';
        return h(M::MAP[static::class]);
    }
}
