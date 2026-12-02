<?php

namespace ParamOut6160;

class Writer
{
    /**
     * @param mixed $out
     * @param-out string $out
     */
    public function fill(&$out): void
    {
        $out = 'x';
    }
}

// A call with `?->` on something that can be null may not happen: the argument may keep what it was,
// and a variable that the call would define is possibly undefined.
function nullsafe(?Writer $w, Writer $always): void
{
    $out = [];
    $w?->fill($out);
    '@phan-debug-var $out';
    $w?->fill($fresh);
    '@phan-debug-var $fresh';
    echo $fresh;
    // Not for a receiver that cannot be null
    $known = [];
    $always?->fill($known);
    '@phan-debug-var $known';
}

/** @template T */
class Box
{
    /**
     * @param mixed $out
     * @param-out T $out
     */
    public function get(&$out): void
    {
    }
}

/**
 * The template type of the class is the union of its types for each class of the object.
 * @param Box<int>|Box<string> $b
 */
function union_receiver($b): void
{
    $b->get($o);
    '@phan-debug-var $o';
}

/**
 * The template types are inferred from the arguments as they are passed (before the call assigns `$x`)
 * @template T
 * @param T $x
 * @param-out int $x
 * @param mixed $old
 * @param-out T $old
 */
function save(&$x, &$old): void
{
    $old = $x;
    $x = 1;
}

function before_outputs(): void
{
    $values = ['k' => 'str'];
    save($values['k'], $old);
    '@phan-debug-var $values, $old';
}

/**
 * A template type that is not known for the call, without a bound: the annotation is not used for the call,
 * and the argument is analyzed as without it.
 * @template T
 * @param mixed $out
 * @param-out T $out
 */
function unresolved(&$out): void
{
    $out = 1;
}

function not_used(): void
{
    $s = 'str';
    unresolved($s);
    '@phan-debug-var $s';
}
