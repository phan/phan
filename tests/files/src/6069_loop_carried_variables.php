<?php
// Variables assigned in one branch of a loop body and read in another branch on a later iteration (e.g. state machines)
namespace NS6069;

function stateMachine(string $str): string {
    $state = 0;
    $result = '';
    $len = strlen($str);
    for ($i = 0; $i < $len; $i++) {
        $c = $str[$i];
        switch ($state) {
            case 0:
                if ($c === '$') {
                    $state = 1;
                    $mark = $i;
                }
                break;
            case 1:
                if ($c === ' ') {
                    $result .= substr($str, $mark, $i - $mark);
                    $state = 0;
                }
                break;
        }
    }
    echo $mark;  // should warn: possibly undeclared after the loop
    return $result;
}

function previousValue(array $xs): int {
    $first = true;
    $sum = 0;
    foreach ($xs as $x) {
        if ($first) {
            $prev = $x;
            $first = false;
            continue;
        }
        $sum += $x - $prev;
        $prev = $x;
    }
    return $sum;
}

function whileLoop(array $xs): void {
    $i = 0;
    while ($i < count($xs)) {
        if ($i > 0) {
            echo intdiv($last, 2);
        }
        $last = $xs[$i];
        $i++;
    }
}

function doWhileLoop(int $n): void {
    do {
        if ($n < 3) {
            echo $prev + 1;
        }
        $prev = $n;
    } while (--$n > 0);
}

function nested(array $rows): void {
    foreach ($rows as $row) {
        foreach ($row as $cell) {
            if ($cell) {
                echo $prevCell + 1;
            }
            $prevCell = $cell;
        }
        echo count($lastRow);  // should warn: undefined on the first iteration of the outer loop
        $lastRow = $row;
    }
}

function listAssignment(array $pairs): int {
    $acc = 0;
    foreach ($pairs as $p) {
        if ($acc > 0) {
            $acc += $a + $b;
        }
        [$a, $b] = $p;
    }
    return $acc;
}

function caughtException(array $xs): void {
    foreach ($xs as $x) {
        try {
            if ($x) {
                echo $err->getMessage();
            }
            throw new \RuntimeException('x');
        } catch (\RuntimeException $err) {
        }
    }
}

function reference(array $xs): void {
    foreach ($xs as $x) {
        if ($x) {
            echo $r;
        }
        $r = &$x;
    }
}

function matchArm(array $tokens): int {
    $total = 0;
    foreach ($tokens as $t) {
        if ($t === 'b') {
            $total += $start;
        }
        $total += match ($t) {
            'a' => $start = 1,
            default => 0,
        };
    }
    return $total;
}

function staticAndGlobal(array $xs): void {
    foreach ($xs as $x) {
        if ($x) {
            echo $cache, $g;
        }
        static $cache = 1;
        global $g;
    }
}

function coalesceAssign(array $xs): void {
    foreach ($xs as $x) {
        echo $memo ?? 'none';
        $memo ??= $x;
    }
}

function types(array $xs): void {
    $count = 0;
    $f = 0;
    foreach ($xs as $x) {
        $count++;
        $f = $f + 1.5;
        if ($x) {
            $y = 'str';
        }
        '@phan-debug-var $y';  // still possibly undefined within the same iteration
    }
    '@phan-debug-var $count, $f, $y';
}

function closureUse(array $xs): void {
    foreach ($xs as $x) {
        if ($x) {
            $f = function () use ($cb) {
                return $cb;
            };
            $f();
        }
        $cb = $x;
    }
}
