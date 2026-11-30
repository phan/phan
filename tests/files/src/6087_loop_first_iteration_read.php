<?php
// A read of a variable that the loop body assigns later, which the first iteration always reaches before the assignment
namespace NS6087;

function useBeforeDefine(array $list): void {
    foreach ($list as $item) {
        echo $name;  // should warn: undefined on the first iteration
        $name = $item;
    }
}

function whileLoop(): void {
    while ($line = fgets(STDIN)) {
        echo $line, $previous;  // should warn
        $previous = $line;
    }
}

function selfReference(array $list): string {
    foreach ($list as $item) {
        $s = $s . $item;  // should warn
    }
    return $s ?? '';
}

function guarded(array $list): void {
    $first = true;
    foreach ($list as $item) {
        if (!$first) {
            echo $name;  // set by the previous iteration
        }
        $name = $item;
        $first = false;
    }
}

function inCatch(array $list): void {
    foreach ($list as $item) {
        try {
            $r = intdiv($item, 2);
        } catch (\Exception $e) {
            echo $name;  // an earlier iteration may have set it
            throw $e;
        }
        $name = 'x';
        echo $r, $name;
    }
}

function withDefault(array $list): void {
    foreach ($list as $item) {
        echo $previous ?? 'none';  // handles the first iteration
        $previous = $item;
    }
}
