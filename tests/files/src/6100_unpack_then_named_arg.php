<?php
// Since PHP 8.1, named arguments may follow argument unpacking.
function f6100(string $a = '', string $b = '', string $slot = ''): string { return $a . $b . $slot; }
$args = ['a' => 'x', 'b' => 'y'];
echo f6100(...$args, slot: 'z'), "\n";
$list = ['x', 'y'];
echo f6100(...$list, slot: 'z'), "\n";
class V6100 { public function render(string $view = '', array $data = [], ?object $slot = null): string { return $view; } }
/** @param array<string,mixed> $a */
function g6100(V6100 $v, array $a): string { return $v->render(...$a, slot: new stdClass()); }
// Unpacking after a named argument is still an error.
echo f6100(slot: 'z', ...$list), "\n";
// A named argument after an unpacking duplicates a parameter only if the unpacked array is known to supply it.
function h6100(string $a = '', int $b = 0): void {}
h6100(...[], a: 'x');
h6100(...['x'], a: 'y');  // still reported
h6100(...['x'], b: 1);
/**
 * @param list<string> $l
 * @param non-empty-list<string> $n
 * @param array{0:string,1:int} $s
 */
function i6100(array $l, array $n, array $s): void {
    h6100(...$l, b: 1);
    h6100(...$l, a: 'x');
    h6100(...$n, b: 1);
    h6100(...$n, a: 'x');  // still reported
    h6100(...$s, b: 1);  // still reported
}
// Several unpackings: the positions add up.
function f3_6100($a = '', $b = '', $c = ''): void {}
f3_6100(...[], ...['x', 'y'], c: 'z');
f3_6100(...[], ...['x'], b: 'y');
f3_6100(...['x'], ...['y'], b: 'z');  // still reported
// An unpacking of unknown length may supply the parameters that are not named.
function r2_6100($a, $b): void {}
function r1_6100($a, $b = ''): void {}
/**
 * @param list<string> $l
 * @param array<string,mixed> $o
 */
function j6100(array $l, array $o, array $any): void {
    r2_6100(...$l, b: 'y');
    r1_6100(...$o, b: 'y');
    r1_6100(...$any, b: 'y');
    f3_6100(...$l, ...['x'], c: 'y');
    call_user_func('f3_6100', ...['x'], ...['y'], b: 'z');  // still reported
    call_user_func('r1_6100', ...[], b: 'y');  // still reported
}
// String keys are named arguments.
r1_6100(...['a' => 'x'], b: 'y');
r1_6100(...[], b: 'y');  // still reported: $a is missing
r1_6100(...['b' => 'x'], b: 'y');  // still reported: duplicate
// A string key that PHP converts to an integer key is not a named argument.
r1_6100(...['0' => 'x'], b: 'y');
/**
 * A string key is only known to be supplied when every part of the union type has it.
 * @param array{a:string}|list<string> $shape_or_list
 * @param list<string>|array{a:string} $list_or_shape
 * @param array{a:string}|array{a:string,b:string} $shapes
 */
function k6100($shape_or_list, $list_or_shape, $shapes): void {
    r1_6100(...$shape_or_list, a: 'x', b: 'y');
    r1_6100(...$list_or_shape, a: 'x', b: 'y');
    r1_6100(...$shapes, a: 'x');  // still reported: duplicate
}
/**
 * A negative integer key is a positional value too.
 * @param array{-1:string} $negative
 */
function l6100($negative): void {
    r2_6100(...$negative, b: 'y');
}
