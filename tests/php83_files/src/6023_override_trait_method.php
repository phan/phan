<?php
// #[\Override] on a method of a trait is checked in each class that uses the trait
// @phan-file-suppress PhanUnreferencedClass, PhanUnreferencedPublicMethod, PhanUnreferencedProtectedMethod, PhanEmptyPublicMethod, PhanEmptyPrivateMethod, PhanEmptyProtectedMethod, PhanPluginUseReturnValueNoopVoid
interface HasM6023 { public function m(): int; }
trait T6023 {
    #[\Override]
    public function m(): int { return 1; }
}
class UsesT6023 implements HasM6023 { use T6023; }

trait Unused6023 {
    #[\Override]
    public function u(): int { return 1; }
}

trait T2_6023 {
    #[\Override]
    public function n(): int { return 1; }  // warns for UsesT2_6023: n() overrides nothing there
}
class UsesT2_6023 { use T2_6023; }
class ChildOfUsesT2_6023 extends UsesT2_6023 {}

class NoOverride6023 {
    #[\Override]
    public function z(): int { return 1; }  // still warns
}

// A class that inherits the trait method from its parent class, where it implements an interface method, and uses the trait too
trait TP6023 {
    #[\Override]
    public function p(): int { return 1; }
}
interface HasP6023 { public function p(): int; }
class ParentP6023 implements HasP6023 { use TP6023; }
class ChildP6023 extends ParentP6023 { use TP6023; }

// A trait used through another trait
trait Inner6023 {
    #[\Override]
    public function q(): int { return 1; }  // warns for UsesOuter6023: q() overrides nothing there
}
trait Outer6023 { use Inner6023; }
class UsesOuter6023 { use Outer6023; }

// PHP checks #[\Override] against declared methods: a method from an (at)method tag does not count
/** @method void w() */
interface DocW6023 {}
trait TW6023 {
    #[\Override]
    public function w(): void {}  // warns for UsesTW6023
}
class UsesTW6023 implements DocW6023 { use TW6023; }
class DeclaresW6023 implements DocW6023 {
    #[\Override]
    public function w(): void {}  // warns
}
interface RealW6023 { public function w(): void; }
/** @method void w() */
interface DocAndRealW6023 extends RealW6023 {}
class RealAndDocW6023 implements DocAndRealW6023 { use TW6023; }

// An abstract method of another used trait satisfies #[\Override]
trait AbstractX6023 { abstract public function x(): void; }
trait ImplX6023 {
    #[\Override]
    public function x(): void {}
}
class UsesXs6023 { use AbstractX6023, ImplX6023; }

// A private #[\Override] trait method in a class with only a matching (at)method tag
/** @method void y() */
interface DocY6023 {}
trait PrivateY6023 {
    #[\Override]
    private function y(): void {}  // warns for UsesPrivateY6023
}
class UsesPrivateY6023 implements DocY6023 {
    use PrivateY6023;
    public function callY(): void { $this->y(); }
}

// A protected trait method used by a parent class (where it implements an abstract method) and by its subclass
abstract class AbstractZ6023 { abstract protected function z(): void; }
trait ProtectedZ6023 {
    #[\Override]
    protected function z(): void {}
}
class ParentZ6023 extends AbstractZ6023 { use ProtectedZ6023; }
class ChildZ6023 extends ParentZ6023 { use ProtectedZ6023; }
// The parent class only has a private method with this name: the trait method that the class copies is not an override
trait ProtectedQ6023 {
    #[\Override]
    protected function q(): void {}
}
class PrivateQ6023 { private function q(): void {} }
class CopiesQ6023 extends PrivateQ6023 { use ProtectedQ6023; }
// An abstract method of another trait that the class uses does count
trait AbstractQ6023 { abstract protected function q(): void; }
class TwoTraitsQ6023 { use AbstractQ6023, ProtectedQ6023; }
