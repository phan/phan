<?php

namespace NS6232;

class Rec {
    /** @var string */
    public $code = '';
}

/** @return mixed */
function source() {
    return $GLOBALS['x'];
}

function elvis(): void {
    [$c, $u] = source();
    echo $u ?: $c;
    // $u was only read: it is mixed again, not the falsey values of the branch that used $c.
    '@phan-debug-var $u';
}

/** @param mixed $m */
function elvis_param($m, string $default): void {
    echo $m ?: $default;
    '@phan-debug-var $m';
}

/** @param mixed $row */
function empty_dim_of_mixed($row): void {
    if (empty($row['code'])) {
        // $row may be null, a string or an ArrayAccess object: it is not known to be an array with a falsey 'code'.
        '@phan-debug-var $row';
        return;
    }
    '@phan-debug-var $row';
}

function empty_dim_of_array(array $row): void {
    if (empty($row['code'])) {
        // An array: the falsey values of the element are known here.
        '@phan-debug-var $row';
        return;
    }
    '@phan-debug-var $row';
}

function declared_types(?string $s, int|false $i, string $default): void {
    // Declared types keep their precision.
    echo $s ?: $default;
    echo $i ?: $default;
    '@phan-debug-var $s, $i';
    if (!$s) {
        '@phan-debug-var $s';
    }
}

/** @param mixed $m */
function falsy_branch($m): void {
    if (!$m) {
        // Inside the falsey branch the value is still one of the falsey values.
        '@phan-debug-var $m';
    }
}

/** @param ?mixed $m */
function test6232NullableMixedStaysNullable($m, array $default): array {
    $x = $m ?: $default;
    '@phan-debug-var $m';
    echo $m['k']; // still PhanTypeArraySuspiciousNullable: the phpdoc says $m may be null
    return $x;
}
