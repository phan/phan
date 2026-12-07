<?php
namespace NS6220;

function encode(array $edata): array {
    $groups = array_chunk($edata, 3);
    return array_map(function ($trip) {
        [$c1, $c2, $c3] = array_pad($trip, 3, null);
        return (1600 * $c1) + (40 * $c2) + $c3 + 1;
    }, $groups);
}

function untyped($values): int {
    [$a, $b] = array_pad($values, 2, null);
    return $a * $b;
}

function takes_string(string $s): string {
    return $s;
}

/** @param list<int> $list_of_int */
function typed(array $list_of_int): void {
    [$a, $b, $c] = array_pad($list_of_int, 3, 0);
    echo intdiv($a + $b, $c);
    // Still reported: the elements are int|null
    echo takes_string(array_pad($list_of_int, 3, null)[0]);
}

function empty_input(): int {
    [$a] = array_pad([], 2, null);
    // Still reported: the elements are all null
    return 2 * $a;
}
