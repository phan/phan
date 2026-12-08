<?php

class NotArrayAccess6235 {}

// Not reported: isset() and empty() of an offset of null, a scalar or an undefined variable do not throw.
function test6235Nullable(?NotArrayAccess6235 $o): void {
    if (isset($o['x'])) {
        echo "a\n";
    }
}
function test6235Object(object $o): void {
    // `object` may be an ArrayAccess.
    if (isset($o['x'])) {
        echo "b\n";
    }
}
function test6235PossiblyUndefined(bool $b): void {
    if ($b) {
        $o = new NotArrayAccess6235();
    }
    if (isset($o['x'])) {
        echo "c\n";
    }
}
function test6235Int(int $i): void {
    if (isset($i['x'])) {
        echo "d\n";
    }
}
function test6235NullableString(?string $s, ?string $s2): void {
    if (isset($s[0])) {
        echo "e\n";
    }
    if (empty($s2[0])) {
        echo "f\n";
    }
}
function test6235Scalars(int|string|null $v): void {
    if (isset($v[0])) {
        echo "g\n";
    }
}
function test6235FalseOrObject(NotArrayAccess6235|false $o): void {
    if (empty($o['x'])) {
        echo "h\n";
    }
}

// Still reported: an offset of an object that is not an ArrayAccess throws an Error, even in isset() or empty().
function test6235NotArrayAccess(NotArrayAccess6235 $o, NotArrayAccess6235 $o2): void {
    if (isset($o['x'])) {
        echo "i\n";
    }
    if (empty($o2['x'])) {
        echo "j\n";
    }
}
/** @param array{x:NotArrayAccess6235} $a */
function test6235NestedNotArrayAccess(array $a): void {
    if (isset($a['x']['y'])) {
        echo "k\n";
    }
}

// Still reported: the offset itself is an ordinary read, and so are reads outside isset() and empty().
function test6235OffsetRead(array $a, int $i): void {
    if (isset($a[$i['x']])) {
        echo "l\n";
    }
}
function test6235PlainRead(int $i, NotArrayAccess6235 $o): void {
    echo $i['x'];
    echo $o['x'];
}
