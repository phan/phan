<?php

// A method called on the object that holds a receiver (`$this->engine`, see 6237) may change the object in it:
// after `$this->clearEngineLabel()`, what was inferred for `$this->engine->label` is forgotten, and the type of `$this->engine` is kept.
namespace NS6239;

class Engine
{
    public ?string $label = null;
    public ?int $count = null;
    public ?Engine $next = null;
    /** @var list<string> */
    public array $matches = [];

    public function clearLabel(): void { $this->label = null; }
    public function touch(): void {}
}

final class TurboEngine extends Engine { public function boost(): void {} }

final class Box { public ?Card $item = null; }
final class Card { public ?string $label = null; }

function takesString(string $s): void {}
function takesInt(int $i): void {}

final class Car
{
    public Engine $engine;
    private Box $box;

    public function __construct()
    {
        $this->engine = new Engine();
        $this->box = new Box();
    }

    public function clearEngineLabel(): void { $this->engine->label = null; }
    private function callEngineClear(): void { $this->engine->clearLabel(); }
    private function callEngineClearNullsafe(): void { $this->engine?->clearLabel(); }
    private function callEngineTouch(): void { $this->engine->touch(); }
    private function readEngineLabel(): void { echo $this->engine->label; }
    private function noop(): void {}
    private function clearViaOther(): void { $this->clearEngineLabel(); }
    private function replaceEngine(): void { $this->engine = new Engine(); }
    private function clearNextLabel(): void { $this->engine->next->label = null; }
    private function clearBoxItemLabel(): void { $this->box->item->label = null; }
    private function appendLabel(): void { $this->engine->label .= 'x'; }
    private function incrementCount(): void { $this->engine->count++; }
    private function unsetLabel(): void { unset($this->engine->label); }
    private function addMatch(): void { $this->engine->matches[] = 'b'; }
    private function clearDynamic(string $name): void { $this->$name->label = null; }
    private function closureClears(): \Closure { return function (): void { $this->engine->label = null; }; }
    private function closureOfClear(): \Closure { return $this->engine->clearLabel(...); }

    /** @param list<?string> $values */
    private function foreachLabel(array $values): void
    {
        foreach ($values as $this->engine->label) {
            echo 'x';
        }
    }

    private function destructureLabel(): void { [$this->engine->label] = [null]; }

    public function writesNested(string $s): void
    {
        $this->engine = new TurboEngine();
        $this->engine->label = $s;
        $this->clearEngineLabel();
        takesString($this->engine->label);  // reported
        $this->engine->boost();  // the type inferred for $this->engine is kept
        $this->engine->label = $s;
        $this->callEngineClear();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->callEngineClearNullsafe();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->callEngineTouch();
        takesString($this->engine->label);  // reported: the called method is not looked into
    }

    public function keepsNested(string $s): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->noop();
        takesString($this->engine->label);
        $this->readEngineLabel();
        takesString($this->engine->label);
        $this->closureClears();
        takesString($this->engine->label);
        $this->closureOfClear();
        takesString($this->engine->label);
    }

    public function transitive(string $s): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->clearViaOther();
        takesString($this->engine->label);  // reported
    }

    public function replacesReceiver(string $s): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->replaceEngine();
        takesString($this->engine->label);  // reported
    }

    public function deeperChain(string $s): void
    {
        $this->engine = new Engine();
        $this->engine->next = new Engine();
        $this->engine->next->label = $s;
        $this->clearNextLabel();
        takesString($this->engine->next->label);  // reported
        $this->box = new Box();
        $this->box->item = new Card();
        $this->box->item->label = $s;
        $this->clearBoxItemLabel();
        takesString($this->box->item->label);  // reported
    }

    public function writeKinds(string $s): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->appendLabel();
        takesString($this->engine->label);  // reported
        $this->engine->count = 1;
        $this->incrementCount();
        takesInt($this->engine->count);  // reported
        $this->engine->label = $s;
        $this->unsetLabel();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->foreachLabel([null]);
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->destructureLabel();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->clearDynamic('engine');
        takesString($this->engine->label);  // reported
        $this->engine->matches = ['a'];
        $this->addMatch();
        echo $this->engine->matches[1];  // not reported: addMatch() may have added it
    }
}

function variableHolder(Car $car, string $s): void
{
    $car->engine = new Engine();
    $car->engine->label = $s;
    $car->clearEngineLabel();
    takesString($car->engine->label);  // reported
}

final class Garage
{
    private Car $car;

    public function __construct()
    {
        $this->car = new Car();
    }

    public function receiverHolder(string $s): void
    {
        $this->car = new Car();
        $this->car->engine = new Engine();
        $this->car->engine->label = $s;
        $this->car->clearEngineLabel();
        takesString($this->car->engine->label);  // reported
    }
}
