<?php
// #[\Override] on a method of a trait is checked in each class that uses the trait
// @phan-file-suppress PhanUnreferencedClass, PhanUnreferencedPublicMethod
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
