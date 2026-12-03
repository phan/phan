<?php

// `new C()` is the type `C` (not `C<mixed>`) when no template argument was inferred and the class type without
// template arguments gives each template type `mixed` (a default of `mixed`, or no default and no bound).

namespace NS6180;

class Foo {}

/** @template T = mixed */
class MixedDefault
{
    public function __construct()
    {
    }

    /** @return T */
    public function get()
    {
        throw new \RuntimeException();
    }
}

/** @template T */
class NoDefault
{
    /** @suppress PhanGenericConstructorTypes */
    public function __construct()
    {
    }

    /** @return T */
    public function get()
    {
        throw new \RuntimeException();
    }
}

/** @template T = int */
class IntDefault
{
    public function __construct()
    {
    }

    /** @return T */
    public function get()
    {
        throw new \RuntimeException();
    }
}

/**
 * @template T of Foo
 * @suppress PhanGenericConstructorTypes
 */
class Bounded
{
    public function __construct()
    {
    }

    /** @return T */
    public function get()
    {
        throw new \RuntimeException();
    }
}

/**
 * @template TKey = mixed
 * @template TValue = mixed
 */
class Pair
{
    /** @param int $size */
    public function __construct(int $size = 0)
    {
        echo $size;
    }

    /** @return TValue */
    public function value()
    {
        throw new \RuntimeException();
    }
}

/**
 * @template TKey = mixed
 * @template TValue = mixed
 */
class FromArray
{
    /** @param array<TKey,TValue> $values */
    public function __construct(array $values)
    {
        echo \count($values);
    }
}

/**
 * @param MixedDefault<mixed> $written
 */
function test_new(MixedDefault $bare, MixedDefault $written): void
{
    $x = new MixedDefault();
    '@phan-debug-var $x';
    $x = (new MixedDefault())->get();
    '@phan-debug-var $x';
    $x = $bare->get();
    '@phan-debug-var $x';
    '@phan-debug-var $written';
    $x = new NoDefault();
    '@phan-debug-var $x';
    $x = new Pair();
    '@phan-debug-var $x';
    $x = (new Pair())->value();
    '@phan-debug-var $x';
    // Not changed: a template argument that is inferred, or that is not mixed
    $x = new FromArray(['a' => new Foo()]);
    '@phan-debug-var $x';
    $x = new IntDefault();
    '@phan-debug-var $x';
    $x = new Bounded();
    '@phan-debug-var $x';
    echo \intdiv((new IntDefault())->get(), 2);
}

/** @return Pair<mixed,mixed> */
function written_return(): Pair
{
    return new Pair();
}

function test_written(): void
{
    $x = written_return();
    '@phan-debug-var $x';
}

/** @template T */
class Seeded
{
    /** @var T */
    public $v;
    /** @param T $v */
    public function __construct($v)
    {
        $this->v = $v;
    }
}

/**
 * @param Seeded<int> $seed
 * @param mixed $value
 */
function test_new_from_object(Seeded $seed, $value): void
{
    // Not `\Seeded<int>`: the template parameter types of $seed are not the ones of the new object
    $x = new $seed($value);
    '@phan-debug-var $x';
}
