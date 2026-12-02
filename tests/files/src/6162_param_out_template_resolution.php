<?php

namespace ParamOut6162;

/** @template T = string */
class DBox
{
    /**
     * @param mixed $out
     * @param-out T $out
     */
    public function get(&$out): void
    {
    }
}

/** @template T of \Countable */
class CBox
{
    /**
     * @param mixed $out
     * @param-out T $out
     */
    public function get(&$out): void
    {
    }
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
 * An object without template arguments: the default, or the bound, of the template type of the class.
 * Without either, the annotation is not used for the call.
 * @param DBox<int>|DBox $d
 * @param CBox<\ArrayObject>|CBox $c
 * @param Box<int>|Box $b
 */
function bare_receivers($d, $c, $b): void
{
    $d->get($from_default);
    $c->get($from_bound);
    $b->get($unknown);
    '@phan-debug-var $from_default, $from_bound, $unknown';
}

/**
 * @template U
 * @param U $value
 * @param mixed $out
 * @param-out U $out
 */
function copy_value($value, &$out): void
{
    $out = $value;
}

/**
 * The template type of the callee is the template type of the caller
 * @template T
 * @param T $value
 * @return T
 */
function caller_template($value)
{
    copy_value($value, $out);
    '@phan-debug-var $out';
    return $out;
}

/**
 * A closure created from a method is not resolved with the type of the object (a limitation): as without the annotation
 * @param Box<int> $box
 */
function closure_of_method(Box $box): void
{
    $get = $box->get(...);
    $get($out);
    '@phan-debug-var $out';
}
