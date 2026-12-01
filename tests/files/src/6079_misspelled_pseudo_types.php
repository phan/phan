<?php

namespace NS6079;

// A name with a `-` that is not a type that Phan reads, but is close to one, is reported as a typo.
// It is still read as the type that its last part names.
class Foo {}

/**
 * @param non-emtpy-string $a
 * @param postive-int $b
 * @param clas-string<Foo> $c
 * @param non-empty-lsit<int> $d
 * @param array<string, non-emtpy-string>|null $e
 * @param array{id: postive-int, name: string} $f
 * @return list<non-negativ-int>
 */
function typos($a, $b, $c, $d, $e, $f): array {
    '@phan-debug-var $a, $b, $c, $d, $e, $f';
    return [];
}

class Model {
    /** @var non-falsy-strng */
    public $name = 'x';

    /**
     * @template T of clas-string
     * @param T $class
     */
    public function make($class): void {}
}

/**
 * @property non-empty-arary $items
 * @method postive-int count()
 */
class Magic {}

function inline(): void {
    /** @var non-emtpy-string $s */
    $s = 'x';
    $n = 1;
    '@phan-var postive-int $n';
    '@phan-debug-var $s, $n';
}

/**
 * @phpstan-type Name non-emtpy-string
 * @psalm-type Count = postive-int
 */
class Aliases {
    /**
     * @param Name $name
     * @param Count $count
     */
    public function set($name, $count): void {
        '@phan-debug-var $name, $count';
    }
}

/**
 * @suppress PhanCommentUnknownPseudoType
 * @param non-emtpy-string $a
 */
function suppressed($a): void {}

// Not reported: the types of other tools that Phan reads as wider types, unknown names that are not close to a known one,
// and the names that Phan knows.
/**
 * @param view-string $a
 * @param foo-bar-string $b
 * @param translation-string $c
 * @param html-escaped-string $d
 * @param non-empty-uppercase-string $e
 * @param literal-int $f
 * @param open-resource $g
 * @param pure-callable $h
 * @param model-property<Foo> $i
 * @param int-mask<1, 2> $j
 * @param int-mask-of<Foo::*> $k
 * @param class-string-map<T, T> $l
 * @param properties-of<Foo> $m
 * @param stringable-object $n
 * @param template-type<Foo, Foo, 'T'> $o
 * @param non-empty-string $p
 * @param non-negative-int $q
 * @param non-positive-int $r
 * @param non-zero-int $s
 * @param non-falsy-string $t
 * @param truthy-string $u
 * @param literal-string $v
 * @param non-empty-literal-string $w
 * @param numeric-string $x
 * @param lowercase-string $y
 * @param non-empty-lowercase-string $z
 */
function known($a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, $n, $o, $p, $q, $r, $s, $t, $u, $v, $w, $x, $y, $z): void {}

/**
 * @param class-string<Foo> $a
 * @param interface-string $b
 * @param trait-string $c
 * @param enum-string $d
 * @param callable-string $e
 * @param callable-array $f
 * @param callable-object $g
 * @param array-key $h
 * @param int-range<1, 5> $i
 * @param key-of<Foo::MAP> $j
 * @param value-of<Foo::MAP> $k
 * @param non-empty-array<int> $l
 * @param non-empty-list<int> $m
 * @param non-empty-mixed $n
 * @param non-null-mixed $o
 * @param positive-int $p
 * @param negative-int $q
 * @param closed-resource $r
 * @param finite-float $s
 * @param associative-array $t
 * @param non-empty-associative-array $u
 * @param pure-Closure $v
 * @param decimal-int-string $w
 * @param non-decimal-int-string $x
 * @param empty-scalar $y
 * @param non-empty-scalar $z
 * @return no-return
 */
function known2($a, $b, $c, $d, $e, $f, $g, $h, $i, $j, $k, $l, $m, $n, $o, $p, $q, $r, $s, $t, $u, $v, $w, $x, $y, $z) { exit(1); }

/**
 * A typo in the bound of a template type that refers to another one is suppressed, and reported once otherwise.
 * @template U
 * @template T of U|non-emtpy-string
 * @suppress PhanCommentUnknownPseudoType
 */
class SuppressedBound {}

/**
 * @template U
 * @template T of U|non-emtpy-string
 */
class ReportedBound {}
