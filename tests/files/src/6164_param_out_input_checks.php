<?php

namespace ParamOut6164;

/**
 * @param-out string $out
 */
function fa(array &$out): void
{
    $out = 'a';
}

/**
 * @param-out string $out
 */
function fb(array &$out): void
{
    $out = 'b';
}

class A
{
    /** @param-out string $out */
    public function fill(array &$out): void
    {
        $out = 'a';
    }
}

class B
{
    /** @param-out string $out */
    public function fill(array &$out): void
    {
        $out = 'b';
    }
}

// Each function that the call may call checks the argument as it is passed, before any of them assigns it the type of its annotation
class P
{
    public array|string $p = [];
    public static array|string $sp = [];

    public function closures(bool $flag): void
    {
        $f = $flag ? fa(...) : fb(...);
        $arr = ['k' => []];
        $f($arr['k']);
        '@phan-debug-var $arr';
        $v = [];
        $f($v);
        '@phan-debug-var $v';
        $f($this->p);
        $f(self::$sp);
        $p = $this->p;
        '@phan-debug-var $p';
        echo \strlen($p);
    }

    public function receivers(A|B $r): void
    {
        $v = [];
        $r->fill($v);
        '@phan-debug-var $v';
    }

    public function callableStrings(): void
    {
        $f = 'ParamOut6164\fa';
        if (\rand(0, 1)) {
            $f = 'ParamOut6164\fb';
        }
        $w = [];
        $f($w);
        '@phan-debug-var $w';
    }
}

// Still reported: the argument is checked as it is passed
function wrong_input(): void
{
    $s = 'str';
    fa($s);
}
