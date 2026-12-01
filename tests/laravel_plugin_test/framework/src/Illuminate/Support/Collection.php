<?php

namespace Illuminate\Support;

class Collection
{
    /** @param array<mixed> $items */
    public function __construct(private array $items = [])
    {
    }

    /** @param array<mixed> $items */
    public function merge(array $items): static
    {
        return new static(\array_merge($this->items, $items));
    }

    /** @return array<mixed> */
    public function toArray(): array
    {
        return $this->items;
    }
}
