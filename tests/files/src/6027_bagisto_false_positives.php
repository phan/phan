<?php

// 1. A function's template type with the same name as a class's template type
// that has a different variance or bound (Laravel's collect() and Collection)

/**
 * @template TKey of array-key
 * @template-covariant TValue
 */
class Box6027 {
    /** @return Box6027<TKey, TValue> */
    public function selfBox(): Box6027 { return $this; }
    /** @return Box6027<TKey, list<TValue>> */
    public function chunk(): Box6027 { throw new Exception(); }
    /** @return TValue|null */
    public function first() { return null; }
}

/**
 * @template TKey of array-key
 * @template TValue
 * @param iterable<TKey, TValue> $items
 * @return Box6027<TKey, TValue>
 */
function makeBox6027(iterable $items): Box6027 { throw new Exception(); }

/**
 * @template TKey of array-key
 * @template TValue
 * @param iterable<TKey, TValue> $items
 * @return Box6027<TKey, list<TValue>>
 */
function makeChunkedBox6027(iterable $items): Box6027 { throw new Exception(); }

class Foo6027 {}

/** @template T */
class Holder6027 {
    /** @return Holder6027<T> */
    public function self(): Holder6027 { return $this; }
    /** @return T */
    public function get() { throw new Exception(); }
}

/**
 * @template T of Foo6027
 * @param T $x
 * @return Holder6027<T>
 */
function hold6027(Foo6027 $x): Holder6027 { throw new Exception(); }

function useBoxes6027(): void {
    $v = makeBox6027(['a', 'b'])->first();
    echo 'value: ' . $v;
    echo intdiv($v, 2);  // still reported: the type is 'a'|'b'|null
    $c = makeChunkedBox6027([1, 2])->first();
    echo intdiv($c, 2);  // still reported: the type is a list of ints or null
    $h = hold6027(new Foo6027())->get();
    echo strlen($h);  // still reported: the type is Foo6027
}

// The function is declared before the class that it returns

/**
 * @template TKey of array-key
 * @template TValue
 * @param iterable<TKey, TValue> $items
 * @return LaterBox6027<TKey, TValue>
 */
function makeLaterBox6027(iterable $items): LaterBox6027 { throw new Exception(); }

/**
 * @template TKey of array-key
 * @template-covariant TValue
 */
class LaterBox6027 {
    /** @return LaterBox6027<TKey, TValue> */
    public function selfBox(): LaterBox6027 { return $this; }
    /** @return TValue|null */
    public function first() { return null; }
}

function useLaterBox6027(): void {
    echo intdiv(makeLaterBox6027(['a'])->first(), 2);  // still reported: the type is 'a'|null
}

// parent::method() of a class that redeclares the template type of the parent with another variance

/** @template-covariant T */
class Coll6027 {
    /** @return Coll6027<T> */
    public function filter(): Coll6027 { return $this; }
    /** @return T */
    public function one() { throw new Exception(); }
}

/**
 * @template T
 * @extends Coll6027<T>
 */
class SubColl6027 extends Coll6027 {
    /** @return Coll6027<T> */
    public function filter(): Coll6027 { return parent::filter(); }
    /** @return T */
    public function one() { return parent::one(); }
}

/** @extends Coll6027<int> */
class IntColl6027 extends Coll6027 {
    /** @return string */
    public function one() { return parent::one(); }  // still reported: parent::one() is int
}

// 2. A quoted default value with a comma in an @method annotation

/**
 * @method static string groupConcat(string $column, string $separator = ',', bool $distinct = false)
 * @method string quoted(string $a = "x,\"y", int $b = 1)
 * @method string withArray(array $a = ['k' => 'v,w'], int $b = 3)
 */
class Grammar6027 {
    /** @param list<mixed> $a */
    public static function __callStatic(string $n, array $a): string { return ''; }
    /** @param list<mixed> $a */
    public function __call(string $n, array $a): string { return ''; }
}

function useGrammar6027(Grammar6027 $g): void {
    echo Grammar6027::groupConcat('a');
    echo Grammar6027::groupConcat('a', ',', true, 4);  // still reported: too many arguments
    echo $g->quoted('a', 2);
    echo $g->withArray([], 2);
}

// 3. An assignment in empty()

function getDepends6027(): ?string { return $GLOBALS['depends'] ?? null; }

function emptyAssign6027(): string {
    if (empty($depends = getDepends6027())) {
        return '';
    }
    return implode(',', explode(':', $depends));
}

function notEmptyAssign6027(): string {
    if (!empty(($depends = getDepends6027()))) {
        return $depends;
    }
    return '';
}

function emptyAssignStillNullable6027(): string {
    if (empty($depends = getDepends6027())) {
        return strlen($depends) . '';  // still reported: $depends is null or a falsey string here
    }
    return '';
}

// 4. A call of a closure or callable whose signature is not known

function sync6027(?Closure $progress = null): void {
    $progress ??= fn () => null;
    $progress('path', 'skipped');
}

function syncCallable6027(?callable $progress = null): void {
    $progress ??= fn ($a, $b) => null;
    $progress('path');
}

function knownClosure6027(): void {
    $c = fn () => null;
    $c(1);  // still reported: the closure takes no parameters
}
