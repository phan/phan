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
