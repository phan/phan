<?php
// count() of a value of unknown type does not make it exactly Countable; is_countable() still narrows.
function count_narrowing_6126($rel, ?array $arr, mixed $m, object $o, ArrayObject|false $ao, $u) {
    $v = $rel->get();
    if (count($v) > 0) { echo $v->map(fn ($x) => $x); }
    if (count($arr) > 0) { '@phan-debug-var $arr'; }
    if (count($m)) { '@phan-debug-var $m'; }
    if (count($o)) { '@phan-debug-var $o'; }
    if (count($ao)) { '@phan-debug-var $ao'; }
    if (is_countable($u)) { '@phan-debug-var $u'; }
    if (sizeof($v) > 0) { echo $v->map(fn ($x) => $x); }
}
function count_narrowing_negative_6126(?Countable $c) {
    if (count($c) > 0) {
        $c->map();  // still reported: a Countable has no method map()
    }
}
