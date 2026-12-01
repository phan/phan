<?php
// Conditional return types (https://github.com/phan/phan/issues/5574)
// @phan-file-suppress PhanUnusedVariable

namespace NS5938;

class HigherOrderMessage { public function foo(): int { return 1; } }
class VerificationDirector { public function bar(): int { return 1; } }

interface MockI {
    /**
     * @param null|string $method
     * @return ($method is null ? HigherOrderMessage : VerificationDirector)
     */
    public function shouldHaveReceived($method = null, $args = null);
}

/** Implements the interface without its own @return: inherits the conditional. */
class MockImpl implements MockI {
    public function shouldHaveReceived($method = null, $args = null) {
        return $method === null ? new HigherOrderMessage() : new VerificationDirector();
    }
}

/** Renames the parameter: the inherited conditional is renamed by position. */
class MockRenamed implements MockI {
    public function shouldHaveReceived($name = null, $extra = null) {
        return $name === null ? new HigherOrderMessage() : new VerificationDirector();
    }
}

function testMockery(MockI $m, MockImpl $impl, MockRenamed $renamed, ?string $maybe, array $list) {
    $a = $m->shouldHaveReceived();
    '@phan-debug-var $a';
    $a->foo();
    $b = $m->shouldHaveReceived('x');
    '@phan-debug-var $b';
    $b->bar();
    $b->foo();  // should warn
    $c = $m->shouldHaveReceived(null);
    '@phan-debug-var $c';
    $d = $m->shouldHaveReceived($maybe);
    '@phan-debug-var $d';
    $e = $m->shouldHaveReceived(...$list);
    '@phan-debug-var $e';
    $f = $m->shouldHaveReceived(args: [1]);
    '@phan-debug-var $f';
    $g = $m->shouldHaveReceived(args: [1], method: 'x');
    '@phan-debug-var $g';
    $h = $impl->shouldHaveReceived('x');
    '@phan-debug-var $h';
    $i = $renamed->shouldHaveReceived();
    '@phan-debug-var $i';
    $j = $renamed->shouldHaveReceived('x');
    '@phan-debug-var $j';
    $k = $m->shouldHaveReceived(...);
    '@phan-debug-var $k';
    // Any call that doesn't throw passes 'x' for $method (an unpacked 'method' would be an error).
    $l = $m->shouldHaveReceived(...$list, method: 'x');
    '@phan-debug-var $l';
    // ... but the unpacked array may still fill $args.
    $n = $m->shouldHaveReceived(...$list, args: [1]);
    '@phan-debug-var $n';
}

/**
 * @param string $x
 * @return ($x is 'foo' ? int : string)
 */
function literalCondition(string $x) { return $x === 'foo' ? 1 : 'x'; }

/**
 * @return ($flag is true ? int : string)
 */
function boolCondition(bool $flag) { return $flag ? 1 : 'x'; }

/**
 * @return ($x is not int ? string : float)
 */
function negated(int|float|string $x) { return is_int($x) ? 1.5 : 'x'; }

/**
 * @return ($a is null ? int : ($b is string ? float : bool))
 */
function nested(?int $a, string|int $b) { return $a === null ? 1 : (is_string($b) ? 1.5 : true); }

/**
 * @return ($x is int ? int : float)
 */
function scalarCondition(int|float $x) { return $x; }

function testFunctions(string $s, bool $bool, int|float|string $ifs, ?int $maybe_int, string|int $si, int|float $num) {
    $a = literalCondition('foo');
    '@phan-debug-var $a';
    $b = literalCondition('bar');
    '@phan-debug-var $b';
    $c = literalCondition($s);
    '@phan-debug-var $c';
    $d = boolCondition(true);
    '@phan-debug-var $d';
    $e = boolCondition(false);
    '@phan-debug-var $e';
    $f = boolCondition($bool);
    '@phan-debug-var $f';
    $g = negated(1);
    '@phan-debug-var $g';
    $h = negated('s');
    '@phan-debug-var $h';
    $i = negated($ifs);
    '@phan-debug-var $i';
    $j = nested(null, 's');
    '@phan-debug-var $j';
    $k = nested(1, 's');
    '@phan-debug-var $k';
    $l = nested(1, 2);
    '@phan-debug-var $l';
    $m = nested($maybe_int, $si);
    '@phan-debug-var $m';
    $n = scalarCondition(1.5);
    '@phan-debug-var $n';
    $o = scalarCondition($num);
    '@phan-debug-var $o';
}

/**
 * @template T
 * @param T|null $x
 * @return ($x is null ? int : T)
 */
function templated($x) { return $x ?? 1; }

/**
 * @template T
 */
class Box {
    /** @param T $value */
    public function __construct(private $value) {}

    /**
     * @return ($default is null ? ?T : T)
     */
    public function getOr($default = null) { return $this->value ?? $default; }

    /**
     * @return ($copy is true ? static : self<T>)
     */
    public function maybeCopy(bool $copy = false) { return $copy ? clone $this : $this; }
}
/** @extends Box<int> */
class IntBox extends Box {}

/**
 * @template T
 * @param T $a
 * @param mixed $b
 * @return ($b is T ? T : null)
 */
function sameType($a, $b) { return $a === $b ? $a : null; }

/**
 * The template is only used in the condition.
 * @template T
 * @param T $a
 * @param mixed $b
 * @return ($b is T ? int : string)
 */
function isSameType($a, $b) { return $a === $b ? 1 : 'x'; }

/**
 * @template T
 * @param T $seed
 * @param ?string $flag
 * @return ($flag is null ? T : string)
 */
function templatedWithDefault($seed, $flag = null) { return $flag === null ? $seed : 'x'; }

/**
 * @param list<string> $strings
 * @param list<?string> $maybe_strings
 */
function testTemplates(\stdClass $obj, Box $generic, string $s, mixed $mixed, array $strings, array $maybe_strings) {
    $ta = sameType($s, $s);
    '@phan-debug-var $ta';
    $tb = sameType($s, 1);
    '@phan-debug-var $tb';
    $tc = sameType($s, $mixed);
    '@phan-debug-var $tc';
    // Unpacking: $maybe_strings may be empty (default flag => T) or not (string), so the result must keep both branches
    $td = templatedWithDefault(1, ...$maybe_strings);
    '@phan-debug-var $td';
    $te = templatedWithDefault(1);
    '@phan-debug-var $te';
    $tf = templatedWithDefault(1, 'f');
    '@phan-debug-var $tf';
    $tg = templated(...$strings);
    '@phan-debug-var $tg';
    $th = isSameType($s, $s);
    '@phan-debug-var $th';
    $ti = isSameType($s, 1);
    '@phan-debug-var $ti';
    $tj = isSameType($s, $mixed);
    '@phan-debug-var $tj';
    $a = templated(null);
    '@phan-debug-var $a';
    $b = templated($obj);
    '@phan-debug-var $b';
    $box = new Box('str');
    $c = $box->getOr();
    '@phan-debug-var $c';
    $d = $box->getOr('dflt');
    '@phan-debug-var $d';
    $e = $box->maybeCopy(true);
    '@phan-debug-var $e';
    $f = $box->maybeCopy();
    '@phan-debug-var $f';
    $g = (new IntBox(1))->maybeCopy(true);
    '@phan-debug-var $g';
}

/**
 * @return (A|B)
 */
function parenthesizedUnionStillWorks() { return rand() ? new A() : new B(); }
class A {}
class B {}

/**
 * @return ($nope is null ? int : string)
 */
function unknownParam(int $x) { return $x ? 1 : 'x'; }

/**
 * @return A|B
 * @psalm-return ($x is null ? A : B)
 */
function mergedReturnLines(?int $x) { return $x === null ? new A() : new B(); }

/**
 * A condition on a template type: inside the function, T is not known, so `$x` is not the type of either branch.
 * @template T
 * @param T $x
 * @return (T is int ? int : string)
 */
function templateCondition($x) { return $x; }

/**
 * @return int|string
 * @phan-return ($x is null ? int : string)
 */
function phanReturnOverride(?int $x) { return $x === null ? 1 : 'x'; }

class Factory {
    /**
     * @return ($x is null ? static : int)
     */
    public static function make(?int $x) { return $x === null ? new static() : $x; }
}
class SubFactory extends Factory {}

/**
 * @param class-string<SubFactory> $cls
 */
function testStaticCalls(string $cls, ?int $maybe) {
    $a = $cls::make(null);
    '@phan-debug-var $a';
    $b = $cls::make(1);
    '@phan-debug-var $b';
    $c = SubFactory::make(null);
    '@phan-debug-var $c';
    $d = Factory::make($maybe);
    '@phan-debug-var $d';
    $e = phanReturnOverride(null);
    '@phan-debug-var $e';
    $f = phanReturnOverride(2);
    '@phan-debug-var $f';
    $g = call_user_func_array('\\NS5938\\literalCondition', ['foo']);
    '@phan-debug-var $g';
    // Named arguments through call_user_func_array: positions are unknown, so both branches are kept.
    // @phan-suppress-next-line PhanTypeMismatchArgumentInternal
    $h = call_user_func_array('\\NS5938\\literalCondition', ['x' => 'foo']);
    '@phan-debug-var $h';
    $i = call_user_func('\\NS5938\\literalCondition', 'foo');
    '@phan-debug-var $i';
}

class Sig {
    /**
     * The real return type wins over an incompatible branch (like it does for a plain @return).
     * @return ($x is null ? int : string)
     */
    public function narrowedBySignature(?int $x): int { return 1; }

    /**
     * @return ($x is null ? static : int)
     */
    public function staticSig(?int $x): static { return $this; }

    /**
     * @return ($x is null ? static : self)
     */
    public function selfSig(?int $x): self { return $this; }
}
class SubSig extends Sig {}

function testSignatureCompat(SubSig $s, ?int $maybe) {
    $a = $s->narrowedBySignature(null);
    '@phan-debug-var $a';
    $b = $s->narrowedBySignature(1);
    '@phan-debug-var $b';
    $c = $s->staticSig(null);
    '@phan-debug-var $c';
    $d = $s->staticSig(1);
    '@phan-debug-var $d';
    $e = $s->selfSig(null);
    '@phan-debug-var $e';
    $f = $s->selfSig(1);
    '@phan-debug-var $f';
    $g = $s->selfSig($maybe);
    '@phan-debug-var $g';
}

/**
 * @return ($x is callable ? int : string)
 */
function callableCondition($x) { return is_callable($x) ? 1 : 'x'; }

class Invokable { public function __invoke(): void {} }

/**
 * @param list<string> $strings
 * @param callable-string $callable_string
 */
function testCallableCondition(string $s, array $strings, $callable_string, Invokable $invokable, ?\Closure $maybe_closure, int $key) {
    $a = callableCondition(static function (): int { return 1; });
    '@phan-debug-var $a';
    $b = callableCondition($invokable);
    '@phan-debug-var $b';
    $c = callableCondition($callable_string);
    '@phan-debug-var $c';
    $d = callableCondition(1);
    '@phan-debug-var $d';
    $e = callableCondition(false);
    '@phan-debug-var $e';
    // A string literal that can't name a function or method is known to be non-callable.
    $f = callableCondition('not callable');
    '@phan-debug-var $f';
    // Any other string or array may or may not be callable at runtime.
    $g = callableCondition('strlen');
    '@phan-debug-var $g';
    $h = callableCondition($s);
    '@phan-debug-var $h';
    $i = callableCondition($strings);
    '@phan-debug-var $i';
    $j = callableCondition($maybe_closure);
    '@phan-debug-var $j';
    // Integer keys are positional (in array order); other keys make the positions unknown.
    $k = call_user_func_array('\\NS5938\\literalCondition', [0 => 'foo']);
    '@phan-debug-var $k';
    // @phan-suppress-next-line PhanTypeMismatchArgumentInternal
    $l = call_user_func_array('\\NS5938\\literalCondition', [$key => 'foo']);
    '@phan-debug-var $l';
}

/**
 * @return ($x is callable-string ? int : string)
 */
function callableStringCondition($x) { return is_callable($x) ? 1 : 'x'; }

/**
 * @param callable-string $callable_string
 * @param callable-array $callable_array
 */
function testSpecificCallableCondition(string $s, $callable_string, $callable_array, Invokable $invokable, \Closure $closure) {
    $a = callableStringCondition($callable_string);
    '@phan-debug-var $a';
    // A Closure (or a callable array, or an invokable object) can never be a callable-string.
    $b = callableStringCondition($closure);
    '@phan-debug-var $b';
    $c = callableStringCondition($callable_array);
    '@phan-debug-var $c';
    $d = callableStringCondition($invokable);
    '@phan-debug-var $d';
    $e = callableStringCondition($s);
    '@phan-debug-var $e';
    $f = callableStringCondition('not callable');
    '@phan-debug-var $f';
}

/**
 * The issue is reported on the line of the conditional annotation, not the plain @return before it.
 * @return int|string
 * @psalm-return ($nope is null ? int : string)
 */
function unknownParamOnSecondLine(int $x) { return $x ? 1 : 'x'; }

/**
 * `false` is only in the plain annotation, so it is possible for every call.
 * @return A|B|false
 * @psalm-return ($x is null ? A : B)
 */
function mergedReturnLinesWithExtra(?int $x) { return $x === null ? new A() : ($x > 0 ? new B() : false); }

interface ExtraI {
    /**
     * @return A|B|false
     * @psalm-return ($x is null ? A : B)
     */
    public function extra(?int $x);
}
class ExtraImpl implements ExtraI {
    public function extra(?int $x) { return $x === null ? new A() : ($x > 0 ? new B() : false); }
}
trait ExtraTrait {
    /**
     * @return A|B|false
     * @psalm-return ($x is null ? A : B)
     */
    public function viaTrait(?int $x) { return $x === null ? new A() : ($x > 0 ? new B() : false); }
}
class UsesExtraTrait { use ExtraTrait; }

/**
 * A nested condition on the same parameter only sees what reaches its branch.
 * @return ($x is int ? A : ($x is string ? B : C))
 */
function nestedSameParam(int|string|float $x) { return is_int($x) ? new A() : (is_string($x) ? new B() : new C()); }
class C {}

function testExtrasAndNestedNarrowing(ExtraImpl $impl, UsesExtraTrait $uses, int|string $int_or_string, int|string|float $any, string $s) {
    $a = $impl->extra(null);
    '@phan-debug-var $a';
    $b = $impl->extra(1);
    '@phan-debug-var $b';
    $c = $uses->viaTrait(null);
    '@phan-debug-var $c';
    $d = nestedSameParam($int_or_string);
    '@phan-debug-var $d';
    $e = nestedSameParam($any);
    '@phan-debug-var $e';
    $f = nestedSameParam($s);
    '@phan-debug-var $f';
    $g = nestedSameParam(1.5);
    '@phan-debug-var $g';
}

/**
 * `string` tested with `is non-empty-string` only passes the non-empty-string part on to the nested condition.
 * @return ($x is non-empty-string ? ($x is '' ? A : B) : C)
 */
function nestedNonEmpty(string $x) { return $x !== '' ? new B() : new C(); }

/**
 * @return ($x is negative-int ? A : B)
 */
function negativeCondition(int $x) { return $x < 0 ? new A() : new B(); }

/**
 * Each member of a union condition is intersected with the argument separately.
 * @return ($x is non-empty-string|int ? ($x is '' ? A : B) : C)
 */
function nestedUnionCondition(string|float $x) { return is_string($x) && $x !== '' ? new B() : new C(); }

/**
 * Two conditionals with overlapping types: every type of the second one stays possible.
 * @return ($x is null ? A : B)
 * @psalm-return ($x is null ? B : A)
 */
function twoOverlappingConditionals(?int $x) { return $x === null ? new A() : new B(); }

/**
 * `?string` is split into null and string when it reaches the nested conditions.
 * @return ($x is null ? ($x is string ? A : B) : C)
 */
function nestedNullable(?string $x) { return $x === null ? new B() : new C(); }

/**
 * @return ($x is string ? A : ($x is null ? B : C))
 */
function nestedNullableElse(?string $x) { return $x === null ? new B() : new A(); }

/**
 * Two conditionals on one comment: the first one is kept, the second one's types are always possible.
 * @return ($x is null ? A : B)
 * @psalm-return ($x is null ? C : D)
 */
function twoConditionals(?int $x) { return $x === null ? new A() : new B(); }
class D {}

function testNullableNarrowing(?string $maybe, ?int $maybe_int) {
    $a = nestedNullable($maybe);
    '@phan-debug-var $a';
    $b = nestedNullable(null);
    '@phan-debug-var $b';
    $c = nestedNullable('s');
    '@phan-debug-var $c';
    $d = nestedNullableElse($maybe);
    '@phan-debug-var $d';
    $e = twoConditionals(null);
    '@phan-debug-var $e';
    $f = twoConditionals($maybe_int);
    '@phan-debug-var $f';
    $g = nestedNonEmpty('foo');
    '@phan-debug-var $g';
    $h = twoOverlappingConditionals(null);
    '@phan-debug-var $h';
}

function testPartialOverlap(string $s, int $int) {
    $a = nestedNonEmpty($s);
    '@phan-debug-var $a';
    $b = negativeCondition(5);
    '@phan-debug-var $b';
    $c = negativeCondition(-5);
    '@phan-debug-var $c';
    $d = negativeCondition($int);
    '@phan-debug-var $d';
    $e = nestedUnionCondition($s);
    '@phan-debug-var $e';
    $f = nestedUnionCondition(1.5);
    '@phan-debug-var $f';
}

function testMisc() {
    $a = parenthesizedUnionStillWorks();
    '@phan-debug-var $a';
    $b = mergedReturnLines(null);
    '@phan-debug-var $b';
    $c = mergedReturnLines(1);
    '@phan-debug-var $c';
    $d = unknownParam(1);
    '@phan-debug-var $d';
    $e = mergedReturnLinesWithExtra(null);
    '@phan-debug-var $e';
    $f = mergedReturnLinesWithExtra(1);
    '@phan-debug-var $f';
}

interface CondFirstI {
    /** @return ($x is null ? A : B) */
    public function make(?int $x = null);
}
interface PlainI {
    /** @return A */
    public function make(?int $x = null);
}
/** Inherits from the conditional interface first, then the narrower plain one: the plain type wins. */
class CondThenPlain implements CondFirstI, PlainI {
    public function make(?int $x = null) { return new A(); }
}
/** Same, in the other order. */
class PlainThenCond implements PlainI, CondFirstI {
    public function make(?int $x = null) { return new A(); }
}
interface SameUnionI {
    /** @return A|B */
    public function make(?int $x = null);
}
/** A second interface with the same (flattened) type keeps the inherited conditional. */
class CondThenSameUnion implements CondFirstI, SameUnionI {
    public function make(?int $x = null) { return new A(); }
}

/**
 * @phan-real-return A|B
 * @return ($x is null ? A : B)
 */
function realReturnOverride(?int $x) {
    return $x === null ? new A() : new B();
}

function testInheritanceOrderAndRealReturn(?int $maybe_int) {
    $a = (new CondThenPlain())->make(null);
    '@phan-debug-var $a';
    $b = (new CondThenPlain())->make(1);
    '@phan-debug-var $b';
    $c = (new PlainThenCond())->make(1);
    '@phan-debug-var $c';
    $d = (new CondThenSameUnion())->make(null);
    '@phan-debug-var $d';
    $e = (new CondThenSameUnion())->make(1);
    '@phan-debug-var $e';
    $f = realReturnOverride(null);
    '@phan-debug-var $f';
    $g = realReturnOverride($maybe_int);
    '@phan-debug-var $g';
}
