<?php

namespace TraitHostMembers6171;

// In the body of a trait, a member of $this/self/static that the trait lacks is not reported
// when every class using the trait (directly or through other traits) has it.

trait EveryUserHasIt {
    public function run(): void {
        $this->hostMethod();
        static::hostStatic();
        self::hostStatic();
        echo $this->hostProp;
        echo static::$hostStaticProp;
        echo self::HOST_CONST, static::HOST_CONST;
        $this->hostProp = 'x';
        $this->hostArray['k'] = 1;
        static::$hostStaticProp = 2;
        $f = function (): void {
            $this->hostMethod();
        };
        $f();
        // Still reported: a receiver other than $this, self or static
        $that = $this;
        $that->hostMethod();
    }
}

class DeclaresAll {
    use EveryUserHasIt;
    const HOST_CONST = 1;
    /** @var string */
    public $hostProp = '';
    /** @var array<string,int> */
    public $hostArray = [];
    /** @var int */
    public static $hostStaticProp = 0;
    public function hostMethod(): void {}
    public static function hostStatic(): void {}
}

class BaseWithAll {
    const HOST_CONST = 2;
    /** @var string */
    protected $hostProp = '';
    /** @var array<string,int> */
    protected $hostArray = [];
    /** @var int */
    protected static $hostStaticProp = 0;
    protected function hostMethod(): void {}
    protected static function hostStatic(): void {}
}

class InheritsAll extends BaseWithAll {
    use EveryUserHasIt;
}

// @method, @property and magic handlers count as members.
trait MagicUser {
    public function run(): void {
        $this->annotated();
        $this->viaCall();
        static::viaCallStatic();
        echo $this->annotatedProp, $this->viaGet;
        $this->viaSet = 1;
    }
}

/**
 * @method void annotated()
 * @property int $annotatedProp
 */
class AnnotatedHost {
    use MagicUser;
    public function __call(string $name, array $args): mixed { return null; }
    public static function __callStatic(string $name, array $args): mixed { return null; }
    public function __get(string $name): mixed { return null; }
    public function __set(string $name, mixed $value): void {}
}

// Still reported: one using class lacks the members.
trait OneUserLacksIt {
    public function run(): void {
        $this->onlyInA();
        echo $this->propOnlyInA;
        echo self::CONST_ONLY_IN_A;
        static::$staticOnlyInA = 1;
        $this->propOnlyInA = 2;
    }
}

class HasItA {
    use OneUserLacksIt;
    const CONST_ONLY_IN_A = 1;
    /** @var int */
    public $propOnlyInA = 0;
    /** @var int */
    public static $staticOnlyInA = 0;
    public function onlyInA(): void {}
}

class LacksItB {
    use OneUserLacksIt;
}

// Still reported: no class uses the trait.
trait NoUser {
    public function run(): void {
        $this->nobodyHasThis();
        echo self::NOBODY_CONST;
    }
}

// A trait used through another trait.
trait Inner {
    public function run(): void {
        $this->outerHostMethod();
        echo static::OUTER_HOST_CONST;
    }
}

trait Outer {
    use Inner;
}

class UsesOuter {
    use Outer;
    const OUTER_HOST_CONST = 1;
    public function outerHostMethod(): void {}
}

// Still reported: the abstract using class lacks the member, although its subclass has it.
trait UsedByAbstract {
    public function run(): void {
        $this->onlyInSubclass();
    }
}

abstract class AbstractUser {
    use UsedByAbstract;
}

class ConcreteUser extends AbstractUser {
    public function onlyInSubclass(): void {}
}

// Not suppressed: a static property used as an instance property, and an instance property used as a static property.
trait WrongStaticness {
    public function run(): void {
        echo $this->staticHere;
        echo static::$instanceHere;
    }
}

class StaticnessHost {
    use WrongStaticness;
    /** @var int */
    public static $staticHere = 0;
    /** @var int */
    public $instanceHere = 0;
}

// parent:: is unchanged.
class ParentWithMethod {
    public function parentMethod(): void {}
}

trait UsesParent {
    public function run(): void {
        parent::parentMethod();
    }
}

class ChildUsesParent extends ParentWithMethod {
    use UsesParent;
}

(new DeclaresAll())->run();
(new InheritsAll())->run();
(new AnnotatedHost())->run();
(new HasItA())->run();
(new LacksItB())->run();
(new UsesOuter())->run();
(new ConcreteUser())->run();
(new StaticnessHost())->run();
(new ChildUsesParent())->run();

// A private member that the using class only inherits cannot be used from the trait: still reported.
class PrivateBase6171
{
    private int $inheritedPrivateProp = 1;
    private const INHERITED_PRIVATE_CONST = 1;
    private function inheritedPrivate(): int
    {
        return 1;
    }
    public function touch(): int
    {
        return $this->inheritedPrivate() + $this->inheritedPrivateProp + self::INHERITED_PRIVATE_CONST;
    }
}
trait PrivateOwner6171
{
    private function fromOtherTrait(): int
    {
        return 1;
    }
}
trait UsesPrivate6171
{
    public function run(): int
    {
        return $this->inheritedPrivate() + $this->inheritedPrivateProp + self::INHERITED_PRIVATE_CONST
            + $this->ownPrivate() + $this->fromOtherTrait();
    }
}
class PrivateHost6171 extends PrivateBase6171
{
    use PrivateOwner6171, UsesPrivate6171;
    private function ownPrivate(): int
    {
        return 1;
    }
}

// Restricted magic handlers, static calls from static methods, private members of an ancestor with a magic handler.
/** @phan-forbid-undeclared-magic-methods
 *  @phan-forbid-undeclared-magic-properties */
class F6171 { use T6171; public function __call(string $n, array $a): int { return 1; } public static function __callStatic(string $n, array $a): int { return 1; } public function __get(string $n): int { return 1; } public function inst(): int { return 1; } public static function stat(): int { return 1; } }
trait T6171 {
    public function a(): int { return $this->typo() + self::typo2() + $this->typoProp + self::inst() + self::stat(); } // 3 reports
    public static function s(): int { return self::inst() + self::stat() + static::inst(); } // 2 reports
}
class P6171 { private function hidden(): int { return 1; } private int $hp = 1; }
class G6171 extends P6171 { use U6171; public function __call(string $n, array $a): int { return 1; } public function __get(string $n): int { return 1; } }
trait U6171 {
    public function a(): int { $f = fn() => self::viaCall(); $g = static fn() => self::viaCallBad(); return $this->hidden() + $this->hp + self::viaCall() + $f() + $g(); } // 1 report: viaCallBad
    public static function s(): int { return self::viaCall2(); } // report: no __callStatic
}
class S6171 { use V6171; public function inst(): int { return 1; } public static function __callStatic(string $n, array $a): int { return 1; } }
trait V6171 {
    public static function s(): int { return self::inst() + self::viaCallStatic(); } // inst() is reported: __callStatic is not used for an accessible instance method
}

// A property passed by reference: no report there, and none moved to a later read through another variable.
trait ByRef6171
{
    public function a(): int
    {
        sort($this->items);
        $copy = $this;
        return count($copy->items);
    }
}
class ByRefHost6171
{
    use ByRef6171;
    /** @var list<int> */
    public array $items = [];
}
