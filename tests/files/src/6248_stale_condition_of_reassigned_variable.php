<?php

namespace NS6248;

// The condition saved by `$w = $s instanceof W` narrows $s when $w is tested (4854) only while it describes the value of $w
// and of the variables that it reads (5301).

interface S { public function find(): int; }
interface W { public function win(): int; }

function setTrue(bool &$v): void { $v = true; }
function clear(?string &$v): void { $v = null; }

// $w is assigned another value: each call to win() is reported.
function reassigned(S $s, bool $c): int {
    $w = $s instanceof W;
    echo $w ? "w\n" : "s\n";
    $w = $c;
    return $w ? $s->win() : 0;
}

function reassignedOnOneBranch(S $s, bool $c): int {
    $w = $s instanceof W;
    if ($c) {
        $w = true;
    }
    return $w ? $s->win() : 0;
}

function reassignedOnElseBranch(S $s, bool $c): int {
    $w = $s instanceof W;
    if ($c) {
        echo "c\n";
    } else {
        $w = true;
    }
    return $w ? $s->win() : 0;
}

// The other branch can make $w true without the condition
function otherValueOnElseBranch(S $s, bool $c, bool $d): int {
    $w = $d;
    if ($c) {
        $w = $s instanceof W;
    }
    return $w ? $s->win() : 0;
}

// Two different conditions on the two branches
function otherConditionOnElseBranch(S $s, bool $c, bool $c2): int {
    if ($c) {
        $w = $s instanceof W;
    } else {
        $w = $c2;
    }
    return $w ? $s->win() : 0;
}

function listAssignment(S $s, bool $c): int {
    $w = $s instanceof W;
    echo $w ? "w\n" : "s\n";
    [$w] = [$c];
    return $w ? $s->win() : 0;
}

/** @param list<bool> $list */
function foreachValue(S $s, array $list): int {
    $w = $s instanceof W;
    foreach ($list as $w) {
        echo $w ? "y\n" : "n\n";
    }
    return $w ? $s->win() : 0;
}

function assignedByReference(S $s, bool $other): int {
    $w = $s instanceof W;
    $w = &$other;
    return $w ? $s->win() : 0;
}

function passedByReference(S $s): int {
    $w = $s instanceof W;
    setTrue($w);
    return $w ? $s->win() : 0;
}

// The new value of $w can be true when the old one was false: strlen() is reported.
// (A nullable string, not $s: after `$w ? $c : true`, $s is (S&W)|S, on which win() is not reported anyway)
function negated(?string $n): int {
    $w = is_string($n);
    $w = !$w;
    return $w ? strlen($n) : 0;
}

function orSelf(?string $n, bool $c): int {
    $w = is_string($n);
    $w = $w || $c;
    return $w ? strlen($n) : 0;
}

function ternarySelf(?string $n, bool $c): int {
    $w = is_string($n);
    $w = $w ? $c : true;
    return $w ? strlen($n) : 0;
}

// The variable that the condition reads is passed by reference: strlen() is reported.
function readVariablePassedByReference(?string $name): int {
    $ok = is_string($name);
    clear($name);
    return $ok ? strlen($name) : 0;
}

// The cases below narrow $s.

// The merges of the branches that narrow $w, or that assign another variable, keep the condition.
// ($s is (S&W)|S after the first `if`: '@phan-debug-var' shows that it is narrowed)
function unchanged(S $s, bool $c, int $i): int {
    $w = $s instanceof W;
    if ($w) {
        echo $s->win();
    } else {
        echo "no\n";
    }
    if ($c) {
        $i = 2;
    }
    if ($w) {
        '@phan-debug-var $s';
    }
    return $i;
}

// The other branch assigns $s: that does not change what $w says on this branch
function readVariableAssignedOnOtherBranch(S $s, bool $c, S $other): int {
    $w = $s instanceof W;
    if ($c) {
        $s = $other;
    } elseif ($w) {
        return $s->win();
    }
    return $s->find();
}

// The new value of $w is true only if the old one was: the condition is kept
function accumulated(S $s, ?int $i): int {
    $w = $s instanceof W;
    $w = $w && is_int($i);
    return $w ? $s->win() : 0;
}

// The same expression on both branches: whichever branch ran, it was true
function sameConditionOnBothBranches(S $s, bool $c): int {
    if ($c) {
        $w = $s instanceof W;
    } else {
        $w = $s instanceof W;
    }
    return $w ? $s->win() : 0;
}

// $w is true only on the branch that saved the condition: false, null or undefined on the others
function defaultFalse(S $s, bool $c): int {
    $w = false;
    if ($c) {
        $w = $s instanceof W;
    }
    return $w ? $s->win() : 0;
}

function elseFalse(S $s, bool $c): int {
    if ($c) {
        $w = $s instanceof W;
    } else {
        $w = false;
    }
    return $w ? $s->win() : 0;
}

function defaultNull(S $s, bool $c): int {
    $w = null;
    if ($c) {
        $w = $s instanceof W;
    }
    if ($w) {
        return $s->win();
    }
    return 0;
}

function inSwitch(S $s, int $n): int {
    $w = false;
    switch ($n) {
        case 1:
            $w = $s instanceof W;
            break;
        case 2:
            echo "two\n";
            break;
    }
    return $w ? $s->win() : 0;
}

function mayThrow(): void {
    if (rand(0, 1)) {
        throw new \RuntimeException('x');
    }
}

// A catch block assigns the variable that the condition reads, or $w: strlen() is reported.
function catchAssignsReadVariable(?string $n): int {
    $w = is_string($n);
    try {
        mayThrow();
    } catch (\Exception) {
        $n = null;
    }
    return $w ? strlen($n) : 0;
}

function catchAssignsConditionVariable(?string $n, bool $c): int {
    $w = is_string($n);
    try {
        mayThrow();
    } catch (\Exception) {
        $w = $c;
    }
    return $w ? strlen($n) : 0;
}

function secondCatchAssignsReadVariable(?string $n): int {
    $w = is_string($n);
    try {
        mayThrow();
    } catch (\RuntimeException) {
        echo "runtime\n";
    } catch (\Exception) {
        $n = null;
    }
    return $w ? strlen($n) : 0;
}

// $w is passed to a read-write reference parameter that keeps its type: strlen() is reported.
function settypeConditionVariable(?string $n): int {
    $w = is_string($n);
    settype($w, 'array');
    return $w ? strlen($n) : 0;
}

// The cases below narrow $n: strlen() is not reported.

// The try statement assigns nothing
function tryAssignsNothing(?string $n): int {
    $w = is_string($n);
    try {
        mayThrow();
    } catch (\Exception) {
        echo "caught\n";
    }
    return $w ? strlen($n) : 0;
}

// Another variable is passed by reference
function otherVariablePassedByReference(?string $n, bool $c): int {
    $w = is_string($n);
    $list = [$c, !$c];
    sort($list);
    echo count($list), "\n";
    return $w ? strlen($n) : 0;
}

// The try statement is in an if: the else branch keeps the narrowing, after the if strlen() is reported
function catchInIfAssignsReadVariable(?string $n, bool $c): int {
    $w = is_string($n);
    if ($c) {
        try {
            mayThrow();
        } catch (\Exception) {
            $n = null;
        }
    } else {
        return $w ? strlen($n) : 0;
    }
    return $w ? strlen($n) : 0;
}

// The try statement is in a loop: strlen() is reported
/** @param list<string> $list */
function catchInLoopAssignsReadVariable(?string $n, array $list): int {
    $w = is_string($n);
    foreach ($list as $item) {
        echo $item, "\n";
        try {
            mayThrow();
        } catch (\Exception) {
            $n = null;
        }
    }
    return $w ? strlen($n) : 0;
}

// The try block sets $w to false at its end: a truthy $w comes from before the try statement, strlen() is not reported
function tryEndsWithFalse(?string $n): int {
    $w = is_string($n);
    try {
        mayThrow();
        $w = false;
    } catch (\Exception) {
        echo "caught\n";
    }
    return $w ? strlen($n) : 0;
}

// `??=` keeps a value that is never null: strlen() is not reported
function coalesceAssignNeverNull(?string $n): int {
    $w = is_string($n);
    $w ??= false;
    return $w ? strlen($n) : 0;
}

// `??= false` after a null default: a truthy $w comes from the if, strlen() is not reported
function coalesceAssignAfterNullDefault(?string $n, bool $c): int {
    $w = null;
    if ($c) {
        $w = is_string($n);
    }
    $w ??= false;
    return $w ? strlen($n) : 0;
}

// The try block and the catch block save the same condition: strlen() is not reported
function tryAndCatchSaveSameCondition(?string $n): int {
    $w = true;
    try {
        mayThrow();
        $w = is_string($n);
    } catch (\Exception) {
        $w = is_string($n);
    }
    return $w ? strlen($n) : 0;
}

// Only the try block saves the condition and $w is true before it: strlen() is reported
function onlyTrySavesCondition(?string $n): int {
    $w = true;
    try {
        mayThrow();
        $w = is_string($n);
    } catch (\Exception) {
        echo "caught\n";
    }
    return $w ? strlen($n) : 0;
}
