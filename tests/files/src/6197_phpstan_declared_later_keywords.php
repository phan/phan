<?php

namespace NS6197;

// Each kind of declaration is found before it is parsed.
// A comment between a keyword and the name of a declaration can contain another keyword and a name: that name is not declared.

/**
 * @param object $c
 * @param object $i
 * @param string $t
 * @param object $e
 * @param array $hidden
 * @param object $visible
 * @param array $hidden2
 * @param object $visible2
 * @phpstan-param LaterClass $c
 * @phpstan-param LaterInterface $i
 * @phpstan-param class-string<LaterTrait> $t
 * @phpstan-param LaterEnum $e
 * @phpstan-param Hidden $hidden
 * @phpstan-param Visible $visible
 * @phpstan-param HiddenToo $hidden2
 * @phpstan-param VisibleToo $visible2
 */
function f($c, $i, $t, $e, $hidden, $visible, $hidden2, $visible2) {
    '@phan-debug-var $c, $i, $t, $e, $hidden, $visible, $hidden2, $visible2';
}

class LaterClass {}
interface LaterInterface {}
trait LaterTrait {}
enum LaterEnum {}
class /* enum Hidden */ Visible {}
interface // trait HiddenToo
    VisibleToo {}
