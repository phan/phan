<?php
namespace NS6089;

use function assert as check;
use function strlen as length;

/** @param list<int> $items */
function aliased_assert(array $items): void {
    foreach ($items as $item) {
        // Not evaluated when assertions are disabled: no report, as with assert() itself
        check(strlen($previous) > 0);
        $previous = (string)$item;
    }
}

/** @param list<int> $items */
function plain_assert(array $items): void {
    foreach ($items as $item) {
        assert(strlen($previous) > 0);
        $previous = (string)$item;
    }
}

/** @param list<int> $items */
function other_alias(array $items): void {
    foreach ($items as $item) {
        // An alias of another function is always evaluated: reported
        echo length($previous);
        $previous = (string)$item;
    }
}
