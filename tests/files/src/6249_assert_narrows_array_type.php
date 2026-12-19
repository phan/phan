<?php

namespace NS6249;

// (at)psalm-assert and (at)phpstan-assert of an iterable<T> or a generic array on an array keep the kind of array
// and give it the asserted element type. (at)phan-assert still replaces the type.

class Foo {
    public function name(): string { return 'foo'; }
}

/** @psalm-assert non-empty-list $value */
function assertNonEmptyList(mixed $value): void {}
/** @psalm-assert non-empty-array $value */
function assertNonEmptyArray(mixed $value): void {}
/** @psalm-assert list $value */
function assertList(mixed $value): void {}
/** @psalm-assert iterable<\stdClass> $value */
function assertAllStdClass(mixed $value): void {}
/** @psalm-assert iterable<string> $value */
function assertAllString(mixed $value): void {}
/** @psalm-assert iterable<int|string> $value */
function assertAllIntOrString(mixed $value): void {}
/** @psalm-assert iterable<string,\stdClass> $value */
function assertStringKeysStdClass(mixed $value): void {}
/** @psalm-assert callable $value */
function assertCallable(mixed $value): void {}
/** @psalm-assert string $value */
function assertString(mixed $value): void {}
/** @phpstan-assert iterable<\stdClass> $value */
function phpstanAssertAllStdClass(mixed $value): void {}
/** @psalm-assert-if-true iterable<\stdClass> $value */
function isAllStdClass(mixed $value): bool { return \is_iterable($value); }
/** @phan-assert iterable<string> $value */
function phanAssertAllString(mixed $value): void {}

/** @param list<mixed> $items */
function fromDeclaredArray(array $items): int {
    assertAllStdClass($items);
    '@phan-debug-var $items';
    return \count($items);
}

function fromEarlierAssertion(mixed $items): int {
    assertNonEmptyList($items);
    assertAllStdClass($items);
    '@phan-debug-var $items';
    return \count($items);
}

/** @param non-empty-list<mixed> $a */
function nonEmptyListOfMixed(array $a): \stdClass {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return $a[0];
}

/** @param mixed[] $a */
function arrayOfMixed(array $a): array {
    assertAllString($a);
    '@phan-debug-var $a';
    return \array_values($a);
}

/** @param array<string,mixed> $a */
function stringKeysToString(array $a): array {
    assertAllString($a);
    '@phan-debug-var $a';
    return $a;
}

/** @param object[] $a */
function arrayOfObject(array $a): int {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param ?list<mixed> $a */
function nullableList(?array $a): int {
    assertAllString($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param string[] $a */
function contradictingElementType(array $a): array {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return \array_values($a);
}

/** @param list<Foo> $a */
function listOfFooToNonEmptyList(array $a): string {
    assertNonEmptyList($a);
    '@phan-debug-var $a';
    return $a[0]->name();
}

/** @param Foo[] $a */
function arrayOfFooToNonEmptyArray(array $a): int {
    assertNonEmptyArray($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param Foo[] $a */
function arrayOfFooToList(array $a): string {
    assertList($a);
    '@phan-debug-var $a';
    return isset($a[0]) ? $a[0]->name() : '';
}

/** @param array<string,mixed> $a */
function stringKeysToNonEmptyArray(array $a): array {
    assertNonEmptyArray($a);
    '@phan-debug-var $a';
    return $a;
}

function plainArrayIsKept(array $a): array {
    assertAllString($a);
    '@phan-debug-var $a';
    return \array_values($a);
}

/** @param list<mixed> $a */
function intOrStringElements(array $a): int {
    assertAllIntOrString($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param list<mixed> $a */
function contradictingKeyType(array $a): int {
    assertStringKeysStdClass($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param list<mixed>|string $a */
function arrayOrString(array|string $a): int {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param array{a:int} $a */
function arrayShapeIsKept(array $a): int {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return $a['a'];
}

function arrayObjectIsKept(\ArrayObject $a): int {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return $a->count();
}

/** @param list<\stdClass> $a */
function sameTypeIsKept(array $a): int {
    assertAllStdClass($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param list<mixed> $a */
function withPhpstanAssert(array $a): int {
    phpstanAssertAllStdClass($a);
    '@phan-debug-var $a';
    return \count($a);
}

/** @param list<mixed> $a */
function withAssertIfTrue(array $a): int {
    if (isAllStdClass($a)) {
        '@phan-debug-var $a';
        return \count($a);
    }
    return 0;
}

final class Holder {
    /** @var list<mixed> */
    private array $items = [];

    /** @psalm-assert-if-true iterable<\stdClass> $this->items */
    public function hasStdClassItems(): bool { return true; }

    public function countItems(): int {
        if (!$this->hasStdClassItems()) {
            return 0;
        }
        $items = $this->items;
        '@phan-debug-var $items';
        return \count($this->items) + \count($items);
    }
}

function stringToCallable(string $s): int {
    assertCallable($s);
    '@phan-debug-var $s';
    return \strlen($s);
}

function countableIsAlsoTraversable(\Countable $c): int {
    assertAllStdClass($c);
    '@phan-debug-var $c';
    foreach ($c as $v) {
        echo \get_class($v);
    }
    return \count($c) + $c->count();
}

/** @param list<mixed> $a */
function phanAssertReplacesType(array $a): void {
    phanAssertAllString($a);
    '@phan-debug-var $a';
}

/** @param list<Foo> $a */
function elementTypeIsChecked(array $a): void {
    assertNonEmptyList($a);
    $a[0]->missing();
}

// The assertion is trusted over a declared type that it contradicts.
function declaredIntToString(int $x): int {
    assertString($x);
    '@phan-debug-var $x';
    return \strlen($x);
}

function assignedNullToString(): int {
    $x = null;
    assertString($x);
    '@phan-debug-var $x';
    return \strlen($x);
}

/** @param int $x */
function stringWithinRealType(int|string $x): int {
    assertString($x);
    '@phan-debug-var $x';
    return \strlen($x);
}

function countableOrIntIsTraversableCountable(\Countable|int $c): int {
    assertAllStdClass($c);
    '@phan-debug-var $c';
    return $c->count();
}

function nullableCountableIsTraversableCountable(?\Countable $c): int {
    assertAllStdClass($c);
    '@phan-debug-var $c';
    return $c->count();
}

/** @param \Countable $c */
function phpdocCountableIsReplaced($c): void {
    assertAllStdClass($c);
    '@phan-debug-var $c';
}

function takesIterable(iterable $i): int {
    return \is_array($i) ? \count($i) : 0;
}

function countableIsIterable(\Countable $c): int {
    assertAllStdClass($c);
    foreach ($c as $e) {
        '@phan-debug-var $e';
        echo \get_class($e);
    }
    $c->missing();
    return takesIterable($c) + $c->count();
}

function classIsTraversable(Foo $f): string {
    assertAllStdClass($f);
    '@phan-debug-var $f';
    foreach ($f as $e) {
        echo \get_class($e);
    }
    return $f->name();
}

final class Bag implements \Countable {
    public function count(): int { return 0; }
}

// An object of a final class that is not a Traversable cannot be iterable: the assertion is trusted.
function finalNonTraversableIsReplaced(Bag $b): int {
    assertAllStdClass($b);
    '@phan-debug-var $b';
    return takesIterable($b);
}

function takesCallable(callable $c): void {}

// \Countable has no callable subtype, so the string is not narrowed to `callable-string` either: the \Countable would be missing
// from the type but not from the real type, and `$x()` after an `is_string()` check would see it.
function stringOrCountableToCallable(string|\Countable $x): void {
    assertCallable($x);
    '@phan-debug-var $x';
    if (!\is_string($x)) {
        echo "not a string\n";
    }
    $x();
}

// The same for a final class without __invoke(), which has no callable subtype either.
function stringOrFinalToCallable(string|Bag $x): void {
    assertCallable($x);
    '@phan-debug-var $x';
    if (!\is_string($x)) {
        echo "not a string\n";
    }
    $x();
}

// And for iterable.
function stringOrIterableToCallable(string|iterable $x): void {
    assertCallable($x);
    '@phan-debug-var $x';
    if (!\is_string($x)) {
        takesCallable($x);
    }
}

// Each part has a callable subtype.
function stringOrObjectToCallable(string|object $x): int {
    assertCallable($x);
    '@phan-debug-var $x';
    if (\is_string($x)) {
        return \strlen($x);
    }
    $x();
    return 0;
}

/** @psalm-assert callable|iterable<\stdClass> $value */
function assertCallableOrAllStdClass(mixed $value): void {}

// When the callable subtypes are not used and all that is left comes from the object rule, the asserted `callable` is kept.
// Without it, a \Countable that is not a string would not be accepted as a callable.
function stringOrCountableToCallableOrIterable(string|\Countable $x): void {
    assertCallableOrAllStdClass($x);
    '@phan-debug-var $x';
    if (!\is_string($x)) {
        takesCallable($x);
    }
}

// The `callable` is kept only where nothing else relates to the asserted type: the \Closure is a callable, so nothing is added for the \Countable
// and its use as a callable is reported, as it is for a plain `callable` assertion.
function closureOrCountableToCallableOrIterable(\Closure|\Countable $x): void {
    assertCallableOrAllStdClass($x);
    '@phan-debug-var $x';
    if (!($x instanceof \Closure)) {
        takesCallable($x);
    }
}

// Neither a float nor an array with string keys can be callable: no `callable` is added.
/** @param float|array<string,int> $x */
function nothingCallableToCallableOrIterable(float|array $x): void {
    assertCallableOrAllStdClass($x);
    '@phan-debug-var $x';
    takesCallable($x);
}
