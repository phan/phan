<?php
// The key type of an object implementing IteratorAggregate<TKey, TValue> is TKey, not the key type of the iterator getIterator() returns.
/**
 * @template TKey of array-key
 * @template TValue
 * @implements IteratorAggregate<TKey, TValue>
 */
class Coll6123 implements IteratorAggregate {
    /** @param array<TKey, TValue> $items */
    public function __construct(public array $items = []) {}
    public function getIterator(): ArrayIterator { return new ArrayIterator($this->items); }
    /**
     * @template TMergeValue
     * @param iterable<TKey, TMergeValue> $items
     * @return static<TKey, TValue|TMergeValue>
     */
    public function merge($items) { return $this; }
}

/** An iterator whose key() may really be null */
class NullKeyIterator6123 implements Iterator {
    public function current(): mixed { return 1; }
    public function key(): ?string { return null; }
    public function next(): void {}
    public function rewind(): void {}
    public function valid(): bool { return false; }
}

/**
 * @template TKey of array-key
 * @template TValue
 * @param array<TKey, TValue> $a
 * @return Coll6123<TKey, TValue>
 */
function collect6123(array $a = []): Coll6123 { return new Coll6123($a); }

function test6123(ArrayIterator $plain): void {
    $full = collect6123(['x' => 'y']);
    $full->merge(collect6123([]));
    $full->merge(collect6123(['a' => 'b']));
    $full->merge(new Coll6123(['a' => 'b']));
    $full->merge($plain);
    $full->merge(new NullKeyIterator6123());  // still reported: key() may be null
    foreach (new Coll6123(['a' => 'b']) as $k => $v) {
        '@phan-debug-var $k';
    }
    foreach ($plain as $k => $v) {
        '@phan-debug-var $k';
    }
}

// An iterator whose key() is mixed keeps a possibly null key: an IteratorIterator has the keys of what it wraps.
function null_key_generator_6123(): \Generator {
    yield null => 'a';
}
function wrapped_keys_6123(): void {
    foreach (new \IteratorIterator(null_key_generator_6123()) as $key => $_) {
        '@phan-debug-var $key';
    }
}
