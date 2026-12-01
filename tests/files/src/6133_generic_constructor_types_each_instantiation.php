<?php
// PhanGenericConstructorTypes for a generic class without a constructor is reported at each instantiation
// that the template types can't be inferred for, not only at the first one that a process analyzes.
// (For a class with a constructor, it is reported once, at the constructor)
namespace NS6133;

/**
 * @template T
 */
class NoConstructor {
    public function add(mixed $v): void {}
}

/**
 * @template T
 */
class UnusedInConstructor {
    // Reported here, at the declaration, once: not at the instantiations
    public function __construct(int $size = 0) {}
}

/**
 * @template T
 * @suppress PhanGenericConstructorTypes
 */
class Suppressed {}


/**
 * @template T
 */
class Bound {
    /** @param T $value */
    public function __construct(public $value) {}
}

final class User1 {
    /**
     * @param NoConstructor<string> $typed
     */
    public function __construct(
        // The template type comes from the declared type of the promoted property: no issue
        private NoConstructor $typed = new NoConstructor()
    ) {
    }

    public function first(): void {
        $a = new NoConstructor();
        $b = new UnusedInConstructor();
        $c = new Suppressed();
        $d = new Bound('x');
    }

    public function second(): void {
        $a = new NoConstructor();
        $b = new UnusedInConstructor();
    }
}

function third(): void {
    $a = new NoConstructor();
}
