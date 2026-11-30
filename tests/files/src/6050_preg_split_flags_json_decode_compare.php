<?php

namespace NS6050;

function split_words(string $s, int $flags): void {
    $plain = preg_split('/\s+/u', $s);
    '@phan-debug-var $plain';
    $offsets = preg_split('/\s+/u', $s, -1, PREG_SPLIT_OFFSET_CAPTURE | PREG_SPLIT_NO_EMPTY);
    '@phan-debug-var $offsets';
    $no_empty = preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);
    '@phan-debug-var $no_empty';
    $unknown = preg_split('/\s+/u', $s, -1, $flags);
    '@phan-debug-var $unknown';
    if ($offsets === false) {
        return;
    }
    foreach ($offsets as [$word, $offset]) {
        echo $word, $offset;
    }
    if ($plain !== false) {
        foreach ($plain as [$word, $offset]) {  // must still be reported
            echo $word, $offset;
        }
    }
}

function decode_config(string $raw): bool {
    $value = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
    if ($value === null || $value == 'x') {
        return false;
    }
    return $value === false;
}

/** @param array<string,mixed> $phpdoc_array */
function compare_arrays(array $a, $phpdoc_array): void {
    var_export($a === false);  // must still be reported
    var_export($phpdoc_array === false);  // must still be reported
}

function check_date_errors(): bool {
    $errors = \DateTimeImmutable::getLastErrors();
    '@phan-debug-var $errors';
    if ($errors !== false) {
        return $errors['warning_count'] > 0 || $errors['error_count'] > 0;
    }
    $errors = date_get_last_errors();
    return $errors !== false && $errors['errors'] !== [];
}
