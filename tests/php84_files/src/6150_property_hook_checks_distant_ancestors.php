<?php

namespace NS6150;

// The declarations that the checks need are only in distant ancestors of the classes that are reported.

class GrandParentFinal {
    final public int $fp = 1;
}
class MiddleParent extends GrandParentFinal {
    public int $other = 2;
}
class OverridesGrandParentFinal extends MiddleParent {
    public int $fp = 3;
}

interface BaseInterface {
    public string $name { get; }
}
interface ChildInterface extends BaseInterface {
}
class MissingInheritedInterfaceHook implements ChildInterface {
    public int $other = 4;
}

trait PrivateSetTrait {
    private(set) int $ps = 5;
}
class UsesPrivateSetTrait {
    use PrivateSetTrait;
}
class Intermediate extends UsesPrivateSetTrait {
}
class OverridesTraitPrivateSet extends Intermediate {
    public int $ps = 6;
}

new OverridesGrandParentFinal();
new MissingInheritedInterfaceHook();
new OverridesTraitPrivateSet();
