<?php

namespace NS6200;

// A line comment ends at a carriage return as well: the two declarations at the end of this file have one after their comment.

/**
 * @param object $a
 * @param object $b
 * @phpstan-param AfterComment $a
 * @phpstan-param BeforeComment $b
 */
function f($a, $b) {
    '@phan-debug-var $a, $b';
}

class AfterComment // a comment after the name{}
class // a comment before the nameBeforeComment {}
