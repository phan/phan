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
