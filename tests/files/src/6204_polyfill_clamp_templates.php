<?php

// A polyfill of clamp() for php < 8.6 (as in symfony/polyfill-php86) declares the return type with templates.
// They are resolved from the arguments, as they are for a function of any other name.

if (!function_exists('clamp')) {
    /**
     * @template V
     * @template L
     * @template H
     *
     * @param V $value
     * @param L $min
     * @param H $max
     *
     * @return V|L|H
     */
    function clamp(mixed $value, mixed $min, mixed $max): mixed
    {
        return $value < $min ? $min : ($value > $max ? $max : $value);
    }
}

function takes_int6204(int $page): int
{
    return $page;
}

function test6204(int $page): void
{
    $x = clamp($page, 1, 50);
    '@phan-debug-var $x';
    echo takes_int6204($x);
    echo count($x);
}
