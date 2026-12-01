<?php
// Unusual argument shapes (unpacking, named arguments, first-class callables, variable variables) in the calls and conditions
// that this PR's narrowings look at: Phan must not crash or emit internal warnings.
class AuditBase6131 { public function m() { return Audit6131::im(); } }
class Audit6131 extends AuditBase6131 {
    public function im() { return 1; }
    public function t(array $r, $n, $a) {
        if (is_callable([...$r, 'run'])) {}
        if (is_callable([$this, ...$r])) {}
        if (is_callable(['k' => $this, 'run'])) {}
        if (is_callable([&$a, 'run'])) {}
        if (is_callable(...$r)) {}
        if (is_callable(value: [$this, 'zz'])) { $this->zz(); }
        $f = is_callable(...);
        if (method_exists(...$r)) {}
        if (method_exists(object_or_class: $this, method: 'q')) {}
        $g = method_exists(...);
        if (in_array(...$r)) {}
        if (in_array(needle: $n, haystack: ['a'], strict: false)) {}
        if (in_array($n, ...$r)) {}
        $h = in_array(...);
        if (count(...$r) > 0) {}
        if (count(value: $n)) {}
        $i = count(...);
        if ($$n['x']['y']) {}
        if (${'a'}['x']['y']) {}
        if (isset($$n['x'][1])) {}
        if ($a['x'][$n]) {}
        [, $z] = $r;
        $m = $n . 'x';
        $this->$m();
        $this->{$n}();
        Audit6131::{$m}();
        call_user_func([...$r, 'x']);
        call_user_func([$this]);
        if ($a == $this) {}
        return $z;
    }
}
function audit_extract_6131(array $r, $n) {
    extract(...$r);
    extract(array: $r);
    extract($r, flags: EXTR_PREFIX_ALL, prefix: 'p');
    extract(...);
    extract($n, ...$r);
    $e = extract(...);
    extract([...$r]);
    extract(['a' => 1, ...$r]);
    extract([1 => 2, 'b' => 3]);
    return [$a ?? null, $b ?? null, $p_x ?? null];
}
