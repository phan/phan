<?php
// A template that is only used in parameters must not prevent the substitution of the templates used in the return type.
class ArrHelper6045 {
    /**
     * @template TKey
     * @template TValue
     * @template TLastDefault
     * @param iterable<TKey, TValue> $array
     * @param (callable(TValue, TKey): bool)|null $callback
     * @param TLastDefault|(\Closure(): TLastDefault) $default
     * @return TValue|TLastDefault
     */
    public static function last($array, ?callable $callback = null, $default = null) {
        return $default;
    }
}

function test_last_6045(string $s): void {
    $res = ArrHelper6045::last(explode(',', $s));
    echo intdiv($res, 2);  // null|string, TLastDefault comes from the default value
    $r2 = ArrHelper6045::last(explode(',', $s), null, 5);
    '@phan-debug-var $r2';  // 5|string
    $r3 = ArrHelper6045::last([1.5, 2.5], fn(float $v, int $k): bool => $v > $k, false);
    echo intdiv($r3, 2);  // float|false
}

/** @template T */
class Box6045 {
    /** @return T */
    public function get() {
        throw new RuntimeException('unimplemented');
    }
}
class Model6045 {}
class Pivot6045 extends Model6045 {}
class Post6045 extends Model6045 {}
class MyPivot6045 extends Pivot6045 {}

class User6045 extends Model6045 {
    /**
     * A method template only used in one parameter, with the return type using other templates.
     * @template TRelatedModel of Model6045
     * @template TPivotModel of Pivot6045
     * @template TPivotTable of string|null
     * @param class-string<TRelatedModel> $related
     * @param class-string<TPivotModel>|TPivotTable $table
     * @return Box6045<TRelatedModel>
     */
    public function belongsToMany($related, $table = null) {
        throw new RuntimeException("$related $table");
    }

    /**
     * @template TPivotModel of Pivot6045
     * @template TPivotTable of string|null
     * @param class-string<TPivotModel>|TPivotTable $table
     * @return Box6045<TPivotModel>
     */
    public function pivot($table = null) {
        throw new RuntimeException("$table");
    }

    public function test(): void {
        echo intdiv($this->belongsToMany(Post6045::class)->get(), 2);
        echo intdiv($this->belongsToMany(Post6045::class, 'post_user')->get(), 2);
        echo intdiv($this->pivot(MyPivot6045::class)->get(), 2);
        $p = $this->pivot('pivot_table')->get();  // not inferred, no raw template name
        '@phan-debug-var $p';
    }
}

/**
 * Templates that link two parameters are not reported.
 * @template T
 * @param callable(T): bool $predicate
 * @param iterable<T> $values
 */
function count_matching_6045(callable $predicate, iterable $values): int {
    $count = 0;
    foreach ($values as $value) {
        if ($predicate($value)) {
            $count++;
        }
    }
    return $count;
}

/**
 * Still reported: U is only used in one parameter
 * @template T
 * @template U
 * @param T $a
 * @param U $b
 * @return T
 */
function first_6045($a, $b) {
    var_dump($b);
    return $a;
}
echo intdiv(first_6045('x', 1.5), 2);

/**
 * Still reported: T is not used anywhere but the template list
 * @template T
 * @template U
 * @param U $a
 * @return U
 */
function unused_6045($a) {
    return $a;
}
echo intdiv(unused_6045('x'), 2);

/**
 * @template T
 * @template D
 * @param list<T> $values
 * @param D $default
 * @return T|D
 */
function last_or_6045(array $values, $default) {
    return $values ? $values[count($values) - 1] : $default;
}
echo intdiv(last_or_6045(['x'], new stdClass()), 2);

/**
 * Nullable uses of a template count as uses (not reported)
 * @template T
 * @param ?T $a
 * @param ?T $b
 */
function both_nullable_6045($a, $b): bool {
    return $a === $b;
}

/**
 * @template T
 * @param T $a
 * @param ?T $b
 */
function one_nullable_6045($a, $b): bool {
    return $a === $b;
}

/**
 * @template T
 * @param ?T $a
 * @return ?T
 */
function return_nullable_6045($a) {
    return $a;
}
echo intdiv(return_nullable_6045(new stdClass()), 2);

// An argument unpack may supply $default: its elements are possible types of it, not only the default value.
// ([] gives no type for TValue, so the first result is unknown)
function test_unpack_6045(): void {
    $a = ArrHelper6045::last([], ...[null, 'fallback']);
    '@phan-debug-var $a';
    $b = ArrHelper6045::last(['x'], ...[null, 'fallback']);
    '@phan-debug-var $b';
    echo strlen($a), strlen($b);
}

// A template of an argument of an unknown type is unknown: the result is not just the other members (null)
/**
 * @template TKey of array-key
 * @template-covariant TValue
 */
class Coll6045 {
    /** @param iterable<TKey,TValue> $items */
    public function __construct($items = []) {
        var_dump($items);
    }
    /**
     * @template TFirstDefault
     * @param (callable(TValue, TKey): bool)|null $callback
     * @param TFirstDefault|(\Closure(): TFirstDefault) $default
     * @return TValue|TFirstDefault
     */
    public function first(?callable $callback = null, $default = null) {
        var_dump($callback);
        return $default;
    }
}

/** @param mixed $mixed */
function test_unknown_6045($mixed, object $o, $untyped): void {
    echo (new Coll6045($mixed))->first()->prop;
    echo (new Coll6045($o->data))->first()['key'];
    echo ArrHelper6045::last($mixed)->prop;
    echo ArrHelper6045::last($untyped)['key'];
    // Still inferred
    $first = (new Coll6045([1, 2]))->first();
    '@phan-debug-var $first';
    echo intdiv($first, 2);
    echo intdiv(ArrHelper6045::last(['x']), 2);
}

/**
 * @template T
 * @param ?string $first
 * @param T $value
 * @return T
 */
function pick_6045($first = null, $value = null) {
    var_dump($first);
    return $value;
}

/**
 * @template T
 * @param T $value
 * @return array{value:T|null,maybe:?T,list:list<T|null>,map:array<string,T|null>,box:Box6045<T|null>}
 */
function wrap_6045($value) {
    throw new RuntimeException(var_export($value, true));
}

// An unknown type of a template is unknown in nested types too, not the remaining types (null)
/** @param list<string> $strings */
function test_nested_unknown_6045($untyped, array $strings): void {
    echo pick_6045(...$untyped)->prop;  // unknown elements: not the default value null
    $picked = pick_6045(...$strings);
    '@phan-debug-var $picked';
    $w = wrap_6045($untyped);
    echo $w['value']->prop, $w['maybe']->prop, $w['list'][0]->prop, $w['map']['k']->prop, $w['box']->get()->prop;
    $known = wrap_6045('x');
    '@phan-debug-var $known';
}

/**
 * @template T
 * @param T $value
 * @return array{value?:?T}
 */
function maybe_wrap_6045($value) {
    return $value === null ? [] : ['value' => $value];
}

/**
 * @template U
 * @template T
 * @param U $first
 * @param T $value
 * @return T
 */
function pick_third_6045($first = null, ?string $skip = null, $value = null) {
    var_dump($first, $skip);
    return $value;
}

// An optional field stays optional, and every unpack may supply a later parameter
function test_optional_and_unpacks_6045($untyped): void {
    $known = maybe_wrap_6045('x');
    '@phan-debug-var $known';
    $unknown = maybe_wrap_6045($untyped);
    '@phan-debug-var $unknown';
    echo $known['value'], $unknown['value'];
    $picked = pick_third_6045(...['x'], ...[null, new stdClass()]);
    '@phan-debug-var $picked';
    echo pick_third_6045(...['x'], ...$untyped)->prop;  // unknown
    echo $picked;
}
