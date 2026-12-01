<?php
/**
 * @method static T applyFilters<T>(string $filter, T $value, mixed ...$args)
 * @method T pick<T>(T $value)
 * @method T first<T>(list<T> $values)
 * @method T only<T of \Countable>(T $value)
 * @method array{0:K,1:V} pair<K, V>(K $key, V $value)
 */
class Hooks6120 {
    public static function __callStatic(string $n, array $a): mixed { return $a[1] ?? null; }
    public function __call(string $n, array $a): mixed { return $a[0] ?? null; }
}
final class SubHooks6120 extends Hooks6120 {}

function test6120(Hooks6120 $h, SubHooks6120 $s, ArrayObject $ao): void {
    $x = Hooks6120::applyFilters('f', 42);
    echo strlen($x);  // should warn: int
    $y = $h->pick('s');
    echo intdiv($y, 2);  // should warn: string
    $z = $s->first([1.5, 2.5]);
    echo strlen($z);  // should warn: float
    $c = $h->only($ao);
    '@phan-debug-var $c';
    $h->only('not countable');  // should warn
    $p = $h->pair('k', 2);
    '@phan-debug-var $p';
    $h->undeclaredMagic();
}
