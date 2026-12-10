<?php
// The template types of a generic class are inferred from the (at)param types of its constructor
// when `new` is analyzed before the constructor's declaration is (here, the default of a parameter of a method declared first).
// No PhanGenericConstructorTypes at the `new` or at the constructor.
namespace NS6244;

class Consumer
{
    public function run(?Pair $pair = new Pair('a', 'b')): void
    {
        '@phan-debug-var $pair';
    }
}

/**
 * @template TFirst of string
 * @template TSecond of string
 */
class Pair
{
    /** @var TFirst */
    public $first;
    /** @var TSecond */
    public $second;

    /**
     * @param TFirst $first
     * @param TSecond $second
     */
    public function __construct($first, $second)
    {
        $this->first = $first;
        $this->second = $second;
    }
}
