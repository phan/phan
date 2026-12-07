<?php

namespace NS6222;

abstract class AbstractDispatcher {
    public function __construct(protected object $provider, protected int $n = 1) {}
    abstract public function run(): void;
}

abstract class AbstractChild extends ConcreteBase {
}

class ConcreteBase {
    public function __construct(object $provider) {}
    public function run(): void {}
}

abstract class AbstractCtor {
    abstract public function __construct(object $provider);
    public function run(): void {}
}

abstract class FinalCtor {
    final public function __construct(object $provider) {}
    public function run(): void {}
}

interface HasCtor {
    public function __construct(object $provider);
    public function run(): void;
}

abstract class ImplementsHasCtor implements HasCtor {
}

/**
 * @param class-string<AbstractDispatcher> $dispatcher_class
 * @param class-string<AbstractChild> $child_class
 */
function not_reported(string $dispatcher_class, string $child_class): void {
    // A subclass of an abstract class may declare a constructor with any signature.
    (new $dispatcher_class())->run();
    (new $dispatcher_class('not an object', 'x', 3))->run();
    (new $child_class())->run();
    (new $dispatcher_class())->undeclaredMethod();  // still reported
}

/**
 * @param class-string<AbstractCtor> $abstract_ctor
 * @param class-string<FinalCtor> $final_ctor
 * @param class-string<HasCtor> $interface_ctor
 * @param class-string<ImplementsHasCtor> $inherited_interface_ctor
 * @param class-string<ConcreteBase> $concrete
 */
function still_reported(string $abstract_ctor, string $final_ctor, string $interface_ctor, string $inherited_interface_ctor, string $concrete): void {
    // These constructor signatures are binding on every class the string can name.
    (new $abstract_ctor())->run();
    (new $final_ctor())->run();
    (new $interface_ctor())->run();
    (new $inherited_interface_ctor())->run();
    // Not an abstract class: still checked against its constructor.
    (new $concrete())->run();
    // Literal class names are unchanged.
    new AbstractDispatcher(new \stdClass());
    new ConcreteBase();
}

abstract class ConcretelyImplementsHasCtor implements HasCtor {
    public function __construct(object $provider) {
        echo \get_class($provider);
    }
}

abstract class ImplementsAbstractCtor extends AbstractCtor {
    public function __construct(object $provider) {
        echo \get_class($provider);
    }
}

abstract class RefCtor {
    public function __construct(?int &$out) {
        $out = 1;
    }
    abstract public function run(): void;
}

/**
 * @param class-string<ConcretelyImplementsHasCtor> $implements_interface_ctor
 * @param class-string<ImplementsAbstractCtor> $implements_abstract_ctor
 * @param class-string<RefCtor> $ref_ctor
 */
function review(string $implements_interface_ctor, string $implements_abstract_ctor, string $ref_ctor): int {
    // Still reported: the interface's or the abstract constructor's signature binds every subclass.
    (new $implements_interface_ctor())->run();
    (new $implements_abstract_ctor())->run();
    // Not reported: $out is created by the reference parameter.
    (new $ref_ctor($out))->run();
    return $out;
}
