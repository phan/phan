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

class Callables {
    public static function value(): array {
        return [];
    }

    public static function stored(): int {
        // A callable array stored in a variable is still resolved to the method
        $cb = [static::class, 'value'];
        return $cb(1);
    }

    public static function recursive(): int {
        $cb = [static::class, 'recursive'];
        return $cb();
    }
}

class InlineCallables {
    public static function value(): array {
        return [];
    }

    public static function storedClassName(): int {
        // The class name is stored first and the callable array is passed inline
        $c = static::class;
        return call_user_func([$c, 'value'], 1);
    }
}

class ReturnsArray {
    public static function value(): array {
        return [];
    }
}
class ReturnsInt {
    public static function value(): int {
        return 1;
    }
}
/** @param class-string<ReturnsArray|ReturnsInt> $c */
function severalClasses(string $c): int {
    // Not resolved to the method of one of the classes: nothing is reported
    $cb = [$c, 'value'];
    return $cb();
}
/** @param class-string<ReturnsArray>|class-string<ReturnsInt> $c */
function severalClassStrings(string $c): int {
    $cb = [$c, 'value'];
    return $cb() + call_user_func([$c, 'value']);
}

class NonStatic {
    public function instanceMethod(): void {
    }

    public static function callsInstanceMethod(): void {
        // Still checked as [NonStatic::class, 'instanceMethod'] is
        $c = static::class;
        call_user_func([$c, 'instanceMethod']);
        // Not reported: a subclass may declare the method
        call_user_func([$c, 'missing']);
    }
}

interface HasNoMethods {
}
/** @param class-string<HasNoMethods> $c */
function methodOfImplementation(string $c): void {
    // Not reported: an implementation may declare the method
    call_user_func([$c, 'value']);
    $cb = [$c, 'value'];
    $cb();
}
