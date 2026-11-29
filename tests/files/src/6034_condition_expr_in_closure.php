<?php

// A boolean variable that recorded the condition it was assigned from is captured by a closure or arrow function.
// Testing it there must not re-apply that condition, whose variables are those of the enclosing function.

function closure6034(array $field): void {
    $isOpt = in_array($field['type'] ?? null, ['a', 'b'], true);
    $fn = function (string $x) use ($isOpt): bool {
        if ($isOpt) {
            return $x !== '';
        }
        return false;
    };
    $fn2 = fn (string $r): bool => $isOpt && $r !== '';
    var_dump($fn('x'), $fn2('y'));
}

function nullsafe6034(?stdClass $attribute): void {
    $multi = in_array($attribute?->type, ['a'], true);
    $fn = function () use ($multi): int {
        $inner = function () use ($multi): int {
            return $multi ? 1 : 2;
        };
        return $multi ? $inner() : 2;
    };
    var_dump($fn());
}

class Foo6034 {
    public function m(): int { return 1; }
}

// In the same scope, the condition is still re-applied to narrow $x
function sameScope6034(?Foo6034 $x): int {
    $ok = $x instanceof Foo6034;
    if ($ok) {
        '@phan-debug-var $x';
        return $x->m();
    }
    return 0;
}

function takesBool6034(bool $b): void {
    if ($b) {
        echo "yes\n";
    }
}

function passed6034(array $field): void {
    $isOpt = in_array($field['type'] ?? null, ['a'], true);
    takesBool6034($isOpt);
}

$globalValue6034 = rand(0, 1) ? 'x' : null;
$globalOk6034 = is_string($globalValue6034);

function usesGlobal6034(): void {
    global $globalOk6034;
    static $staticOk6034 = false;
    if ($globalOk6034) {
        echo "global\n";
    }
    if ($staticOk6034) {
        echo "static\n";
    }
}

if ($globalOk6034) {
    '@phan-debug-var $globalValue6034';
}

// Still reported in the scope of the assignment
function stillReported6034(string $s): void {
    $isOpt = in_array($s ?? null, ['a'], true);
    $fn = fn(): bool => $isOpt;
    var_dump($fn());
}
