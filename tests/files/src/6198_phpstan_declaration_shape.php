<?php

namespace NS6198;

// The word after `class` in prose is not a declaration: this class handles requests.
// Each declaration below (`readonly class` is in tests/php82_files) is found before it is parsed, in every shape that a declaration has.

/**
 * @param array $prose
 * @param object $a
 * @param object $b
 * @param object $c
 * @param object $i
 * @param object $e
 * @param object $f
 * @param object $g
 * @phpstan-param handles $prose
 * @phpstan-param ShapeExtends $a
 * @phpstan-param ShapeNextLine $b
 * @phpstan-param ShapeComment $c
 * @phpstan-param ShapeInterface $i
 * @phpstan-param ShapeEnum $e
 * @phpstan-param ShapeFinal $f
 * @phpstan-param ShapeAbstract $g
 */
function f($prose, $a, $b, $c, $i, $e, $f, $g) {
    '@phan-debug-var $prose, $a, $b, $c, $i, $e, $f, $g';
    return 'this class handles requests';
}

class ShapeBase {}
class ShapeExtends extends ShapeBase {}
class ShapeNextLine
{
}
class ShapeComment /* c */ {}
interface ShapeParent {}
interface ShapeInterface extends ShapeParent {}
enum ShapeEnum: int {
    case One = 1;
}
final class ShapeFinal {}
abstract class ShapeAbstract {}
