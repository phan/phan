<?php

namespace NS6028;

// A conditional nested in a returned conditional is analyzed with the narrowed context of the outer one.
function shorthand_6028(?string $x): ?string {
    return $x === null ? null : (inet_ntop($x) ?: null);
}

function nested_true_side_6028(?string $x, bool $flag): ?string {
    return $x !== null ? ($flag ? inet_ntop($x) : null) : null;
}

function nested_false_side_6028(?string $x, bool $flag): ?string {
    return $x === null ? null : ($flag ? null : inet_ntop($x));
}

function nested_condition_6028(?string $x): ?string {
    return $x === null ? null : (inet_ntop($x) === false ? null : 'ok');
}

function three_levels_6028(?string $x, ?string $y, bool $flag): ?string {
    return $x === null ? null : ($y === null ? null : ($flag ? inet_ntop($x) . inet_ntop($y) : (inet_ntop($y) ?: null)));
}

function coalesce_and_match_6028(?string $x, ?string $y, int $kind): string|false|null {
    return $x === null ? null : match ($kind) {
        1 => inet_ntop($x) ?: null,
        default => $y ?? (inet_ntop($x) ?: null),
    };
}

function version_guard_6028(?array $a): mixed {
    // The test config targets PHP 8.1, so each() is never called, and $a is not null in the live branch.
    return $a === null ? null : (PHP_VERSION_ID < 80000 ? each($a) : (\count($a) ?: null));
}

// These must still be reported: $x is null where inet_ntop() is called.
function still_null_6028(?string $x): ?string {
    return $x !== null ? null : (inet_ntop($x) ?: null);
}

function still_null_nested_6028(?string $x, bool $flag): ?string {
    return $x === null ? ($flag ? inet_ntop($x) : null) : null;
}

class F6028 {}

// Compound assignments to properties name the value that is assigned.
class CompoundAssign6028 {
    /** @var F6028 */
    public $content;
    /** @var F6028 */
    public static $static_content;
    /** @var array<string,F6028> */
    public $map = [];
    public int $count = 0;

    public function concat(string $buf, float $f): void {
        $this->content .= $buf;
        self::$static_content .= $buf;
        $this->map['k'] .= $buf;
        $this->count += $f;
    }
}
