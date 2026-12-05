<?php

namespace NS6199;

// Each kind of declaration is found before it is parsed, in a file without a comment between a keyword and a name
// (the declarations are then found with one search per keyword).

/**
 * @param object $c
 * @param object $i
 * @param string $t
 * @param object $e
 * @param array $missing
 * @phpstan-param LaterClass $c
 * @phpstan-param LaterInterface $i
 * @phpstan-param class-string<LaterTrait> $t
 * @phpstan-param LaterEnum $e
 * @phpstan-param NotDeclared $missing
 */
function f($c, $i, $t, $e, $missing) {
    '@phan-debug-var $c, $i, $t, $e, $missing';
}

final class LaterClass {}
interface LaterInterface {}
trait LaterTrait {}
enum LaterEnum {}
