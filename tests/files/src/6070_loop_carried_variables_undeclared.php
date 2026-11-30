<?php
// Reads that must still be reported for variables that are assigned in a loop body
namespace NS6070;

function neverAssigned(array $xs): void {
    foreach ($xs as $x) {
        echo $z;  // should warn
    }
}

function assignedOnlyBeforeReturn(array $xs): void {
    foreach ($xs as $x) {
        if ($x) {
            $w = 1;
            return;
        }
        echo $w;  // should warn: not set on any path reaching the next iteration
    }
}

function assignedOnlyBeforeBreak(array $xs): void {
    foreach ($xs as $i => $x) {
        if ($i === 0) {
            echo $last;  // should warn
        }
        if ($x) {
            $last = $x;
            break;
        }
    }
    echo $last;  // should warn: possibly undeclared
}

function unsetBeforeNextIteration(array $xs): void {
    foreach ($xs as $x) {
        if ($x) {
            echo strlen($prev);  // should warn: unset before the next iteration
        }
        $prev = 'a';
        unset($prev);
    }
}

function assignedInClosure(array $xs): void {
    foreach ($xs as $x) {
        echo $c;  // should warn: only assigned in the closure
        $f = function () use ($x) {
            $c = $x;
            return $c;
        };
        $f();
    }
}

function compoundAssignment(array $xs): void {
    foreach ($xs as $x) {
        $s .= $x;  // should warn
    }
}

function sameIteration(array $xs): void {
    foreach ($xs as $x) {
        if ($x) {
            $y = 1;
        }
        echo $y;  // should warn: possibly undeclared
    }
}

function doWhileFalse(): void {
    do {
        echo $previous;  // should warn: there is no second iteration
        $previous = 1;
    } while (false);
}

function breakTwo(bool $c): void {
    do {
        do {
            echo $y;  // should warn: break 2 does not reach the next iteration of either loop
            if ($c) {
                $y = 1;
                break 2;
            }
            break;
        } while (true);
        break;
    } while (true);
}
