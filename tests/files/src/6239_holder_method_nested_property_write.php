<?php

// A method called on the object that holds a receiver (`$this->engine`, see 6237) may change the object in it:
// after `$this->clearEngineLabel()`, what was inferred for `$this->engine->label` is forgotten, and the type of `$this->engine` is kept.
// A write that does not make the property null (`.=`, `++`, an offset, a value that is not null) keeps what was inferred,
// with the declared type without null, as for a property of `$this`. Only the written properties change.
namespace NS6239;

class Engine
{
    public ?string $label = null;
    public ?int $count = null;
    public ?Engine $next = null;
    /** @var list<string> */
    public array $matches = [];
    /** @var ?list<string> */
    public ?array $tags = null;

    public function clearLabel(): void { $this->label = null; }
    public function touch(): void {}
}

final class TurboEngine extends Engine { public function boost(): void {} }

final class Box { public ?Card $item = null; }
final class Card { public ?string $label = null; }

function takesString(string $s): void {}
function takesInt(int $i): void {}
function takesArray(array $a): void {}

final class Car
{
    public Engine $engine;
    private Box $box;
    private Engine|Card $part;

    public function __construct()
    {
        $this->engine = new Engine();
        $this->box = new Box();
        $this->part = new Card();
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
    public function appendLabel(): void { $this->engine->label .= 'x'; }
    private function incrementCount(): void { $this->engine->count++; }
    private function unsetLabel(): void { unset($this->engine->label); }
    private function addMatch(): void { $this->engine->matches[] = 'b'; }
    private function clearDynamic(string $name): void { $this->$name->label = null; }
    private function closureClears(): \Closure { return function (): void { $this->engine->label = null; }; }
    private function closureOfClear(): \Closure { return $this->engine->clearLabel(...); }
    private function setLabel(string $v): void { $this->engine->label = $v; }
    private function addTag(): void { $this->engine->tags[] = 'b'; }
    private function appendThenClear(): void { $this->appendLabel(); $this->clearEngineLabel(); }
    private function appendAndTouch(): void { $this->engine->label .= 'x'; $this->engine->touch(); }
    private function appendPartLabel(): void { $this->part->label .= 'x'; }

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
        takesString($this->engine->label);  // not reported
        $this->engine->count = 1;
        $this->incrementCount();
        takesInt($this->engine->count);  // not reported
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

    public function preciseWrites(string $s, bool $flag): void
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->setLabel('v');
        takesString($this->engine->label);  // not reported: a parameter that is not null
        $this->engine->count = 1;
        $this->appendLabel();
        takesInt($this->engine->count);  // not reported: another property is not changed
        $this->engine->tags = [];
        $this->addTag();
        takesArray($this->engine->tags);  // not reported: not null
        takesString($this->engine->tags[0]);  // not reported: a list of strings, not only the empty array that was assigned
        $this->engine->label = $s;
        $this->appendThenClear();
        takesString($this->engine->label);  // reported: a method that it calls assigns null
        $this->engine->label = $s;
        $this->appendAndTouch();
        takesString($this->engine->label);  // reported: the method that it calls on $this->engine is not looked into
        $this->part = $flag ? new Engine() : new Card();
        $this->part->label = $s;
        $this->appendPartLabel();
        takesString($this->part->label);  // reported: the class of $this->part is not known
    }
}

function variableHolder(Car $car, string $s): void
{
    $car->engine = new Engine();
    $car->engine->label = $s;
    $car->clearEngineLabel();
    takesString($car->engine->label);  // reported
    $car->engine->label = $s;
    $car->appendLabel();
    takesString($car->engine->label);  // not reported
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
        $this->car->engine->label = $s;
        $this->car->appendLabel();
        takesString($this->car->engine->label);  // not reported
    }
}

// In a method of a class that declares a private property, `$this->engine->label` is that property also for an instance of a subclass
// that declares its own `$label`: what is inferred for the property of the subclass is not changed.
class PrivateLabelHolder
{
    private ?string $label = null;
    /** @var ?PrivateLabelHolder */
    public $engine;

    public function clearEngineLabel(): void
    {
        if ($this->engine !== null) {
            $this->engine->label = null;
        }
    }

    public function sameClass(string $s): void
    {
        $this->engine = new self();
        $this->engine->label = $s;
        $this->clearEngineLabel();
        takesString($this->engine->label);  // reported: the private property of this class
    }
}

class OwnLabelHolder extends PrivateLabelHolder
{
    public ?string $label = null;

    private function clearViaThis(): void { $this->clearEngineLabel(); }
    private function clearViaParent(): void { parent::clearEngineLabel(); }

    public function subclass(string $s): void
    {
        $this->engine = new self();
        $this->engine->label = $s;
        $this->clearEngineLabel();
        takesString($this->engine->label);  // not reported: the method writes the private property of the parent
        $this->clearViaThis();
        takesString($this->engine->label);  // not reported
        $this->clearViaParent();
        takesString($this->engine->label);  // not reported
    }
}

trait ClearsEngineLabel
{
    public function clearEngineLabelOfTrait(): void
    {
        if ($this->engine !== null) {
            $this->engine->label = null;
        }
    }
}

class TraitLabelHolder extends PrivateLabelHolder
{
    use ClearsEngineLabel;

    public ?string $label = null;

    public function ofTrait(string $s): void
    {
        $this->engine = new self();
        $this->engine->label = $s;
        $this->clearEngineLabelOfTrait();
        takesString($this->engine->label);  // reported: the method of the trait is a method of this class
    }
}

function variableHolderOfSubclass(OwnLabelHolder $holder, string $s): void
{
    $holder->engine = new OwnLabelHolder();
    $holder->engine->label = $s;
    $holder->clearEngineLabel();
    takesString($holder->engine->label);  // not reported
}

// The same property in the class and in the subclass
class SharedLabelHolder
{
    public ?string $label = null;
    /** @var ?SharedLabelHolder */
    public $engine;

    public function clearEngineLabel(): void
    {
        if ($this->engine !== null) {
            $this->engine->label = null;
        }
    }
}

class SharedLabelChild extends SharedLabelHolder
{
    private function clearViaThis(): void { $this->clearEngineLabel(); }

    public function subclass(string $s): void
    {
        $this->engine = new self();
        $this->engine->label = $s;
        $this->clearEngineLabel();
        takesString($this->engine->label);  // reported
        $this->engine->label = $s;
        $this->clearViaThis();
        takesString($this->engine->label);  // reported
    }
}

function variableHolderOfSharedLabel(SharedLabelChild $holder, string $s): void
{
    $holder->engine = new SharedLabelChild();
    $holder->engine->label = $s;
    $holder->clearEngineLabel();
    takesString($holder->engine->label);  // reported
}

// The private property of the holder is not a property of an object of another class
final class PrivateLabelCar
{
    private ?string $label = null;
    private Engine $engine;

    public function __construct()
    {
        $this->engine = new Engine();
    }

    private function clearEngineLabel(): void { $this->engine->label = null; }

    public function otherClass(string $s): ?string
    {
        $this->engine = new Engine();
        $this->engine->label = $s;
        $this->clearEngineLabel();
        takesString($this->engine->label);  // reported: an Engine is not a PrivateLabelCar
        return $this->label;
    }
}

// A private static property of the class of the method is not used for `$this->engine->label`: the property of the object is written
class StaticLabelHolder
{
    private static ?string $label = null;
    /** @var ?StaticLabelHolder */
    public $engine;

    public function clearEngineLabel(): void
    {
        if ($this->engine !== null) {
            $this->engine->label = null;
        }
    }
}

class InstanceLabelHolder extends StaticLabelHolder
{
    public ?string $label = null;

    public function subclass(string $s): void
    {
        $this->engine = new self();
        $this->engine->label = $s;
        $this->clearEngineLabel();
        takesString($this->engine->label);  // reported
    }
}
