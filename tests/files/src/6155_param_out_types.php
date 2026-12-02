<?php

namespace ParamOut6155;

// (Only used in an `@param-out` annotation)
use ArrayIterator;

// The type of `@param-out` can use the template types of the function and of the class, and `static`.

/**
 * @template T
 * @param T $value
 * @param mixed $out
 * @param-out list<T> $out
 */
function wrap($value, &$out): void
{
    $out = [$value];
}

/**
 * @template T
 * @param array<string,T> $values
 * @param-out list<T> $values
 */
function reindex(array &$values): void
{
    $values = \array_values($values);
}

/**
 * @template T of \Countable
 * @param mixed $out
 * @param-out T $out
 */
function unknown_template(&$out): void
{
    $out = new \ArrayObject();
}

/**
 * @template TValue
 */
class Box
{
    /** @param TValue $value */
    public function __construct(public $value)
    {
    }

    /**
     * @param mixed $out
     * @param-out TValue $out
     */
    public function get(&$out): void
    {
        $out = $this->value;
    }

    /**
     * @param mixed $out
     * @param-out static $out
     */
    public function copyTo(&$out): void
    {
        $out = clone $this;
    }

    /**
     * @param mixed $out
     * @param-out static $out
     */
    public static function make(&$out): void
    {
        $out = new static(null);
    }
}

/** @extends Box<int> */
class IntBox extends Box
{
}

/**
 * Variadic parameters passed by reference
 * @param mixed ...$outs
 * @param-out int ...$outs
 */
function set_all(&...$outs): void
{
    foreach ($outs as &$out) {
        $out = 1;
    }
}

/**
 * @param mixed $it
 * @param-out ArrayIterator $it
 */
function iterator(&$it): void
{
    $it = new \ArrayIterator([]);
}

function test(\stdClass $o): void
{
    iterator($it);
    '@phan-debug-var $it';
    wrap($o, $wrapped);
    '@phan-debug-var $wrapped';
    $values = ['a' => 1.5, 'b' => 2.5];
    reindex($values);
    '@phan-debug-var $values';
    // The bound, when the template type is not known for the call
    unknown_template($countable);
    '@phan-debug-var $countable';

    $box = new Box('str');
    $box->get($from_box);
    '@phan-debug-var $from_box';
    $int_box = new IntBox(1);
    $int_box->get($from_int_box);
    '@phan-debug-var $from_int_box';
    $int_box->copyTo($copy);
    '@phan-debug-var $copy';
    IntBox::make($made);
    '@phan-debug-var $made';

    set_all($a, $b);
    '@phan-debug-var $a, $b';
}

// The precedence of the prefixed annotations, as for `@param`: phan- over phpstan- and psalm- over the plain annotation.
/**
 * @param mixed $a
 * @param mixed $b
 * @param mixed $c
 * @param-out string $a
 * @phpstan-param-out int $a
 * @param-out string $b
 * @psalm-param-out float $b
 * @phan-param-out bool $b
 * @phpstan-param-out int $c
 * @param-out string $c
 */
function prefixes(&$a, &$b, &$c): void
{
    $a = 1;
    $b = true;
    $c = 2;
}

/**
 * Not understood by Phan: ignored, and not reported (written for another tool)
 * @param mixed $a
 * @param mixed $b
 * @param-out ($a is int ? string : int) $a
 * @phpstan-param-out UnknownAlias $b
 */
function not_understood(&$a, &$b): void
{
    $a = 1;
    $b = 2;
}

function test_prefixes(): void
{
    prefixes($x, $y, $z);
    '@phan-debug-var $x, $y, $z';
    not_understood($p, $q);
    '@phan-debug-var $p, $q';
}
