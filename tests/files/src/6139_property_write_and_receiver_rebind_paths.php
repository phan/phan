<?php
declare(strict_types=1);
// The type of `$obj->prop` that is inferred from an assignment in a function is only used while it is still what the property holds:
// each way of writing the property, and each way of giving the variable $obj another value, either updates it or forgets it
// (then the declared type is used).
namespace NS6139;

class Box {
    public ?string $p = null;
    public ?int $n = null;
    /** @var array{a?:array{b?:int}} */
    public array $data = [];
    public float $f = 0.0;
    public ?array $matches = null;
}
class BoxException extends \Exception {
    public ?string $p = null;
}
function takesString(string $s): void { echo $s; }
function takesInt(int $i): void { echo $i; }
function mayThrow(): void { if (rand(0, 1)) { throw new \Exception(); } }
function makeBox(): ?Box { return rand(0, 1) ? new Box() : null; }

// Writes of the property
function compoundConcat(Box $obj): void { $obj->p = 'x'; $obj->p .= 'y'; takesString($obj->p); }
function compoundCoalesce(Box $obj): void { $obj->p ??= 'y'; takesString($obj->p); }
function increment(Box $obj): void { $obj->n = 1; $obj->n++; takesInt($obj->n); }
function nestedDim(Box $obj): void { $obj->data = ['a' => ['b' => 1]]; $obj->data['a']['c'] = 2; takesInt($obj->data['a']['b']); }
function nestedDestructuring(Box $obj): void { [[$obj->p]] = [['x']]; takesString($obj->p); }
/** @param list<?string> $values */
function foreachIntoProperty(Box $obj, array $values): void {
    $obj->p = 'x';
    foreach ($values as $obj->p) {
    }
    takesString($obj->p);  // reported: the last value may be null
}
function referenceToProperty(Box $obj): void {
    $obj->p = 'x';
    $r = &$obj->p;
    $r = null;
    takesString($obj->p);  // reported: written through the reference
}
function unsetProperty(Box $obj): void { $obj->p = 'x'; unset($obj->p); takesString($obj->p); }  // reported: the declared type
function setToNull(?string &$s): void { $s = null; }
function byReferenceArgument(Box $obj): void { $obj->p = 'x'; setToNull($obj->p); takesString($obj->p); }  // reported
function byReferenceOutput(Box $obj, string $s): int { preg_match('/x/', $s, $obj->matches); return count($obj->matches); }
function intToFloat(Box $obj): int { $obj->f = 1; return $obj->f; }  // reported: 1.0 is stored

// Other values of the variable
/** @param list<Box> $boxes */
function foreachVariable(Box $obj, array $boxes): void {
    $obj->p = 'x';
    foreach ($boxes as $obj) {
        takesString($obj->p);  // reported
    }
}
function catchVariable(BoxException $e): void {
    $e->p = 'x';
    try {
        mayThrow();
    } catch (BoxException $e) {
        takesString($e->p);  // reported
    }
}
function globalVariable(Box $obj): void { $obj->p = 'x'; global $obj; takesString($obj->p); }  // reported
function staticVariable(Box $obj): void { $obj->p = 'x'; static $obj; takesString($obj->p); }  // reported
function closureByReference(Box $obj): void {
    $obj->p = 'x';
    $f = function () use (&$obj): void { $obj = new Box(); };
    $f();
    // Not reported: a call of a closure that uses $obj by reference is not tracked (as for a variable that it uses by reference)
    takesString($obj->p);
}
function extractVariables(Box $obj, array $values): void { $obj->p = 'x'; extract($values); takesString($obj->p); }  // reported: extract() may assign $obj
function cloned(Box $obj): void { $obj->p = 'x'; $copy = clone $obj; takesString($copy->p); takesString($obj->p); }  // the copy has the declared type
function referenceAssignment(Box $obj, Box $other): void { $obj->p = 'x'; $obj = &$other; takesString($obj->p); }  // reported
function assignmentInCondition(Box $obj): void { $obj->p = 'x'; if ($obj = makeBox()) { takesString($obj->p); } }  // reported
function ternaryArm(Box $obj, bool $c): void { $c ? ($obj->p = 'x') : null; takesString($obj->p); }  // reported: one arm
function tryCatch(Box $obj): void {
    try {
        mayThrow();
        $obj->p = 'x';
    } catch (\Exception $e) {
    }
    takesString($obj->p);  // reported: not assigned when mayThrow() throws
}
function tryFinally(Box $obj): void {
    try {
        $obj->p = 'x';
    } finally {
        takesString($obj->p);  // reported: the finally block also runs when the try block did not complete
    }
}

// A magic property is written through __set(), which can store something else: the declared type is used after the assignment.
class InputValue {}
class StoredValue {}
/** @property InputValue|StoredValue $value */
class Magic {
    public function __set(string $name, mixed $value): void {}
    public function __get(string $name): mixed { return new StoredValue(); }
}
function takesStored(StoredValue $v): void {}
function magicProperty(Magic $m): void { $m->value = new InputValue(); takesStored($m->value); }  // not reported: InputValue|StoredValue

// A dimension write keeps the other offsets of the type assigned before
class Shaped {
    /** @var array{a?:string,b?:string} */
    public array $data = [];
}
function dimAfterAssignment(Shaped $obj): void { $obj->data = ['a' => 'x']; $obj->data['b'] = 'y'; takesString($obj->data['a']); }

// A reference to a property or to an offset of it: what is written through the reference is not tracked,
// so the type inferred for the property is forgotten (the declared type `array` is used)
class Container {
    public array $data = [];
    public function referenceToOffsetOfThis(): int {
        $this->data = ['a' => 'x'];
        $r = &$this->data['a'];
        $r = [];
        return count($this->data['a']);
    }
    public function foreachByReferenceOfThis(): int {
        $this->data = ['a' => 'x'];
        foreach ($this->data as &$v) {
            $v = [];
        }
        return count($this->data['a']);
    }
}
function referenceToOffset(Container $obj): int {
    $obj->data = ['a' => 'x'];
    $r = &$obj->data['a'];
    $r = [];
    return count($obj->data['a']);
}
function foreachByReference(Container $obj): int {
    $obj->data = ['a' => 'x'];
    foreach ($obj->data as &$v) {
        $v = [];
    }
    return count($obj->data['a']);
}
function foreachByReferenceOfOffset(Container $obj): int {
    $obj->data = ['a' => ['x']];
    foreach ($obj->data['a'] as &$v) {
        $v = [];
    }
    return count($obj->data['a'][0]);
}
function byReferenceArgumentOffset(Container $obj): int {
    $obj->data = ['a' => 'x'];
    sort($obj->data['a']);  // reported: a string is passed
    preg_match('/x/', 'x', $obj->data['a']);
    return count($obj->data['a']);
}
function referenceInArray(Container $obj): int {
    $obj->data = ['a' => 'x'];
    $refs = [&$obj->data];
    $refs[0] = ['a' => []];
    return count($obj->data['a']);
}
function referenceDestructuring(Container $obj): int {
    $obj->data = ['a' => 'x'];
    ['a' => &$r] = $obj->data;
    $r = [];
    return count($obj->data['a']);
}
