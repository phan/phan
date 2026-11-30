<?php

// A template type is not inferred from the types of an argument that another type in the union type of the parameter accepts:
// `null` for `T|null`, `Entity` for `TCollection|Entity|null`, an array for `T|array|class-string<T>`,
// a Closure for `(callable(T): bool)|T`.

namespace NS6057;

interface Identity {}
class User implements Identity {}

/** @template T of Identity */
class UserSession
{
    /** @param T|null $identity */
    public function setIdentity($identity): void
    {
        var_dump($identity);
    }
}

function test_session(UserSession $session, ?User $user): void
{
    $session->setIdentity(null);
    $session->setIdentity($user);
    $session->setIdentity(new User());
    $session->setIdentity(new \stdClass());  // must still be reported
}

interface Condition {}
class ConditionImpl implements Condition {}

/**
 * @template T of Condition
 * @param T|array|class-string<T>|null $condition
 * @return ?T
 */
function normalize_condition(Condition|array|string|null $condition): ?Condition
{
    return $condition instanceof Condition ? $condition : null;
}

function test_condition(): void
{
    normalize_condition(['class' => ConditionImpl::class]);
    normalize_condition(null);
    $c = normalize_condition(ConditionImpl::class);
    '@phan-debug-var $c';
    $c = normalize_condition(new ConditionImpl());
    '@phan-debug-var $c';
    normalize_condition(new \stdClass());  // must still be reported
}

class EntityCollection {}
class ProductCollection extends EntityCollection {}
class Entity {}

/**
 * @template TCollection of EntityCollection
 * @param TCollection|Entity|null $data
 * @return ($data is Entity ? array : TCollection)
 */
function encode($data)
{
    throw new \RuntimeException(\serialize($data));
}

function test_encode(Entity $entity, ?Entity $nullable_entity, ProductCollection $products, Entity|ProductCollection $either): void
{
    encode($entity);
    encode($nullable_entity);
    encode($either);
    $r = encode($products);
    '@phan-debug-var $r';
    encode(new \stdClass());  // must still be reported
}

class Element
{
    public int $id = 0;
}

/**
 * @template T of Element
 * @param (callable(T): bool)|T|bool $key
 * @return T
 */
function contains($key)
{
    throw new \RuntimeException(\gettype($key));
}

function test_contains(): void
{
    $r = contains(static fn(Element $e): bool => $e->id === 1);
    '@phan-debug-var $r';
    $r = contains(new Element());
    '@phan-debug-var $r';
    contains(true);
    contains(new \stdClass());  // must still be reported
}

/**
 * @template T
 * @param T|(\Closure(): T) $value
 * @return T
 */
function value($value)
{
    return $value instanceof \Closure ? $value() : $value;
}

/**
 * @template T
 * @param T $value
 * @return T
 */
function identity_with_default($value = [])
{
    return $value;
}

function test_value(): void
{
    $r = value(static fn(): int => 5);
    '@phan-debug-var $r';
    $r = value('x');
    '@phan-debug-var $r';
    // The type of the default value of the parameter is not another type of the parameter
    $r = identity_with_default([1]);
    '@phan-debug-var $r';
}

// A template type with a bound in a union of template types only gets the argument types that satisfy its bound
/**
 * @template-covariant T
 * @template-covariant R
 */
interface PromiseLike {}

/** @implements PromiseLike<mixed,mixed> */
class RejectedPromise implements PromiseLike {}

class Create
{
    /**
     * @template TReason
     * @template TPromise of PromiseLike<mixed, mixed>
     * @param TReason|TPromise $reason
     * @return ($reason is PromiseLike ? TPromise : PromiseLike<never, TReason>)
     */
    public static function rejectionFor($reason): PromiseLike
    {
        return $reason instanceof PromiseLike ? $reason : new RejectedPromise();
    }

    /**
     * @template TPromise of PromiseLike<mixed, mixed>
     * @param TPromise $promise
     * @return TPromise
     */
    public static function only($promise)
    {
        return $promise;
    }
}

function test_promises(): void
{
    $p = Create::rejectionFor(new \RuntimeException('x'));
    '@phan-debug-var $p';
    $p = Create::rejectionFor('reason');
    '@phan-debug-var $p';
    $p = Create::rejectionFor(new RejectedPromise());
    '@phan-debug-var $p';
    Create::only(new \RuntimeException('x'));  // must still be reported
}

// A nullable argument: the object goes to the template type with the bound `object`, and null to the other one
/**
 * @template T of object = \ArrayObject
 * @template U
 * @param T|U $value
 * @return T
 */
function pick_object($value)
{
    throw new \RuntimeException(\gettype($value));
}

function test_pick_object(?\stdClass $object): void
{
    $r = pick_object($object);
    '@phan-debug-var $r';
}

// An argument is only taken by another type of the parameter if that type accepts all of its values.
/**
 * @template T
 * @param T|class-string $value
 * @return T
 */
function value_or_class($value)
{
    return $value;
}

/**
 * @template T = float
 * @param T|array{value:int} $value
 * @return T
 */
function value_or_shape($value)
{
    throw new \RuntimeException(\gettype($value));
}

/**
 * @template T
 * @param T|(callable():T) $value
 * @return T
 */
function value_or_callable($value)
{
    throw new \RuntimeException(\gettype($value));
}

/**
 * @template T of Element
 * @param T|class-string<T>|string $value
 * @return T
 */
function find_element($value)
{
    throw new \RuntimeException(\gettype($value));
}

/** @param array{value:int|string} $shape */
function test_wholly_accepted(array $shape): void
{
    $r = value_or_class('table_name');
    '@phan-debug-var $r';
    $r = value_or_class(Element::class);
    '@phan-debug-var $r';
    $r = value_or_shape($shape);
    '@phan-debug-var $r';
    $r = value_or_shape(['value' => 1]);
    '@phan-debug-var $r';
    $r = value_or_callable([]);
    '@phan-debug-var $r';
    $r = value_or_callable([1, 2, 3]);
    '@phan-debug-var $r';
    $r = value_or_callable('strlen');
    '@phan-debug-var $r';
    $r = value_or_callable('not a function');
    '@phan-debug-var $r';
    $r = find_element('table_name');
    '@phan-debug-var $r';
    $r = find_element(Element::class);
    '@phan-debug-var $r';
    find_element(new \stdClass());  // must still be reported
}

// The types with the template type nested in them take the argument types that they wholly accept, with the bound for the template type
class ConditionHolder
{
    /**
     * @template T of Condition
     * @param T|class-string<T>|array{class:class-string<T>}|null $condition
     * @return T|null
     */
    public function normalize(mixed $condition): ?Condition
    {
        return $condition instanceof Condition ? $condition : null;
    }

    /** @param ConditionImpl|array{class:class-string<ConditionImpl>}|class-string<ConditionImpl> $condition */
    public function test($condition): void
    {
        $r = $this->normalize($condition);
        '@phan-debug-var $r';
        $this->normalize(new \stdClass());  // must still be reported
    }
}
