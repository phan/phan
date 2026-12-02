<?php

namespace ParamOut6156;

// `@param-out` is inherited like `@param`, by a method that overrides another one without an `@param-out` of its own.

interface Matcher
{
    /**
     * @param mixed $matches
     * @param-out array<int,string> $matches
     */
    public function match(string $s, &$matches): bool;
}

class Base implements Matcher
{
    public function match(string $s, &$matches): bool
    {
        $matches = [$s];
        return true;
    }

    /**
     * @param mixed $count
     * @param-out int $count
     */
    public function count(&$count): void
    {
        $count = 1;
    }
}

class Child extends Base
{
    /** @inheritDoc */
    public function count(&$count): void
    {
        $count = 2;
    }
}

class OwnAnnotation extends Base
{
    /**
     * @param mixed $count
     * @param-out positive-int $count
     */
    public function count(&$count): void
    {
        $count = 3;
    }
}

class NotByReference extends Base
{
    /** Overrides with a parameter that is not passed by reference: nothing is inherited for it */
    public function match(string $s, &$matches, &$extra = null): bool
    {
        $matches = [];
        $extra = 'x';
        return false;
    }
}

class Inherits extends Child
{
}

function test(Matcher $m, Base $b, Child $c, OwnAnnotation $o, Inherits $i, NotByReference $n): void
{
    $m->match('a', $from_interface);
    '@phan-debug-var $from_interface';
    $b->match('a', $from_base);
    '@phan-debug-var $from_base';
    $c->count($from_child);
    '@phan-debug-var $from_child';
    $o->count($from_own);
    '@phan-debug-var $from_own';
    $i->count($from_inherited);
    '@phan-debug-var $from_inherited';
    $n->match('a', $from_override, $extra);
    '@phan-debug-var $from_override, $extra';
}
