<?php

// A write through a receiver that is not tracked (`$list[0]->label`, `$car->getEngine()->label`) may write the object of a tracked
// receiver (`$e`, `$this->engine`, `$car->engine`): what was inferred for that property of the tracked receiver is widened.
namespace NS6238;

class Engine
{
    public ?string $label = null;
}

final class Other
{
    public ?string $label = null;
}

function takesString(string $s): void {}
function setTo(?string &$s): void { $s = null; }

class Car
{
    public Engine $engine;

    public function __construct()
    {
        $this->engine = new Engine();
    }

    public function getEngine(): Engine
    {
        return $this->engine;
    }

    /** @param list<Engine> $list */
    public function nestedThis(array $list, string $s): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $list[0]->label = null;
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->getEngine()->label = null;
        takesString($this->engine->label);  // reported
    }

    public function aliasOfHolder(string $s): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $that = $this;
        $that->engine->label = null;  // (nothing is inferred for `$that->engine`: not a tracked receiver)
        takesString($this->engine->label);  // reported
    }

    public function unknownHop(string $s, string $name): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->$name->label = null;
        takesString($this->engine->label);  // reported
    }
}

/**
 * @param list<Engine> $list
 * @param list<Other> $others
 */
function variableReceiver(Engine $e, array $list, Car $car, array $others, string $s): void
{
    $e->label = $s;
    $list[0]->label = null;
    takesString($e->label);  // reported
    $e->label = $s;
    $car->getEngine()->label = null;
    takesString($e->label);  // reported
    $e->label = $s;
    $others[0]->label = null;  // an unrelated final class: not the object of $e
    takesString($e->label);
    $e->label = $s;
    $list[0]->label = 'written';  // what is written is used
    takesString($e->label);
}

function propertyOfVariable(Car $car, Car $other, string $s): void
{
    $car->engine = new Engine();
    $car->engine->label = $s;
    $other->getEngine()->label = null;
    takesString($car->engine->label);  // reported
}

/** @param list<Engine> $list */
function byReference(Engine $e, array $list, string $s): void
{
    $e->label = $s;
    setTo($list[0]->label);
    takesString($e->label);  // reported
}

/** @param list<Engine> $list */
function unsetProperty(Engine $e, array $list, string $s): void
{
    $e->label = $s;
    unset($list[0]->label);
    takesString($e->label);  // reported
}

/** @param list<Engine> $list */
function destructuring(Engine $e, array $list, string $s): void
{
    $e->label = $s;
    [$list[0]->label] = [null];
    takesString($e->label);  // reported
}

/**
 * @param list<Engine> $list
 * @param list<string> $values
 */
function foreachTarget(Engine $e, array $list, array $values, string $s): void
{
    $e->label = $s;
    foreach ($values as $list[0]->label) {
    }
    takesString($e->label);  // the loop may not run: $s or one of the strings
}

/**
 * @param list<Engine> $list
 * @param list<?string> $values
 */
function foreachNullableTarget(Engine $e, array $list, array $values, string $s): void
{
    $e->label = $s;
    foreach ($values as $list[0]->label) {
    }
    takesString($e->label);  // reported
}

/** @param list<?string> $values */
function foreachNullableTargetOfOtherVariable(Engine $e, Engine $f, array $values, string $s): void
{
    $e->label = $s;
    foreach ($values as $f->label) {
    }
    takesString($e->label);  // reported
}

class Box
{
    /** @var ?array<int,int> */
    public ?array $items = null;
}

/**
 * @property ?array<int,int> $items
 */
class MagicBox
{
    /** @var array<string,mixed> */
    private array $data = [];

    public function __get(string $name): mixed
    {
        return $this->data[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->data[$name] = $value;
    }
}

function takesArray(array $a): void {}

/** @param list<Box> $list */
function offsetWrite(Box $b, array $list): void
{
    $b->items = [];
    $list[0]->items[] = 1;  // the property is not null after it
    takesArray($b->items);
    $b->items = [5 => 1];
    $list[0]->items[7] = 2;
    takesArray($b->items);
}

/** @param list<MagicBox> $list */
function offsetWriteOfMagicProperty(MagicBox $b, array $list): void
{
    if ($b->items !== null) {
        $list[0]->items[] = 1;  // through __get() and __set(): what was inferred is forgotten
        takesArray($b->items);  // reported
    }
}
