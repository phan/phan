<?php
// The narrowing that empty($a[$k]) applies to $a is not an assignment to $a[$k],
// and reading $a[$k] to narrow it does not report issues that `empty($a[$k])` does not report.
function empty_ternary6214(array $a, ?string $k) {
    return empty($a[$k]) ? [] : 'x';
}

function empty_if6214(array $a, ?string $k): int {
    if (empty($a[$k])) {
        return 1;
    }
    return 2;
}

function not_empty_if6214(array $a, ?array $k): int {
    if (!empty($a[$k])) {
        return 1;
    }
    return 2;
}

class EmptyDim6214 {
    /** @var array<string,mixed> */
    public $s = [];

    public function parse(array $results, ?string $key): void {
        $this->s["results"] = empty($results[$key]) ? [] : 'x';
    }
}

// A real dim assignment with an invalid index is still reported.
/** @param int[] $a */
function bad_assign6214(array $a, ?array $k): array {
    $a[$k] = 1;
    $s = "abc";
    $s["x"] = "y";
    return [$a, $s];
}

/** @param int[] $a */
function empty_int_array6214(array $a, ?string $k): int {
    return empty($a[$k]) ? 0 : 1;
}

// The read of the container `$a[$k]` of a nested field is not reported either.
/** @param array<string,array{x:?string}> $a */
function nested6214(array $a, ?string $k): bool {
    if (empty($a[$k]['x'])) {
        return false;
    }
    return true;
}
