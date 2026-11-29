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
