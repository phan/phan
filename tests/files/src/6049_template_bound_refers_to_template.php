<?php

namespace NS6049;

use Closure;

/**
 * @template TException of \Throwable
 * @template TExceptionValue of TException|class-string<TException>|string
 * @param TExceptionValue $exception
 */
function my_throw_if(bool $cond, $exception): void {}

/**
 * A bound that refers to a template type declared after it
 * @template TValue of TItem[]
 * @template TItem of \Countable
 * @param TValue $values
 */
function counts(array $values): void {}

/**
 * As in Laravel 13
 *
 * @template TValue
 * @template TParams of mixed
 * @template TException of \Throwable
 * @template TExceptionValue of TException|class-string<TException>|string
 *
 * @param  TValue  $condition
 * @param  Closure(TParams): TExceptionValue|TExceptionValue  $exception
 * @param  TParams  ...$parameters
 * @return ($condition is true ? never : ($condition is non-empty-mixed ? never : TValue))
 *
 * @throws TException
 */
function throw_if($condition, $exception = 'RuntimeException', ...$parameters)
{
    if ($condition) {
        if ($exception instanceof Closure) {
            $exception = $exception(...$parameters);
        }
        throw is_string($exception) ? new \RuntimeException($exception) : $exception;
    }
    return $condition;
}

/**
 * An unbounded template type in a bound is any type, in the place where it is
 * @template T
 * @template TValue of T[]
 * @param TValue $values
 */
function arrays($values): void {}

/**
 * A chain of bounds
 * @template T0 of T1
 * @template T1 of T2
 * @template T2 of T3
 * @template T3 of \Throwable
 * @param T0 $e
 * @return T0
 */
function chain($e) {
    return $e;
}

/**
 * Bounds that refer to each other
 * @template A of B
 * @template B of A
 * @param A $a
 * @return A
 */
function cycle($a) {
    return $a;
}

/**
 * @template TItem
 * @param TItem $item
 */
function callerWithSameName($item): void {
    counts($item);  // must still be reported: this TItem is another template type, and is not an array
}

function test(bool $b, \ArrayObject $o): void {
    arrays([1, 'x']);
    arrays(1);  // must still be reported
    echo get_class(chain(new \RuntimeException('x')));
    chain(new \stdClass());  // must still be reported
    cycle(1);
    my_throw_if(true, new \RuntimeException('oops'));
    my_throw_if(true, \RuntimeException::class);
    my_throw_if(true, 'msg');
    my_throw_if(true, 5);  // must still be reported
    my_throw_if(true, new \stdClass());  // must still be reported
    counts([$o]);
    counts([new \stdClass()]);  // must still be reported
    throw_if($b, new \RuntimeException('oops'));
    throw_if($b, \LogicException::class);
    throw_if($b, 'message');
    throw_if($b, fn () => new \RuntimeException('closure'));
    throw_if($b, fn (string $x) => new \RuntimeException($x), 'parameter');
}
