<?php

namespace NS6198R;

// A readonly class is found before it is parsed.

/**
 * @param object $r
 * @phpstan-param ShapeReadonly $r
 */
function f($r) {
    '@phan-debug-var $r';
}

readonly class ShapeReadonly {}
