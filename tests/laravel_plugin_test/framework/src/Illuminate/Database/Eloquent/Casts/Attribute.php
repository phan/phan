<?php

namespace Illuminate\Database\Eloquent\Casts;

// A minimal stand-in for laravel/framework 13.x's accessor and mutator object
class Attribute
{
    /** @var (callable)|null */
    public $get;

    /** @var (callable)|null */
    public $set;

    public function __construct(?callable $get = null, ?callable $set = null)
    {
        $this->get = $get;
        $this->set = $set;
    }

    public static function make(?callable $get = null, ?callable $set = null): static
    {
        return new static($get, $set);
    }

    /** @return static */
    public static function get(callable $get)
    {
        return new static($get);
    }

    /** @return static */
    public static function set(callable $set)
    {
        return new static(null, $set);
    }

    /** @return static */
    public function withoutObjectCaching()
    {
        return $this;
    }

    /** @return static */
    public function shouldCache()
    {
        return $this;
    }
}
