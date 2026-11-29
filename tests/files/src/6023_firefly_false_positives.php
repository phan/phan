<?php
// A: a variadic parameter whose type is a template type of the class

/**
 * @template TKey of array-key
 * @template TValue
 */
class Coll6023 {
    /** @param iterable<TKey, TValue>|null $items */
    public function __construct($items = []) { var_dump($items); }
    /**
     * @param TValue ...$values
     * @return static
     */
    public function push(...$values) { var_dump($values); return $this; }
}
function push_object6023(object $x): void {
    (new Coll6023())->push($x);  // no warning: TValue is unknown
}
/** @param Coll6023<int,int> $c */
function push_wrong6023(Coll6023 $c): void {
    $c->push('x');  // still warns: TValue is int
}

// B: (at)method tags on an interface are documentation
interface Access6023 { public function check(int $role): bool; }
/**
 * @method check(int $role)
 * @method other(int $x)
 */
interface Repo6023 {}
class Impl6023 implements Repo6023, Access6023 {
    public function check(int $role): bool { return $role > 0; }
}
/**
 * @method int count(int $x)
 */
interface Counted6023 {}
class CountedImpl6023 implements Counted6023 {
    public function count(int $x): string { return (string)$x; }  // warns: the tag says count() returns int
}
// (at)mixin on an interface (Laravel's Illuminate\Contracts\Database\Query\Builder)
class MixedIn6023 {
    public function q(): int { return 1; }
    public function r(): int { return 2; }
}
/** @mixin MixedIn6023 */
interface Contract6023 {}
class ContractImpl6023 implements Contract6023 {}
/** @mixin MixedIn6023 */
class MixinParent6023 {}
class MixinChild6023 extends MixinParent6023 {
    public function q(): string { return 'x'; }  // warns (PHPDoc issue): the mixin's q() returns int
    protected function r(): int { return 2; }
}
class WithRealCount6023 {
    public function count(int $x): int { return $x; }
}
/**
 * @method string count(int $x)
 */
class TagOverridesReal6023 extends WithRealCount6023 {}  // warns: the tag says count() returns string
interface Real6023 { public function run(int $x): void; }
abstract class AbstractBase6023 { abstract public function todo(): void; }
class BadImpl6023 extends AbstractBase6023 implements Real6023 {  // still warns: todo() is not implemented
    public function run(string $x): void { var_dump($x); }  // still warns: incompatible with Real6023::run()
}

// C: ordering comparison of objects with null
function compare_nullable6023(?\DateTime $a, int $i, array $arr): void {
    $b = rand(0, 1) ? new \DateTime() : null;
    if ($a > $b) { echo 1; }
    if ($b > $a) { echo 2; }
    if ($b > null) { echo 3; }
    if ($a > $i) { echo 4; }  // still warns
    if ($arr < $b) { echo 5; }  // still warns
}

// D: a mismatch with literal types of a parameter
enum Dir6023: string { case Asc = 'asc'; }
class Q6023 {
    /** @param Dir6023|'asc'|'desc' $direction */
    public function orderBy(string $col, $direction = 'asc'): static { var_dump($col, $direction); return $this; }
    /** @param 'a'|'b'|int $x */
    public function other($x): void { var_dump($x); }
}
function order6023(Q6023 $q, float $f): void {
    $q->orderBy('c', 'DESC');
    $q->orderBy('c', 'asc');
    $q->other($f);
}

// B (review): a real abstract method with the same name as an (at)method tag must still be implemented, in either order
/** @method void run6023() */
interface DocRun6023 {}
interface RealRun6023 { public function run6023(): void; }
class DocFirst6023 implements DocRun6023, RealRun6023 {}  // warns
class RealFirst6023 implements RealRun6023, DocRun6023 {}  // warns
class RunBase6023 { public function run6023(): void {} }
class Implemented6023 extends RunBase6023 implements DocRun6023, RealRun6023 {}

// B (review): a phpdoc parameter type that is incompatible with the (at)method tag it overrides
/** @method f6023(int $x) */
class DocParent6023 {}
class DocChild6023 extends DocParent6023 {
    /** @param string $x */
    public function f6023($x) { var_dump($x); }  // warns
}

// B (review): an (at)method tag with a return type incompatible with the phpdoc return type of a method with a real return type
class Foo6023 {}
class Bar6023 {}
class GetParent6023 {
    /** @return Foo6023 */
    public function get6023(): object { return new Foo6023(); }
}
/** @method Bar6023 get6023() */
class GetChild6023 extends GetParent6023 {}  // warns

// B (review 2): a phpdoc parameter type incompatible with an (at)method tag, when the real type is compatible
class A6023 {}
class B6023 {}
/**
 * @method f2_6023(int $x)
 * @method g2_6023(A6023 $x)
 * @method h2_6023(int ...$x)
 */
class DocParent2_6023 {}
class DocChild2_6023 extends DocParent2_6023 {
    /** @param string $x */
    public function f2_6023(int|string $x) { var_dump($x); }  // warns
    /** @param B6023 $x */
    public function g2_6023(object $x) { var_dump($x); }  // warns
    /** @param string ...$x */
    public function h2_6023(...$x) { var_dump($x); }  // warns
}

// B (review 3): a private method of an ancestor does not implement an abstract method
class PrivateF6023 { private function pf6023(): void {} }
abstract class AbstractF6023 extends PrivateF6023 { abstract public function pf6023(): void; }
/** @method void pf6023() */
interface DocPF6023 {}
class MissingF6023 extends AbstractF6023 implements DocPF6023 {}  // warns

// A method of a trait that the class that uses it declares again as abstract, or leaves out with insteadof,
// is not an implementation: the class below it still has to implement the method.
trait GoesT6023 {
    public function go(): void {
    }
}
trait AbstractGoU6023 {
    abstract public function go(): void;
}
/** @method void go() */
interface DocGo6023 {
}
interface RealGo6023 {
    public function go(): void;
}
abstract class Redeclares6023 {
    use GoesT6023;
    abstract public function go(): void;
}
class MissingRedeclared6023 extends Redeclares6023 implements DocGo6023 {
}
abstract class Excludes6023 {
    use GoesT6023, AbstractGoU6023 {
        AbstractGoU6023::go insteadof GoesT6023;
    }
}
class MissingExcluded6023 extends Excludes6023 implements DocGo6023 {
}
// The method of the trait is the one that the parent class has: nothing is missing
abstract class UsesGoes6023 {
    use GoesT6023;
}
class HasGo6023 extends UsesGoes6023 implements DocGo6023, RealGo6023 {
}

// An abstract method of a trait that the class uses itself, next to a @method tag of an interface
trait AbstractStop6023 {
    abstract public function stop(): void;
}
trait Stops6023 {
    public function stop(): void {
    }
}
/** @method void stop() */
interface DocStop6023 {
}
abstract class ParentStops6023 {
    public function stop(): void {
    }
}
class MissingStop6023 implements DocStop6023 {
    use AbstractStop6023;
}
// Implemented by another trait, by a parent class, or by the class
class TraitStops6023 implements DocStop6023 {
    use AbstractStop6023, Stops6023;
}
class InheritsStop6023 extends ParentStops6023 implements DocStop6023 {
    use AbstractStop6023;
}
class DeclaresStop6023 implements DocStop6023 {
    use AbstractStop6023;
    public function stop(): void {
    }
}
// The class itself leaves out the method of the trait that has a body: the abstract one is left
class MissingExcludedHere6023 implements DocGo6023 {
    use GoesT6023, AbstractGoU6023 {
        AbstractGoU6023::go insteadof GoesT6023;
    }
}
// The other way around: the method with a body is the one that stays
class KeepsGoes6023 implements DocGo6023 {
    use GoesT6023, AbstractGoU6023 {
        GoesT6023::go insteadof AbstractGoU6023;
    }
}
// The abstract method of a trait that the parent class uses, where a @method tag stands in its place in the parent class
abstract class ParentUsesStop6023 implements DocStop6023 {
    use AbstractStop6023;
}
class MissingParentStop6023 extends ParentUsesStop6023 {
}
abstract class ParentHasStop6023 implements DocStop6023 {
    use Stops6023;
}
class InheritsTraitStop6023 extends ParentHasStop6023 {
}
// The abstract method of a trait taken under the name of the @method tag
trait AbstractHalt6023 {
    abstract public function halt(): void;
}
class MissingAlias6023 implements DocStop6023 {
    use AbstractHalt6023 { halt as stop; }
    public function halt(): void {}
}
class DeclaresAlias6023 implements DocStop6023 {
    use AbstractHalt6023 { halt as stop; }
    public function halt(): void {}
    public function stop(): void {}
}
