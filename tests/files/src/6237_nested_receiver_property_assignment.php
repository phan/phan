<?php

// A property whose type is inferred in the function (`$this->engine`, `$x->engine`, `self::$shared`) is itself a receiver:
// after `$this->engine->part = new SpecialPart();`, `$this->engine->part` has that type, until `$this->engine` changes.
namespace NS6237;

class Part { public function plain(): void {} }
class SpecialPart extends Part { public function special(): void {} }

class Engine
{
    public ?Part $part = null;
    public ?string $label = null;
    public ?Engine $next = null;
    /** @var list<string> */
    public array $matches = [];

    public function clearLabel(): void { $this->label = null; }
    public function touch(): void {}
}

final class Box { public ?Card $item = null; }
final class Card { public ?string $item = null; public ?string $label = null; }

function takesString(string $s): void {}
function takesInt(int $i): void {}
function setTo(?string &$s): void { $s = null; }

final class Car
{
    public Engine $engine;
    private Engine $spare;
    private Box $box;
    private $untyped;
    private static ?Car $shared = null;
    private ?string $name = null;

    public function __construct()
    {
        $this->engine = new Engine();
        $this->spare = new Engine();
        $this->box = new Box();
        $this->untyped = new Engine();
    }

    private function replaceSpare(): void { $this->spare = new Engine(); }
    private function noop(): void {}

    public function thisReceiver(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->part = new SpecialPart();
        $this->spare->label = $s;
        $this->spare->part->special();
        takesString($this->spare->label);
        $this->noop();
        takesString($this->spare->label);
    }

    public function untypedHolder(string $s): void
    {
        $this->untyped = new Engine();
        $this->untyped->label = $s;
        takesString($this->untyped->label);
    }

    public function chain(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->next = new Engine();
        $this->spare->next->label = $s;
        takesString($this->spare->next->label);
        $this->spare->next = new Engine();
        takesString($this->spare->next->label);  // reported: $this->spare->next was reassigned
        $this->spare->next->label = $s;
        $this->spare = new Engine();
        takesString($this->spare->next->label);  // reported: the root of the chain was reassigned
    }

    public function receiverReassigned(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        $this->spare = new Engine();
        takesString($this->spare->label);  // reported
    }

    public function receiverReassignedByMethod(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        $this->replaceSpare();
        takesString($this->spare->label);  // reported
    }

    public function methodOfReceiver(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        $this->spare->touch();
        takesString($this->spare->label);
        $this->spare->clearLabel();
        takesString($this->spare->label);  // reported
    }

    public function aliasWrite(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        $alias = $this->spare;
        $alias->label = null;
        takesString($this->spare->label);  // reported
    }

    // `Box|Card $either` may be $this->box or $this->box->item: after the write, $this->box->item may be another object
    public function aliasWriteOfReceiver(Box|Card $either, string $s): void
    {
        $this->box = new Box();
        $this->box->item = new Card();
        $this->box->item->item = 'x';
        $this->box->item->label = $s;
        $either->item = null;
        takesString($this->box->item->label);  // reported
    }

    public function unsetProperty(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        unset($this->spare->label);
        takesString($this->spare->label);  // reported
        $this->spare->matches = ['a', 'b'];
        unset($this->spare->matches[0]);
        echo $this->spare->matches[0];  // reported
    }

    public function reference(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        setTo($this->spare->label);
        takesString($this->spare->label);  // reported
        $this->spare->label = $s;
        $ref = &$this->spare->label;
        $ref = null;
        takesString($this->spare->label);  // reported
    }

    // A write of an element of a destructuring assignment, and of an argument with an output type (preg_match())
    public function destructuring(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        [$this->spare->label] = [null];
        takesString($this->spare->label);  // reported
        $this->spare->matches = [];
        preg_match('/a/', $s, $this->spare->matches);
        echo $this->spare->matches[0];
    }

    public function oneBranch(string $s, bool $flag): void
    {
        $this->spare = new Engine();
        if ($flag) {
            $this->spare->label = $s;
        }
        takesString($this->spare->label);  // reported
        if ($flag) {
            $this->spare = new Engine();
        }
        $this->spare->label = $s;
        if ($flag) {
            $this->spare = new Engine();
        }
        takesString($this->spare->label);  // reported
    }

    public function notAssignedHere(string $s): void
    {
        // $this->spare is not assigned or checked in this function: what is assigned to its properties is not tracked
        $this->spare->label = $s;
        takesString($this->spare->label);  // reported
    }

    /** @param list<string> $values */
    public function loop(string $s, array $values): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        foreach ($values as $value) {
            echo $value;
        }
        takesString($this->spare->label);
        foreach ($values as $value) {
            $this->spare->label = $value === '' ? null : 'x';
        }
        takesInt($this->spare->label);  // reported: the type merged after the loop
        $this->spare->label = $s;
        foreach ($values as $value) {
            echo $value;
            $this->spare = new Engine();
        }
        takesString($this->spare->label);  // reported
    }

    public static function staticReceiver(string $s): Car
    {
        if (self::$shared === null) {
            self::$shared = new Car();
            self::$shared->name = $s;
            takesString(self::$shared->name);
        } else {
            self::$shared->name = $s;
            takesString(self::$shared->name);
            self::$shared = new Car();
            takesString(self::$shared->name);  // reported
        }
        return self::$shared;
    }
}

function variableReceiver(Car $car, string $s): void
{
    $car->engine = new Engine();
    $car->engine->part = new SpecialPart();
    $car->engine->label = $s;
    $car->engine->part->special();
    takesString($car->engine->label);
    $car = new Car();
    takesString($car->engine->label);  // reported: the root variable was reassigned
}

function variableReceiverNotAssigned(Car $car, string $s): void
{
    $car->engine->label = $s;
    takesString($car->engine->label);  // reported: $car->engine was not assigned in this function
}

final class Van
{
    private Engine $spare;
    private $untyped;

    public function __construct()
    {
        $this->spare = new Engine();
        $this->untyped = new Engine();
    }

    // The receiver named by a variable that holds a known string is the same receiver
    public function dynamicName(string $s): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        $name = 'spare';
        takesString($this->$name->label);
        $this->$name->label = null;
        takesString($this->spare->label);  // reported
    }

    /** @param list<string> $values */
    public function foreachValue(string $s, array $values): void
    {
        $this->spare = new Engine();
        $this->spare->label = $s;
        foreach ($values as $this->spare->label) {
            echo $this->spare->label;
        }
        takesString($this->spare->label);
        foreach ([null] as $this->spare->label) {
            echo 'x';
        }
        takesString($this->spare->label);  // reported
    }

    // A destructuring assignment to an untyped property: what was inferred for it and for its properties is forgotten
    public function destructuringToUntyped(string $s): void
    {
        $this->untyped = new Engine();
        $this->untyped->label = $s;
        takesString($this->untyped->label);
        [$this->untyped] = [new Engine()];
        takesString($this->untyped->label);  // reported
        $this->untyped = new Engine();
        $this->untyped->label = $s;
        ['k' => $this->untyped] = ['k' => new Engine()];
        takesString($this->untyped->label);  // reported
    }
}

// `$x?->engine` is the same receiver as `$x->engine`
function nullsafeHop(?Car $car, string $s): void
{
    if (!$car) {
        return;
    }
    $car->engine = new Engine();
    $car->engine->label = $s;
    takesString($car?->engine->label);
    $car?->engine->touch();
    takesString($car->engine->label);
    $car?->engine->clearLabel();
    takesString($car->engine->label);  // reported
    $car->engine->next = new Engine();
    $car->engine->next->label = $s;
    takesString($car->engine?->next->label);
    $car?->engine->next->clearLabel();
    takesString($car->engine->next->label);  // reported
}

/** @property-read ?Engine $engine */
final class Lazy
{
    public function __get(string $name): mixed
    {
        return $name === 'engine' ? new Engine() : null;
    }
}

// A read of a magic property may return another object each time: it is not a receiver
function magicReceiver(Lazy $lazy, string $s): void
{
    if ($lazy->engine !== null) {
        $lazy->engine->label = $s;
        takesString($lazy->engine->label);  // reported
    }
}
