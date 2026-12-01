<?php
// Each way of reading a variable that a loop assigns: not reported when an earlier iteration may have set it,
// reported (neg_*) when no path to the next iteration sets it.
namespace NS6071;

class Obj { public int $id = 0; public function foo(): int { return 1; } }
function takesInt(int $i): int { return $i; }
function p_var(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { echo $a; } $a = $row; $first = false; } }
function p_dim(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { echo $b['id']; } $b = $row; $first = false; } }
function p_dim_arg(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { takesInt($c['id']); } $c = $row; $first = false; } }
function p_prop(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { echo $d->id; } $d = new Obj(); $first = false; } }
function p_meth(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { echo $e->foo(); } $e = new Obj(); $first = false; } }
function p_arg(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { takesInt($f); } $f = 1; $first = false; } }
function p_compact(array $rows): array { $r = []; $first = true; foreach ($rows as $row) { if (!$first) { $r[] = compact('g'); } $g = 1; $first = false; } return $r; }
function p_closure(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { $fn = function () use ($h) { return $h; }; $fn(); } $h = 1; $first = false; } }
function p_isset(array $rows): void { $first = true; foreach ($rows as $row) { if (isset($i)) { echo $i; } $i = 1; $first = false; } }
function p_cond(array $rows): void { foreach ($rows as $row) { if ($j) { echo 'x'; } $j = $row; } }  // should warn: the first condition of the if is read on the first iteration
function p_string(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { echo "x$k"; } $k = 'a'; $first = false; } }
function p_coal(array $rows): void { foreach ($rows as $v) { echo $memo ?? 'default'; $memo = $v; } }
function neg_var(array $rows): void { foreach ($rows as $row) { echo $a; $a = $row; return; } }
function neg_dim(array $rows): void { foreach ($rows as $row) { echo $b['id']; $b = $row; break; } }
function neg_prop(array $rows): void { foreach ($rows as $row) { echo $d->id; $d = new Obj(); throw new \Exception(); } }
function neg_meth(array $rows): void { foreach ($rows as $row) { echo $e->foo(); $e = new Obj(); unset($e); } }
function neg_arg(array $rows): void { foreach ($rows as $row) { echo strlen($f); $f = 'x'; exit(1); } }
function neg_compact(array $rows): array { $r = []; foreach ($rows as $row) { $r[] = compact('g'); $g = 1; unset($g); } return $r; }
function neg_coal(array $xs): void { foreach ($xs as $v) { echo $memo ?? 'default'; $memo = $v; unset($memo); } }
function cont2(array $xs): void { foreach ($xs as $x) { foreach ($xs as $y) { echo $z; $z = 1; continue 2; } } }
function cont1(array $xs): void { foreach ($xs as $x) { echo $z; $z = 1; continue; } }  // should warn: undefined on the first iteration
function neg_dim_arg(array $rows): void { foreach ($rows as $row) { takesInt($c['id']); $c = $row; break; } }
function neg_closure(array $rows): void { foreach ($rows as $row) { $fn = function () use ($h) { return $h; }; $fn(); $h = $row; return; } }
function stop(): never { exit(1); }

function neg_never(array $rows): void { foreach ($rows as $row) { echo $n; $n = $row; stop(); } }
function neg_break_at_end(array $xs): void { foreach ([1, 2] as $x) { echo $y; $y = 1; break; } }
function neg_arrow(array $rows): void { foreach ($rows as $row) { $f = fn() => $v; $f(); $v = $row; break; } }
function neg_arrow_nested(array $rows): void { foreach ($rows as $row) { $f = fn() => fn() => $w; $f(); $w = $row; return; } }
function p_arrow(array $rows): void { $first = true; foreach ($rows as $row) { if (!$first) { $f = fn() => $q + 1; $f(); } $q = 1; $first = false; } }
function p_arrow_in_closure(array $rows): void { foreach ($rows as $row) { $g = function () { return fn() => $u; }; $g(); $u = $row; } }
function p_inner_loop(array $outer, array $inner): void {
    foreach ($outer as $o) {
        $first = true;
        foreach ($inner as $i) {
            if (!$first) { echo $prev; }  // set by the previous iteration of the inner loop
            $prev = $i;
            $first = false;
        }
        unset($prev);
    }
}
function p_outer_loop(array $outer, array $inner): void {
    foreach ($outer as $o) {
        foreach ($inner as $i) {
            echo $p3;  // set by the previous iteration of the outer loop
            $p3 = $i;
            break;
        }
    }
}
function neg_no_loop(array $outer, array $inner): void {
    foreach ($outer as $o) {
        foreach ($inner as $i) {
            echo $p2;  // should warn: neither loop carries it
            $p2 = $i;
            break;
        }
        unset($p2);
    }
}
function names(): void {
    $d = 'x';
    foreach ([1] as $v) {
        ${"123"} = $v; ${'a b'} = $v; ${$d} = $v; $$d = $v; ['k' => ${'2'}] = ['k' => $v];
        global ${'g 1'};
        echo ${"123"};
    }
}
function p_switch_continue_2(array $xs): void {
    $first = true;
    foreach ($xs as $x) {
        if (!$first) { echo $prev; }  // set before `continue 2` in the previous iteration
        switch ($x) {
            case 1:
                $prev = $x;
                $first = false;
                continue 2;
            default:
                break;
        }
        unset($prev);
        $first = true;
    }
}
function neg_switch_continue(array $xs): void {
    foreach ($xs as $x) {
        echo $prev;  // should warn: `continue` in a switch acts like `break`, and $prev is unset before the next iteration
        switch ($x) {
            case 1:
                $prev = $x;
                continue;
            default:
                break;
        }
        unset($prev);
    }
}
