<?php

// Types as PHPStan and Psalm write them: the return type of a closure type with type arguments, trait-string,
// closed-resource, finite-float, covariant, and string literals with <, > and |.

namespace NS6012;
/** @template T */
class Gen {}
/** @param \Closure():Gen<int> $a */
function a($a): void { '@phan-debug-var $a'; }
/** @param \Closure(): Gen<int> $b */
function b($b): void { '@phan-debug-var $b'; }
/** @param \Closure(): int $c */
function c($c): void { '@phan-debug-var $c'; }
/** @param \Closure(): ?string $d trailing words */
function d($d): void { '@phan-debug-var $d'; }
/** @param \Closure(): list<string> $e */
function e($e): void { '@phan-debug-var $e'; }
/** @param \Closure(): Gen<mixed>|non-empty-string $f */
function f($f): void { '@phan-debug-var $f'; }
/** @param ?\Closure(): iterable<string> $g */
function g($g): void { '@phan-debug-var $g'; }
/** @param array<non-empty-string, Gen<mixed>|\Closure(): Gen<mixed>|int> $h */
function h($h): void { '@phan-debug-var $h'; }
/** @param \Closure(Gen<mixed>): Gen<mixed> $i */
function i($i): void { '@phan-debug-var $i'; }
/** @param callable(int): array<string, int> $j */
function j($j): void { '@phan-debug-var $j'; }
/** @param trait-string $k */
function k($k): void { '@phan-debug-var $k'; }
/** @param class-string|trait-string|interface-string|enum-string $l */
function l($l): void { '@phan-debug-var $l'; }
/** @param closed-resource|resource $m */
function m($m): void { '@phan-debug-var $m'; }
/** @param array<non-empty-string, finite-float|int> $n */
function n($n): void { '@phan-debug-var $n'; }
/** @param array<mixed>|\ArrayAccess<array-key, covariant mixed> $o */
function o($o): void { '@phan-debug-var $o'; }
/** @param '->'|'::' $p */
function p($p): void { '@phan-debug-var $p'; }
/** @param '!='|'<'|'<='|'<>'|'='|'=='|'>'|'>='|'eq' $q */
function q($q): void { '@phan-debug-var $q'; }
/** @param list<array{function: string, type?: '->'|'::', args?: list<mixed>}> $r */
function r($r): void { '@phan-debug-var $r'; }
/** @param 'a|b'|'c' $s */
function s($s): void { '@phan-debug-var $s'; }
/** @param array<'<'|'>', int> $t */
function t($t): void { '@phan-debug-var $t'; }
/** @return '<'|'>' the '<' character or the '>' character */
function u(bool $b): string { return $b ? '<' : '>'; }
/** @param \Closure(): \Closure(): Gen<int> $v a closure type as the return type of a closure type */
function v($v): void { '@phan-debug-var $v'; }
/** @param \Closure(): array{a: int, b?: Gen<string>}[] $w */
function w($w): void { '@phan-debug-var $w'; }
/** @param \Closure(): int[] $x as before: an array of closures */
function x($x): void { '@phan-debug-var $x'; }
p('->'); p('=>'); q('<='); q('lt');
// Still reported, with the line as it is written: a type that is not understood.
/** @param '<'|what<is this $y */
function y($y): void { '@phan-debug-var $y'; }

// With type arguments, the value of a class constant as the return type of a closure type, a quote that is escaped in a literal,
// a nullable literal, a tab after covariant, and a literal with the word covariant.
class Foo { const BAR = 1; }
/** @param interface-string<\Countable> $a */
function a2($a): void { '@phan-debug-var $a'; }
/** @param enum-string<\UnitEnum>|trait-string<Foo> $b */
function b2($b): void { '@phan-debug-var $b'; }
/** @param \Closure(): ?Foo::BAR $c */
function c2($c): void { '@phan-debug-var $c'; }
/** @param \Closure(): array{a: 'it\'s > 0'} $d */
function d2($d): void { '@phan-debug-var $d'; }
/** @param ?'<' $f */
function f2($f): void { '@phan-debug-var $f'; }
/** @param \ArrayAccess<int, covariant	mixed> $g */
function g2($g): void { '@phan-debug-var $g'; }
/** @param 'a, covariant b' $h */
function h2($h): void { '@phan-debug-var $h'; }
/**
 * @phpstan-assert-if-true finite-float $v
 */
function isFinite(mixed $v): bool { return is_float($v) && is_finite($v); }
function i2(float|string $v): void {
    if (!isFinite($v)) { '@phan-debug-var $v'; }
}

// A literal in the declaration of a type alias, and the value of a class constant as the return type of a closure type in a closure type.
/**
 * @phpstan-type Arrow '->'|'::'
 * @phan-type Comparison = '<'|'>'
 */
final class Aliases {
    /**
     * @param Arrow $arrow
     * @param Comparison $comparison
     * @param \Closure(): \Closure(): Foo::BAR $nested
     */
    public function types($arrow, $comparison, $nested): void {
        '@phan-debug-var $arrow, $comparison, $nested';
    }
}
