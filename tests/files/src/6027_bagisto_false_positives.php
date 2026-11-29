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

// parent::method() with template types of the method itself, resolved from the arguments

/** @template T */
class IdBase6027 {
    /**
     * @template U
     * @param U $x
     * @return U
     */
    public function identity($x) { return $x; }
    /**
     * @template U
     * @param U $x
     * @return list<U>
     */
    public static function wrapStatic($x): array { return [$x]; }
    /** @return T */
    public function get() { throw new Exception(); }
}

/**
 * @template T
 * @extends IdBase6027<list<T>>
 */
class IdListChild6027 extends IdBase6027 {
    /** @param T $x @return T */
    public function viaParent($x) {
        $r = parent::identity($x);
        '@phan-debug-var $r';  // T, not list<T>
        return $r;
    }
    /** @param T $x @return list<T> */
    public function viaParentStatic($x): array {
        $r = parent::wrapStatic($x);
        '@phan-debug-var $r';  // a list of T (the static method is not changed)
        return $r;
    }
    /** @return list<T> */
    public function get() { return parent::get(); }
}

/**
 * @template T
 * @extends IdBase6027<int>
 */
class IdIntChild6027 extends IdBase6027 {
    /** @param T $x @return T */
    public function viaParent($x) {
        $r = parent::identity($x);
        '@phan-debug-var $r';  // T, not int
        return $r;
    }
    /** @return string */
    public function get() { return parent::get(); }  // still reported: parent::get() is int
    public function wrongIdentity(int $x): string { return parent::identity($x); }  // still reported: int
}

// parent::method(...) of a method whose parameter (and not return) type has a template type of the parent

/** @template T */
class ConsumerBase6027 {
    /** @param T $x */
    public function consume($x): void {}
}

/** @extends ConsumerBase6027<int> */
class IntConsumer6027 extends ConsumerBase6027 {
    public function consume($x): void {
        $f = parent::consume(...);
        '@phan-debug-var $f';  // Closure(int):void
        $f('not int');  // still reported
        parent::consume('not int');  // still reported
    }
}

/**
 * @template T
 * @extends ConsumerBase6027<list<T>>
 */
class ListConsumer6027 extends ConsumerBase6027 {
    public function consume($x): void {
        $f = parent::consume(...);
        '@phan-debug-var $f';  // Closure(list<T>):void
        $f([]);
    }
}

// parent::method() when the template type that `(at)extends` gives has the name of a template type of the method:
// the parent's template types are not substituted (as on v6), so that the class's U is not resolved as the method's U

/** @template T */
class PairBase6027 {
    /**
     * @template U
     * @param U $x
     * @return array{value:T,arg:U}
     */
    public function pair($x): array { throw new Exception(); }
}

/**
 * @template U
 * @extends PairBase6027<U>
 */
class PairChild6027 extends PairBase6027 {
    public function usePair(): void {
        $r = parent::pair(1);
        '@phan-debug-var $r';  // array{value:T,arg:1}, not array{value:1,arg:1}
        echo count($r);
    }
}

// 2. A quoted default value with a comma in an @method annotation

/**
 * @method static string groupConcat(string $column, string $separator = ',', bool $distinct = false)
 * @method string quoted(string $a = "x,\"y", int $b = 1)
 * @method string withArray(array $a = ['k' => 'v,w'], int $b = 3)
 * @method string closeParen(string $separator = ',)', int $b = 1)
 * @method string openParen(string $separator = ',(', int $b = 1)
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
    echo $g->closeParen(',', 2);
    echo $g->openParen(',', 2);
    echo $g->closeParen(',', 2, 3);  // still reported: too many arguments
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
