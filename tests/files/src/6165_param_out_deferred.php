<?php

namespace ParamOut6165;

/**
 * @param mixed $out
 * @param-out string $out
 */
function gen(&$out): \Generator
{
    $out = 'x';
    yield 1;
}

class W
{
    /**
     * A generator method that may be overridden (by one that is not a generator): the body may not run now either way
     * @param mixed $out
     * @param-out string $out
     */
    public function fill(&$out): \Generator
    {
        $out = 'x';
        yield 1;
    }
}

class Writer
{
    /**
     * @param mixed $out
     * @param-out string $out
     */
    public function write(&$out): void
    {
        $out = 'x';
    }
}

function overridable_generator_method(W $w): void
{
    $out = 7;
    $g = $w->fill($out);
    '@phan-debug-var $out';
    echo \get_class($g);
}

// A null offset keeps null as an alternative when the body may not run
function null_offset(?Writer $w): void
{
    $a = ['k' => null];
    $g = gen($a['k']);
    '@phan-debug-var $a';
    $b = ['k' => null];
    $w?->write($b['k']);
    '@phan-debug-var $b';
    echo \get_class($g);
}
