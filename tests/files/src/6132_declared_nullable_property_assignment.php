<?php
// An assignment does not change the declared type of a property (a native type, @var or @property):
// a read of a property declared as nullable that is passed to a non-nullable parameter is reported before and after an assignment
// in another method. (Until track_all_inferred_types is enabled, the declared type is the type of the property outside of
// the function that assigns it.)
namespace NS6132;

function takesString(string $s): bool { return $s !== ''; }
function takesFoo(Foo $f): void {}
function takesArray(array $a): void {}
function setByRef(&$r): void { $r = 'x'; }

class Foo { public function m(): void {} }
class Bar extends Foo { public function onlyBar(): void {} }

/**
 * @property ?string $magic
 */
class Holder {
    public ?string $real = null;
    /** @var ?string */
    public $doc;
    public static ?string $static = null;
    public ?Foo $obj = null;
    public ?array $list = null;
    public ?string $byRef = null;
    /** @var array */
    public $items = [];
    public string $nonNull = '';
    public $untyped;

    public function __construct(public ?string $promoted = null) {}
    public function __get(string $name): mixed { return null; }
    public function __set(string $name, mixed $value): void {}

    public function readBefore(): void {
        takesString($this->magic);
        takesString($this->real);
        takesString(self::$static);
    }

    public function assign(string $s, ?string $ns): void {
        $this->magic = $s;
        $this->real = $s;
        $this->doc = $s;
        self::$static = $s;
        $this->obj = new Bar();
        // In the function that assigns it, the property has the assigned type
        $this->obj->onlyBar();
        $this->list[] = 1;
        setByRef($this->byRef);
        $this->items[] = new Bar();
        $this->nonNull = $ns;
        $this->untyped = $s;
        $unused = new Holder($s);
    }

    public function readAfter(): void {
        takesString($this->magic);
        takesString($this->real);
        takesString($this->doc);
        takesString(self::$static);
        takesFoo($this->obj);
        takesArray($this->list);
        takesString($this->byRef);
        takesString($this->promoted);
        // Not nullable: no issues
        takesString($this->nonNull);
        takesString($this->untyped);
        // Reported: the declared type is ?Foo (the assignment of a Bar in assign() does not change it)
        $this->obj?->onlyBar();
        // The elements of a property declared as `array` are mixed (the Bar appended in assign() is not added to its type)
        foreach ($this->items as $item) {
            $item->onlyBar();
        }
        if ($this->real !== null) {
            takesString($this->real);
        }
    }

    private function initReal(): void {
        $this->real = 'x';
    }

    // Not reported: a method that may initialize the property is called when it is null
    public function initializedByMethod(): bool {
        if ($this->real === null) {
            $this->initReal();
        }
        return takesString($this->real);
    }

    // Not reported: the property is assigned when it is null
    public function initializedHere(): bool {
        if ($this->real === null) {
            $this->real = 'y';
        }
        return takesString($this->real);
    }

    // Not reported: the same for a property of another object
    public function initializedOnOther(Holder $other): bool {
        if (!isset($other->real)) {
            $other->real = 'z';
        }
        return takesString($other->real);
    }
}
