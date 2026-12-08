<?php

class NotArrayAccess6233 {}

// Safe for a string: isset() is false and empty() is true, without an error.
function test6233Empty(string $s): void {
    if (empty($s['x'])) {
        echo "a\n";
    }
}
function test6233Isset(string $s): void {
    if (isset($s['x'])) {
        echo "b\n";
    }
}
function test6233EmptyNested(string $s): void {
    if (empty($s['x']['k'])) {
        echo "c\n";
    }
}
function test6233IssetNested(string $s): void {
    if (isset($s['x']['k'])) {
        echo "d\n";
    }
}
// Still reported: a plain read of a string with an offset that is not an integer.
function test6233Read(string $s): void {
    echo $s['x'];
}
// Still reported: isset() or empty() of an offset of an object that is not an ArrayAccess throws an Error.
function test6233Object(NotArrayAccess6233 $o, NotArrayAccess6233 $o2): void {
    if (isset($o['x'])) {
        echo "e\n";
    }
    if (empty($o2['x'])) {
        echo "f\n";
    }
}
function test6233Int(int $i): void {
    if (isset($i['x'])) {
        echo "g\n";
    }
}
