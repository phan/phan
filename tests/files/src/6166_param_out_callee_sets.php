<?php

namespace ParamOut6166;

class CA
{
    /**
     * @param mixed $out
     * @param-out string $out
     */
    public function __construct(&$out)
    {
        $out = 's';
    }
}

class CB
{
    /**
     * @param mixed $out
     * @param-out int $out
     */
    public function __construct(&$out)
    {
        $out = 1;
    }
}

// The constructor of each class that `$class` may be
function new_with_several_classes(bool $flag): void
{
    $class = $flag ? CA::class : CB::class;
    $object = new $class($out);
    '@phan-debug-var $out';
    echo \get_class($object);
}

class M
{
    /**
     * @param mixed $o
     * @param-out int $o
     */
    public function fillInt(&$o): void
    {
        $o = 1;
    }

    /**
     * @param mixed $o
     * @param-out string $o
     */
    public function fillString(&$o): void
    {
        $o = 's';
    }
}

// Each method that a method name with known values may be
function dynamic_method_name(M $m, bool $flag): void
{
    $name = $flag ? 'fillInt' : 'fillString';
    $m->$name($out);
    '@phan-debug-var $out';
}

/**
 * A class that is not declared: the annotation is not used (as without it), for each of the forms
 * @param mixed $a
 * @param mixed $b
 * @param mixed $c
 * @psalm-param-out MissingClass $a
 * @phan-param-out MissingClass $b
 * @param-out MissingClass $c
 */
function undeclared_class(&$a, &$b, &$c): void
{
}

function use_undeclared(): void
{
    undeclared_class($a, $b, $c);
    '@phan-debug-var $a, $b, $c';
}

/** @template T = string */
class DBox
{
    /**
     * @param mixed $out
     * @param-out T $out
     * @return T
     */
    public function get(&$out)
    {
    }
}

class Sub extends DBox
{
}

/** @extends DBox<int> */
class IntBox extends DBox
{
}

/**
 * The default of the template type of the class, also with `(at)return T`, for a subclass and for a union with a subclass
 * @param DBox<int>|DBox $b
 */
function defaults($b, Sub $s, IntBox|Sub $u, IntBox|DBox $v): void
{
    $b->get($b_out);
    $s->get($s_out);
    $u->get($u_out);
    $v->get($v_out);
    '@phan-debug-var $b_out, $s_out, $u_out, $v_out';
}
