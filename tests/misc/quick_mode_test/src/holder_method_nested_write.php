<?php
namespace QuickHolderMethod;

// A method called on the object that holds a receiver (`$this->engine`) may change the object in it:
// found from the bodies of the methods, which quick mode doesn't keep, as without quick mode.
// A write that does not make the property null keeps what was inferred.

class Engine {
    public ?string $label = null;

    public function clearLabel(): void {
        $this->label = null;
    }
}

function takesString(string $s): void {
}

final class Car {
    public Engine $engine;

    public function __construct() {
        $this->engine = new Engine();
    }

    public function clearEngineLabel(): void {
        $this->engine->label = null;
    }

    private function callEngineClear(): void {
        $this->engine->clearLabel();
    }

    public function appendEngineLabel(): void {
        $this->engine->label .= 'x';
    }

    private function noop(): void {
    }

    public function thisHolder(string $s): void {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->noop();
        takesString($this->engine->label);
        $this->clearEngineLabel();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->callEngineClear();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->appendEngineLabel();
        takesString($this->engine->label);
    }
}

function variableHolder(Car $car, string $s): void {
    $car->engine = new Engine();
    $car->engine->label = $s;
    $car->clearEngineLabel();
    takesString($car->engine->label);  // reported
    $car->engine->label = $s;
    $car->appendEngineLabel();
    takesString($car->engine->label);
}
