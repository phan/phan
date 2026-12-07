<?php

class Stringable6215 {
    public function __toString(): string {
        return 'x';
    }
}

function csv6215(?string $b): string {
    return implode(",", ['a', $b, 'c']);
}

function scalars6215(?string $b, bool $f, int $n, float $x): string {
    return implode(",", ['a', $b, $f, $n, $x, null, true, 1.5]);
}

/** @param list<?string> $l */
function generic6215(array $l): string {
    return join(",", $l) . implode($l);
}

/** @param array<string,int|float|bool|null> $m */
function legacyOrder6215(array $m): string {
    return implode($m, ",");
}

function stringable6215(?Stringable6215 $s, \Stringable $t): string {
    return implode(",", ['a', $s, $t, null]);
}

function bad6215(array $inner, \stdClass $o): string {
    return implode(",", ['a', $inner]) . implode(",", ['a', $o]) . implode(['a', null, $inner]);
}

/** @param list<?\stdClass> $l */
function badList6215(array $l): string {
    return join(",", $l);
}

/**
 * Only some element types are invalid: this was not reported before and is still not reported.
 * @param array<string|array> $p
 */
function partial6215(array $p): string {
    return implode(",", $p);
}

// A piece of an unknown type next to a nullable one cannot be shown to be wrong.
/** @param mixed $m */
function mixedPiece6215(?string $b, $m): string {
    return implode(",", ['a', $b, $m]);
}
