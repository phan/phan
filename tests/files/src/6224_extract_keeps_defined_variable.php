<?php

namespace NS6224;

/** @param array{separator?: string} $options */
function defaultFlags(array $options): string {
    $separator = 'default';
    extract($options);
    '@phan-debug-var $separator';
    return $separator;
}

/** @param array{separator?: string} $options */
function ifExists(array $options): string {
    $separator = 'default';
    extract($options, EXTR_IF_EXISTS);
    '@phan-debug-var $separator';
    return $separator;
}

/** @param array{separator?: string} $options */
function notDefinedBefore(array $options): string {
    extract($options);
    return $separator;
}

/** @param array{separator?: string} $options */
function possiblyDefinedBefore(array $options, bool $flag): string {
    if ($flag) {
        $separator = 'default';
    }
    extract($options);
    return $separator;
}

/** @param array{separator?: string} $options */
function unionType(array $options): array {
    $separator = 1;
    extract($options);
    '@phan-debug-var $separator';
    return $separator;
}

/** @param array{separator: string} $options */
function requiredKey(array $options): int {
    $separator = 1;
    extract($options);
    '@phan-debug-var $separator';
    return $separator;
}

/** @param array{separator?: string} $options */
function skip(array $options): int {
    $separator = 1;
    extract($options, EXTR_SKIP);
    '@phan-debug-var $separator';
    return $separator;
}
