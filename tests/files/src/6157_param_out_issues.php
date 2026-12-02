<?php

namespace ParamOut6157;

/**
 * @param-out int $value (not passed by reference)
 * @param-out int $missing (not a parameter)
 * @phan-param-out array< $broken (Phan cannot read the type)
 * @param mixed $broken
 */
function bad_annotations(int $value, &$broken): void
{
    $broken = $value;
}

/**
 * @param array<mixed> $matches
 * @param-out ?array<int,string> $matches
 */
function nullable_out(string $s, ?array &$matches): bool
{
    $matches = $s === '' ? null : [$s];
    return $matches !== null;
}

/**
 * @param array<mixed> $matches
 */
function no_annotation(string $s, ?array &$matches = null): bool
{
    $matches = [$s];
    return true;
}

/**
 * The type after the call does not have to be compatible with the declared type of the parameter:
 * that is only checked for the value passed in.
 * @param-out string $value
 */
function replaces_type(array &$value): void
{
    $value = \implode(',', $value);
}

/**
 * @param mixed $ignored @phan-ignore-reference
 * @param-out int $ignored
 * @param mixed $output @phan-output-reference
 * @param-out int $output
 */
function phan_annotations(&$ignored, &$output): void
{
    $output = 1;
}

class C
{
    /** @phan-param-out int $x */
    public $prop;
    /** @param-out int $x (on a property: not reported, as for other annotations of other tools) */
    public $other;
}

function test(string $s, bool $flag): void
{
    if (nullable_out($s, $m1)) {
        echo $m1[0];
    }
    if (no_annotation($s, $m2)) {
        echo $m2[0];
    }
    $arr = [1, 2];
    replaces_type($arr);
    '@phan-debug-var $arr';
    $ignored = 'str';
    phan_annotations($ignored, $output);
    '@phan-debug-var $ignored, $output';
    if ($flag) {
        nullable_out($s, $maybe);
    }
    // (Only defined where the call was made)
    var_dump($maybe);
    nullable_out($s, $defined);
    var_dump($defined);
    bad_annotations(1, $broken);
    '@phan-debug-var $broken';
}
