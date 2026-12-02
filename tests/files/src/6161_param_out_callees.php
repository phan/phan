<?php

namespace ParamOut6161;

class A
{
    /**
     * @param mixed $out
     * @param-out string $out
     */
    public function fill(&$out): void
    {
        $out = 's';
    }
}

class B
{
    /**
     * @param mixed $out
     * @param-out int $out
     */
    public function fill(&$out): void
    {
        $out = 1;
    }
}

class NoAnnotation
{
    /** @param mixed $out */
    public function fill(&$out): void
    {
        $out = 1.5;
    }
}

// Each method that may be called gives its type: the union
function union_receiver(A|B $r): void
{
    $r->fill($out);
    '@phan-debug-var $out';
}

// One of them has no annotation: analyzed as without the annotations
function union_with_unannotated(A|NoAnnotation $r): void
{
    $out = false;
    $r->fill($out);
    '@phan-debug-var $out';
}

/**
 * @param mixed $o
 * @param-out int $o
 */
function int_out(&$o): void
{
    $o = 1;
}

/**
 * @param mixed $o
 * @param-out string $o
 */
function string_out(&$o): void
{
    $o = 's';
}

// A union of closures
function union_of_closures(bool $flag): void
{
    $f = $flag ? int_out(...) : string_out(...);
    $f($out);
    '@phan-debug-var $out';
}

/**
 * @param mixed $out
 * @param-out string $out
 */
function gen(&$out): \Generator
{
    $out = 'done';
    yield 1;
}

// The body of a generator runs when it is iterated: the argument keeps what it was, or gets the type of the annotation
function generator(): void
{
    $out = 1.5;
    $g = gen($out);
    '@phan-debug-var $out';
    $g2 = gen($created);
    '@phan-debug-var $created';
    echo \count([$g, $g2]);
}

// `?->` with a variable that is possibly undefined before the call: it keeps its types, and stays possibly undefined
function nullsafe_possibly_undefined(?A $w, bool $flag): void
{
    if ($flag) {
        $out = [];
    }
    $w?->fill($out);
    '@phan-debug-var $out';
}
