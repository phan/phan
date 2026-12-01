<?php

namespace Illuminate\Support;

// A minimal stand-in for laravel/framework 13.x's Collection
/**
 * @template TKey of array-key
 * @template-covariant TValue
 */
class Collection
{
    /** @param array<TKey,TValue> $items */
    public function __construct(private array $items = [])
    {
    }

    /** @param array<mixed> $items */
    public function merge(array $items): static
    {
        return new static(\array_merge($this->items, $items));
    }

    /**
     * Get the first item from the collection.
     *
     * @return TValue|null
     */
    public function first()
    {
        foreach ($this->items as $item) {
            return $item;
        }
        return null;
    }

    /**
     * Filter items by the given key value pair.
     *
     * @param  callable|string  $key
     * @param  mixed  $operator
     * @param  mixed  $value
     * @return static
     */
    public function where($key, $operator = null, $value = null)
    {
        return $this;
    }

    /** @return array<TKey,TValue> */
    public function toArray(): array
    {
        return $this->items;
    }
}
