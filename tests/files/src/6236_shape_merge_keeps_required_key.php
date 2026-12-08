<?php

namespace NS6236;

/** @return list<?string> */
function cands(): array { return []; }

/**
 * Every branch leaves $names non-empty: key 0 stays required and the loop runs at least once
 */
function edit(?string $p, ?string $r, bool $b): ?string {
    $names = [$p];
    if ($r !== null) {
        $names = cands();
        if ($b) {
            $names = [null];
        } else {
            $names[] = null;
        }
    }
    '@phan-debug-var $names';
    foreach ($names as $name) {
        if ($b) { break; }
    }
    return $name;
}

/**
 * A non-empty-list in the other branch has the key 0
 * @param non-empty-list<?string> $l
 */
function nonEmptyList(bool $c, array $l): ?string {
    $names = [null];
    if ($c) {
        $names = $l;
    }
    '@phan-debug-var $names';
    foreach ($names as $name) {
        echo $name;
    }
    return $name;
}

/**
 * A list<T> in the other branch may be empty: the key 0 is possibly undefined
 * @param list<?string> $l
 */
function possiblyEmptyList(bool $c, array $l): ?string {
    $names = [null];
    if ($c) {
        $names = $l;
    }
    '@phan-debug-var $names';
    foreach ($names as $name) {
        echo $name;
    }
    return $name;
}

/**
 * One branch assigns []: the key 0 is possibly undefined
 */
function emptyArray(?string $p, bool $c): ?string {
    $names = [$p];
    if ($c) {
        $names = [];
    }
    '@phan-debug-var $names';
    foreach ($names as $name) {
        echo $name;
    }
    return $name;
}

/** @return array<int, string> */
function candsArray(): array { return []; }

/**
 * The other branch is a non-empty-array<int,string|null> after the append: still non-empty
 */
function editArray(?string $p, ?string $r, bool $b): ?string {
    $names = [$p];
    if ($r !== null) {
        $names = candsArray();
        if ($b) {
            $names = [null];
        } else {
            $names[] = null;
        }
    }
    '@phan-debug-var $names';
    foreach ($names as $name) {
        if ($b) { break; }
    }
    return $name;
}

/**
 * The other branch is a possibly-empty array<int,string>: the loop may run zero times
 */
function possiblyEmptyArray(?string $p, ?string $r): ?string {
    $names = [$p];
    if ($r !== null) {
        $names = candsArray();
    }
    '@phan-debug-var $names';
    foreach ($names as $name) {
        echo $name;
    }
    return $name;
}
