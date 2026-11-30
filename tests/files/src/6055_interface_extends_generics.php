<?php

// `@extends`/`@template-extends` on an interface gives the template types of the interfaces it extends their types
// (like Doctrine's Collection, ReadableCollection and ArrayCollection).

namespace NS6055;

/**
 * @template TKey of array-key
 * @template-covariant T
 * @template-extends \IteratorAggregate<TKey, T>
 */
interface ReadableCollection extends \Countable, \IteratorAggregate
{
    /** @return T|null */
    public function get(string|int $key);

    /** @return T|false */
    public function first();

    /** @return list<T> */
    public function getValues();
}

/**
 * @phpstan-template TKey of array-key
 * @phpstan-template T
 * @template-extends ReadableCollection<TKey, T>
 * @template-extends \ArrayAccess<TKey, T>
 */
interface Collection extends ReadableCollection, \ArrayAccess
{
    /** @param T $element */
    public function add(mixed $element): void;
}

/**
 * @phpstan-template TKey of array-key
 * @phpstan-template T
 * @template-implements Collection<TKey,T>
 */
class ArrayCollection implements Collection
{
    /** @var array<TKey,T> */
    private array $elements = [];

    public function count(): int
    {
        return \count($this->elements);
    }

    /** {@inheritDoc} */
    public function get(string|int $key)
    {
        return $this->elements[$key] ?? null;
    }

    /** {@inheritDoc} */
    public function first()
    {
        return \reset($this->elements);
    }

    public function getValues()
    {
        return \array_values($this->elements);
    }

    public function add(mixed $element): void
    {
        $this->elements[] = $element;
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->elements);
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->elements[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->elements[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->elements[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->elements[$offset]);
    }
}

class Suite
{
    public function getName(): string
    {
        return 'suite';
    }
}

/** @extends ArrayCollection<string, Suite> */
class SuiteCollection extends ArrayCollection
{
    public function getRequired(string $name): Suite
    {
        $result = $this->get($name);
        if (!$result) {
            throw new \RuntimeException("Unknown $name");
        }
        return $result;
    }

    public function test(): void
    {
        $first = $this->first();
        '@phan-debug-var $first';
        $values = $this->getValues();
        '@phan-debug-var $values';
        foreach ($this as $key => $suite) {
            '@phan-debug-var $key, $suite';
        }
        $element = $this['x'];
        '@phan-debug-var $element';
        echo \intdiv($this->getRequired('x'), 2);  // must still be reported
    }
}

/**
 * @param Collection<int, Suite> $collection
 */
function test_collection(Collection $collection): void
{
    foreach ($collection as $key => $suite) {
        '@phan-debug-var $key, $suite';
    }
    $element = $collection[1];
    '@phan-debug-var $element';
    $collection->add(new Suite());
    $collection->add('suite');  // must still be reported
    $first = $collection->first();
    '@phan-debug-var $first';
}

// An inherited method that is re-declared without a type in a generic class gets its type from the interface,
// and a subclass of that class gets the type for its template arguments.
/**
 * @template T
 */
interface Box
{
    /** @return T */
    public function unbox();
}

/**
 * @template T
 * @extends Box<T>
 */
interface MutableBox extends Box
{
    /** @param T $value */
    public function set($value): void;
}

/**
 * @template T
 * @implements MutableBox<T>
 */
abstract class AbstractBox implements MutableBox
{
    public function unbox()
    {
        throw new \RuntimeException('empty');
    }
}

/** @extends AbstractBox<\ArrayObject> */
abstract class ArrayObjectBox extends AbstractBox
{
    public function test(): void
    {
        $value = $this->unbox();
        '@phan-debug-var $value';
    }
}

// Missing template arguments are still reported
/**
 * @template T
 */
interface PlainBox extends Box  // must still be reported
{
}

// A (at)extends annotation for an interface that this interface does not extend
/**
 * @template T
 * @extends \ArrayAccess<int, T>
 * @extends Box<T>
 */
interface WrongBox extends Box  // must still be reported
{
}

// A subclass of an internal class (SplObjectStorage, which has `@implements Iterator<int, TObject>` in the stubs)
// that overrides current() and key(): the iterated types are those of the methods (the ancestors of internal classes are not searched)
/**
 * @template K of object
 * @template V
 * @extends \SplObjectStorage<K,V>
 */
class ObjectMap extends \SplObjectStorage
{
    /**
     * @return K
     * @suppress PhanParamSignatureMismatchInternal
     */
    #[\ReturnTypeWillChange]
    public function key()
    {
        return parent::current();
    }

    /**
     * @return V
     * @suppress PhanParamSignatureMismatchInternal
     */
    #[\ReturnTypeWillChange]
    public function current()
    {
        return $this->getInfo();
    }
}

/** @param ObjectMap<\ArrayObject, Suite> $map */
function test_object_map(ObjectMap $map): void
{
    foreach ($map as $key => $value) {
        '@phan-debug-var $key, $value';
    }
}

// The key is still checked against the parameter of offsetGet()
/** @extends ArrayCollection<int, Suite> */
class IntKeyedSuites extends ArrayCollection
{
    public function offsetGet(mixed $offset): mixed
    {
        return parent::offsetGet((int)$offset);
    }

    public function test(IntSuites $suites): void
    {
        $suite = $suites['key'];  // must still be reported
        '@phan-debug-var $suite';
    }
}

/** @extends ArrayCollection<int, Suite> */
class IntSuites extends ArrayCollection
{
    /** @param int $offset */
    public function offsetGet($offset): mixed
    {
        return parent::offsetGet($offset);
    }
}

// A more specific type declared by offsetGet() or current() of a subclass takes precedence over the annotations of an ancestor
class Animal {}
class Dog extends Animal {}

/**
 * @implements \ArrayAccess<int, Animal>
 * @implements \Iterator<int, Animal>
 */
abstract class Zoo implements \ArrayAccess, \Iterator {}

abstract class Kennel extends Zoo
{
    public function offsetGet(mixed $offset): Dog
    {
        return new Dog();
    }

    public function current(): Dog
    {
        return new Dog();
    }
}

/** @extends \Traversable<int, Dog> */
interface Dogs extends \Traversable {}

function test_more_specific(Kennel $kennel, Dogs $dogs): void
{
    $dog = $kennel[0];
    '@phan-debug-var $dog';
    foreach ($kennel as $key => $value) {
        '@phan-debug-var $key, $value';
    }
    foreach ($dogs as $key => $value) {
        '@phan-debug-var $key, $value';
    }
}

class SingleParamValue {}
/**
 * `Traversable<V>` gives the value type only
 * @extends \Traversable<SingleParamValue>
 */
interface SingleParamItems extends \Traversable {}
function test_single_param_traversable(SingleParamItems $items): void {
    foreach ($items as $value) {
        '@phan-debug-var $value';
    }
}
