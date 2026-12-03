<?php

/**
 * An object of a generic class without template arguments: a template type without a default or a bound is mixed
 * for the (at)param-out annotation, instead of the annotation not being used.
 * @template T
 */
class Box6184
{
    /**
     * @param mixed $out
     * @param-out array<T> $out
     */
    public function fill(&$out): void
    {
        $out = [];
    }

    /**
     * @param mixed $out
     * @param-out T $out
     */
    public function one(&$out): void
    {
        $out = 1;
    }
}

/** @template T = string */
class DefaultBox6184
{
    /**
     * @param mixed $out
     * @param-out array<T> $out
     */
    public function fill(&$out): void
    {
        $out = [];
    }
}

/** @template T of Countable */
class BoundBox6184
{
    /**
     * @param mixed $out
     * @param-out array<T> $out
     */
    public function fill(&$out): void
    {
        $out = [];
    }
}

/** @extends Box6184<int> */
class IntBox6184 extends Box6184
{
}

function new_bare_receiver_6184(): void
{
    $b = new Box6184();
    $b->fill($out);
    '@phan-debug-var $out';
}

function bare_receivers_6184(Box6184 $b, DefaultBox6184 $d, BoundBox6184 $c, IntBox6184 $i): void
{
    $b->fill($from_mixed);
    $b->one($one_mixed);
    $d->fill($from_default);
    $c->fill($from_bound);
    $i->fill($from_extends);
    '@phan-debug-var $from_mixed, $one_mixed, $from_default, $from_bound, $from_extends';
}

/**
 * @param Box6184<int> $b
 * @param Box6184<int>|Box6184 $u
 */
function explicit_receivers_6184(Box6184 $b, $u): void
{
    $b->fill($from_int);
    $b->one($one_int);
    $u->fill($from_union);
    '@phan-debug-var $from_int, $one_int, $from_union';
}
