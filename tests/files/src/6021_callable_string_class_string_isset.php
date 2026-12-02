<?php

// A: a column name passed to a method inherited from a class that inherited the phpdoc type of an interface
interface Enumerable6021 {
    /**
     * @param (callable(mixed): int)|array|string $keyBy
     * @return static
     */
    public function keyBy($keyBy);
}

class Collection6021 implements Enumerable6021 {
    /** {@inheritDoc} */
    public function keyBy($keyBy) {
        var_dump($keyBy);
        return $this;
    }
}

class ModelCollection6021 extends Collection6021 {
}

function test_key_by_6021(Collection6021 $c, ModelCollection6021 $m): void {
    $c->keyBy('group_id');
    $m->keyBy('group_id');
}

/** @param callable $cb */
function only_callable_6021($cb): void {
    var_dump($cb);
}
only_callable_6021('no_such_function_6021');  // still reported

// B: a table name where class-string<TRelated>|TTable is accepted
class Model6021 {
    /**
     * @template TRelated of Model6021
     * @template TTable of string|null
     * @param class-string<TRelated> $related
     * @param class-string<TRelated>|TTable $table
     */
    public function belongsToMany(string $related, $table = null): void {
        var_dump($related, $table);
    }

    /**
     * @template TRelated of Model6021
     * @param class-string<TRelated>|string $related
     * @return TRelated
     */
    public function relatedOrString($related) {
        throw new RuntimeException($related);
    }

    /**
     * @template TRelated of Model6021
     * @param class-string<TRelated> $related
     * @return TRelated
     */
    public function onlyClassString($related) {
        throw new RuntimeException($related);
    }

    public function test(): void {
        $this->belongsToMany(Model6021::class, 'pivot_table_name');
        $this->relatedOrString('pivot_table_name');
        $model = $this->relatedOrString(Model6021::class);
        echo intdiv($model, 2);  // still inferred: Model6021
        $this->onlyClassString('pivot_table_name');  // still reported
    }
}

// C: isset() on an optional key of an array shape property
class Entry6021 {
    /** @var array{label?:string,after:string}|null */
    public ?array $example;

    /** @param array<string,mixed> $entry */
    public function __construct(array $entry) {
        $this->example = $entry['example'] ?? null;
    }
}

function test_isset_property_6021(Entry6021 $entry): void {
    if ($entry->example !== null) {
        if (isset($entry->example['label'])) {
            echo $entry->example['label'];
        }
        echo $entry->example['label'];  // still reported
    }
}

class AssignedEntry6021 {
    /** @var array{label?:string,after:string}|null */
    public ?array $example;

    /** @param array<string,mixed> $entry */
    public function __construct(array $entry) {
        $this->example = $entry['example'] ?? null;
    }
}

function test_isset_assigned_property_6021(AssignedEntry6021 $entry): void {
    if (isset($entry->example['label'])) {
        $entry->example = ['after' => 'x'];
        echo $entry->example['label'];  // still reported
    }
}

class ThisEntry6021 {
    /** @var array{label?:string,after:string}|null */
    public ?array $example;

    /** @param array<string,mixed> $entry */
    public function __construct(array $entry) {
        $this->example = $entry['example'] ?? null;
    }

    public function show(): void {
        if (isset($this->example['label'])) {
            echo $this->example['label'];
        }
    }
}

class OffsetWrite6021 {
    /** @var array{label?:?string,after:string} */
    public array $example = ['after' => ''];
}
function consume_string_6021(string $s): void {
    echo $s;
}
function test_isset_offset_write_6021(OffsetWrite6021 $entry): void {
    if (isset($entry->example['label'])) {
        consume_string_6021($entry->example['label']);
        // Not after a write to the offset: what isset() showed is replaced by the value that was written (null)
        $entry->example['label'] = null;
        consume_string_6021($entry->example['label']);
    }
}
class Unset6021 {
    /** @var array{label?:string,after:string} */
    public array $example = ['after' => ''];
}
function test_isset_unset_6021(Unset6021 $entry): void {
    if (isset($entry->example['label'])) {
        // Not after the offset is unset
        unset($entry->example['label']);
        echo $entry->example['label'];
    }
}
class BoundedName6021 {
    /**
     * @template T of BoundedName6021
     * @template TName of class-string
     * @param class-string<T>|TName $name the bound of TName is not a plain string: still reported
     */
    public function byName($name): void {
        var_dump($name);
    }
}
function test_bounded_name_6021(BoundedName6021 $b): void {
    $b->byName('MissingClass6021');
}
class UnsetByName6021 {
    public const KEY = 'label';
    /** @var array{label?:string,other?:string,after:string} */
    public array $example = ['after' => ''];
}
function test_isset_unset_by_name_6021(UnsetByName6021 $entry): void {
    if (isset($entry->example['label'], $entry->example['other'])) {
        // An offset that is known by its value
        $key = 'other';
        unset($entry->example[$key], $entry->example[UnsetByName6021::KEY]);
        echo $entry->example['other'], $entry->example['label'];
    }
}
