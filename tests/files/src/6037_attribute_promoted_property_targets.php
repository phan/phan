<?php

// PHP attaches an attribute on a constructor-promoted property to both the property and the parameter,
// and only checks the target when newInstance() is called, so property-only and parameter-only attributes are fine.
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY)]
class WithCast6037 { public function __construct(public string $c) {} }

#[Attribute(Attribute::TARGET_PROPERTY)]
class PropOnly6037 {}

#[Attribute(Attribute::TARGET_PARAMETER)]
class ParamOnly6037 { public function __construct(public string $t = '') {} }

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
class Both6037 {}

#[Attribute(Attribute::TARGET_CLASS)]
class ClassOnly6037 {}

#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
class MethodOnly6037 {}

class Data6037 {
    public function __construct(
        #[WithCast6037('x')] public string $a,
        #[PropOnly6037] public string $b,
        #[ParamOnly6037('y')] private iterable $c,
        #[Both6037] public readonly string $d,
        #[ClassOnly6037] public string $e,  // should warn: supports neither target
        #[MethodOnly6037] protected string $f,  // should warn
        #[PropOnly6037] string $notPromoted,  // should warn: not a property
        #[ParamOnly6037] string $notPromoted2,
    ) {
        var_dump($this->c, $notPromoted, $notPromoted2);
    }
}
