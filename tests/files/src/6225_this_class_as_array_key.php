<?php
namespace NS6225;

abstract class Base {
    const MAP = [A::class => 'a', B::class => 'b'];

    public function name(): string {
        $x = $this::class;
        '@phan-debug-var $x';
        return self::MAP[$this::class];
    }

    public function nameInClosure(): string {
        $f = function (): string {
            return self::MAP[$this::class];
        };
        return $f();
    }
}
class A extends Base {}
class B extends Base {}

function lookup(Base $o, A $a): string {
    $x = $o::class;
    $y = $a::class;
    '@phan-debug-var $x, $y';
    return Base::MAP[$o::class] . Base::MAP[$a::class];
}

trait T {
    public function traitName(): string {
        $x = $this::class;
        '@phan-debug-var $x';
        return Base::MAP[$this::class];
    }
}
class UsesT extends Base { use T; }

// $this::class in a final class and in an enum is still the literal name of the class.
final class F {
    const MAP = [A::class => 'a'];
    public function name(): string {
        $x = $this::class;
        '@phan-debug-var $x';
        return self::MAP[$this::class];
    }
}

enum E {
    case X;
    const MAP = [A::class => 'a'];
    public function name(): string {
        $x = $this::class;
        '@phan-debug-var $x';
        return self::MAP[$this::class];
    }
}

function lookupFinal(F $f): string {
    return Base::MAP[$f::class];
}
