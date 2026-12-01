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
