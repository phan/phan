<?php

namespace NS6217;

trait MakeableUnused6217 {
    public static function make(mixed ...$arguments): static {
        return new static(...$arguments);  // should not warn: static is the class using the trait
    }
    public static function makeSelf(): self {
        return new self(1, 2);  // should not warn: self is the class using the trait
    }
    public function makeInClosure(): \Closure {
        return static fn() => new static();  // should not warn
    }
}

trait MakeableNoCtor6217 {
    public static function make(): static {
        return new static();  // should not warn: the implicit constructor accepts no arguments
    }
}

class UsesNoCtor6217 {
    use MakeableNoCtor6217;
}

class WithCtor6217 {
    public function __construct(public int $a) {}

    public static function makeBad(): static {
        return new static('x');  // should still warn
    }

    public static function makeTooFew(): self {
        return new self();  // should still warn
    }
}

function test6217(): array {
    $unused = new MakeableUnused6217();  // should still warn: cannot instantiate a trait
    $unused = new Missing6217();  // should still warn
    $unused = new WithCtor6217();  // should still warn
    return [$unused];
}
