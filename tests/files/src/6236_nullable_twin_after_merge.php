<?php

// A union of a nullable type and the same type without the nullable marker (`?T|T`) is `?T`:
// the `T` next to `?T` hid that the value may be null.
namespace NS6236;

class Model {}
class Base {}
class Child extends Base {}

function takesString(string $s): void {}
function takesModel(Model $m): void {}
function sink(array ...$arrays): void {}

/** @return ?'a' */
function maybeA() { return rand(0, 1) ? 'a' : null; }
function maybeModel(): ?Model { return rand(0, 1) ? new Model() : null; }
function maybeBase(): ?Base { return rand(0, 1) ? new Base() : null; }
/** @return ?list<int> */
function maybeList() { return rand(0, 1) ? [1] : null; }
function makeModel(): Model { return new Model(); }

// A field of an array shape assigned in one branch, merged with the elements of the arrays of the other branch.
function mergeField(string $s): void {
    $parts = explode(':', $s);
    if (count($parts) !== 3) {
        $parts = [$parts[0], $parts[1] ?? null, 'x'];
    }
    '@phan-debug-var $parts';
    takesString($parts[1]);
}

/**
 * @param list<'a'> $literals
 * @param list<Model> $models
 * @param list<list<int>> $lists
 * @param list<Model|int> $mixed
 * @param list<string> $strings
 * @param list<Child> $children
 */
function mergeFieldTypes(array $literals, array $models, array $lists, array $mixed, array $strings, array $children): void {
    if (rand(0, 1)) {
        $literals = [maybeA()];
        $models = [maybeModel()];
        $lists = [maybeList()];
        $mixed = [maybeModel()];
        $strings = [null];
        $children = [maybeBase()];
    }
    '@phan-debug-var $literals, $models, $lists, $mixed';
    // `T|null` and `?Base|Child` are left as they are
    '@phan-debug-var $strings, $children';
    takesModel($models[0]);
    sink($literals, $lists, $mixed, $strings, $children);
}

class Handler {
    /** @var Model */
    private $current;

    /** @var ?Model */
    private $segment;

    private bool $ready = false;

    public function store(): ?Model {
        if (!$this->ready) {
            return null;
        }
        $this->current = makeModel();
        return $this->current;
    }

    // The type inferred for the property before a call that may assign it, with the declared type
    public function link(): void {
        $this->current = maybeModel();
        $this->store();
        $current = $this->current;
        '@phan-debug-var $current';
        takesModel($current);
    }

    public function calculate(): Model {
        $this->segment = makeModel();
        return $this->segment;
    }

    // The types inferred for a property of $this on the branches of an `if`
    public function getOrCalculate(): Model {
        if (!$this->segment) {
            $this->calculate();
        }
        $segment = $this->segment;
        '@phan-debug-var $segment';
        return $segment;
    }
}

// A variable that is `?string|mixed` on one branch and `string` on the other
/** @param mixed $value */
function mergeWithMixed(?string $s, $value, bool $flag, bool $suffix): void {
    $text = $flag ? $s : $value;
    if ($suffix) {
        $text .= '_x';
    }
    '@phan-debug-var $text';
    takesString($text);
}

/** @return ?\Closure(int):void */
function maybeClosure() { return rand(0, 1) ? static function (int $i): void {} : null; }

// A type that is not the same object as an equal type: the signature of a closure
/** @param list<\Closure(int):void> $closures */
function mergeClosureField(array $closures): void {
    if (rand(0, 1)) {
        $closures = [maybeClosure()];
    }
    '@phan-debug-var $closures';
    sink($closures);
}
