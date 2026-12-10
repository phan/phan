<?php
// When a foreach loop may run no iterations, the types from before the loop are merged with the types after its body.
// Statements at the start of the body must not change the types that are merged for no iterations:
// $value is not null before the loop, and every assignment in the loop is followed by a null check that throws,
// so it is not null after the loop.
namespace NS6247;

function takesArray(array $a): void {}
function maybeArray(): ?array { return rand(0, 1) ? ['v' => 1] : null; }
function check(mixed $v): bool { return (bool)$v; }

// A continue guarded by a truthy offset of a value of unknown type, in a loop inside an if
function continueOnOffsetInIf(array $rows, bool $b): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    if ($b) {
        foreach ($rows as $row) {
            if (!$row['enabled']) { continue; }
            $value = maybeArray();
            if ($value === null) { throw new \Exception(); }
        }
        takesArray($value);
    }
}

// The offset does not need to be of the loop value
function continueOnOffsetOfMixedInIf(array $rows, bool $b, mixed $m): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    if ($b) {
        foreach ($rows as $_) {
            if (!$m['x']) { continue; }
            $value = maybeArray();
            if ($value === null) { throw new \Exception(); }
        }
        takesArray($value);
    }
}

// The same loop outside of an if
function continueOnOffset(array $rows): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    foreach ($rows as $row) {
        if (!$row['enabled']) { continue; }
        $value = maybeArray();
        if ($value === null) { throw new \Exception(); }
    }
    takesArray($value);
}

// A continue guarded by a truthy loop value, or by a call
function continueOnValueInIf(array $rows, bool $b): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    if ($b) {
        foreach ($rows as $row) {
            if (!$row) { continue; }
            $value = maybeArray();
            if ($value === null) { throw new \Exception(); }
        }
        takesArray($value);
    }
}

function continueOnCallInIf(array $rows, bool $b): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    if ($b) {
        foreach ($rows as $row) {
            if (!check($row)) { continue; }
            $value = maybeArray();
            if ($value === null) { throw new \Exception(); }
        }
        takesArray($value);
    }
}

// The assignment is the first statement of the body
function assignmentFirst(array $rows): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    foreach ($rows as $_) {
        $value = maybeArray();
        if ($value === null) { throw new \Exception(); }
    }
    takesArray($value);
}

// Still reported: $value may be null after the loop
function notChecked(array $rows): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    foreach ($rows as $row) {
        if (!$row['enabled']) { continue; }
        $value = maybeArray();
    }
    takesArray($value);
}

function continueWhenNull(array $rows): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    foreach ($rows as $_) {
        $value = maybeArray();
        if ($value === null) { continue; }
    }
    takesArray($value);
}

// Still reported: null leaves the loop at a break
function breakWhenNull(array $rows): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    foreach ($rows as $_) {
        $value = maybeArray();
        if ($value === null) { break; }
    }
    takesArray($value);
}

// The assignment and its check are in an inner loop
function nestedLoops(array $rows): void {
    $value = maybeArray();
    if ($value === null) { throw new \Exception(); }
    foreach ($rows as $row) {
        foreach ($row as $_) {
            $value = maybeArray();
            if ($value === null) { throw new \Exception(); }
        }
    }
    takesArray($value);
}

// After the loop, the value variable has its type from the end of the body, also when it is assigned after a branch
/** @param list<int> $ints */
function valueAssignedAfterBranch(array $ints, bool $b): void {
    foreach ($ints as $v) {
        if ($b) { echo "b\n"; }
        $v = (string)$v;
        echo $v;
    }
    '@phan-debug-var $v';
}

// The types from before the loop are still merged for no iterations
function noIterations(array $rows): ?int {
    $count = null;
    foreach ($rows as $row) {
        $count = 1;
        echo $row;
    }
    '@phan-debug-var $count';
    return $count;
}
