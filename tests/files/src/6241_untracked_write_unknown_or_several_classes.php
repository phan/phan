<?php

// A write to a property through another receiver that may be the same object: an element of a destructuring assignment
// whose property is not found, and a receiver that may be an instance of several classes with the property.
namespace NS6241;

class Order
{
    public ?string $note = null;
    /** @var ?array<int,int> */
    public ?array $quantities = null;
    /** @var ?array<string,list<int>> */
    public ?array $groups = null;
}

class Quote
{
    public ?string $note = null;
    /** @var ?array<int,int> */
    public ?array $quantities = null;
    /** @var ?array<string,list<int>> */
    public ?array $groups = null;
}

class PriorityQuote extends Quote
{
}

/** @template T */
class TemplateQuote extends Quote
{
    /** @var ?array<int,T> */
    public ?array $quantities = null;
}

class Ticket
{
    public ?int $note = null;
}

class Ledger
{
    public ?\ArrayObject $quantities = null;
}

class Draft
{
    /** @var ?list<int> */
    public ?array $quantities = null;
}

class Cart
{
    /** @var array<int,int> */
    public array $quantities = [];
}

class LegacyOrder
{
    public $quantities;
}

/** @property ?array<int,int> $quantities */
class LazyOrder
{
    public function __get(string $name)
    {
        return null;
    }

    public function __set(string $name, $value): void
    {
    }
}

/** @template T */
class Batch
{
    /** @var ?array<int,T> */
    public ?array $quantities = null;
}

class Customer
{
    public int $id = 0;
}

interface Archivable
{
}

function takesString(string $s): void {}
function takesArray(array $a): void {}
function takesArrayObject(\ArrayObject $o): void {}

// The property of the target is not found: it may be $order->note
function destructureIntoUnknownVariable(Order $order, $anything, array $values, string $s): void
{
    $order->note = $s;
    [$anything->note] = [null];
    takesString($order->note);  // reported
    $order->note = $s;
    [$anything->note] = $values;
    takesString($order->note);  // reported
    $order->note = $s;
    ['k' => $anything->note] = ['k' => null];
    takesString($order->note);  // reported
    $order->note = $s;
    [[$anything->note]] = [[null]];
    takesString($order->note);  // reported
    $order->note = $s;
    $refs = [null];
    [&$anything->note] = $refs;
    takesString($order->note);  // reported
}

function destructureIntoResultOfUnknownMethod(Order $order, $anything, string $s): void
{
    $order->note = $s;
    [$anything->find()->note] = [null];
    takesString($order->note);  // reported
}

function destructureIntoObject(Order $order, object $target, string $s): void
{
    $order->note = $s;
    [$target->note] = [null];
    takesString($order->note);  // reported
}

/** @param list<object> $objects */
function destructureIntoElement(Order $order, array $rows, array $objects, string $s): void
{
    $order->note = $s;
    [$rows[0]->note] = [null];
    takesString($order->note);  // reported
    $order->note = $s;
    [$objects[0]->note] = [null];
    takesString($order->note);  // reported
    $order->note = $s;
    foreach ([[null]] as [$rows[0]->note]) {
        echo "row\n";
    }
    takesString($order->note);  // reported
}

// (The undeclared property is reported once for each destructuring assignment)
function destructureIntoUndeclaredProperty(Order $order, Archivable $archivable, array $values, string $s): void
{
    $order->note = $s;
    [$archivable->note] = [null];
    takesString($order->note);  // reported
    $order->note = $s;
    [$archivable->note] = $values;
    takesString($order->note);  // reported
}

// A receiver that may be an instance of several classes with the property: $order->quantities is an array after the write,
// of the type of the property of the classes that $order may be
/** @param list<Order|Quote> $rows */
function appendThroughElement(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
    $order->quantities = [];
    $rows[0]->quantities[5] = 1;
    takesArray($order->quantities);  // not reported
    $order->groups = [];
    $rows[0]->groups['k'][] = 1;
    takesArray($order->groups);  // not reported
}

/** @param list<Order|Draft> $rows */
function appendWithDifferentTypes(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
}

/** @param list<Order|Cart> $rows */
function appendWithNonNullableType(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
}

// (The property of a subclass that is inherited from the class of $quote)
/** @param list<Order|PriorityQuote> $rows */
function appendWithInheritedProperty(Quote $quote, array $rows): void
{
    $quote->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($quote->quantities);  // not reported
}

// A class that $order cannot be (Order and Ledger are unrelated classes) does not give its type to $order->quantities
/** @param list<Order|Ledger> $rows */
function appendWithUnrelatedClass(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArrayObject($order->quantities);  // reported
}

/** @param list<Order|LegacyOrder> $rows */
function appendWithUntypedProperty(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
}

/** @param list<Order|LazyOrder> $rows */
function appendWithMagicProperty(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
}

// What is stored in the property of a class that the receiver may be is not known: what was inferred is forgotten
/** @param list<Order|Batch<int>> $rows */
function appendWithTemplateType(Order $order, Batch $batch, array $rows): void
{
    $order->quantities = [];
    $batch->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
    takesArray($batch->quantities);  // reported
}

/** @param list<Order|TemplateQuote<int>> $rows */
function appendWithTemplateTypeOfSubclass(Quote $quote, array $rows): void
{
    $quote->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($quote->quantities);  // reported
}

/** @param list<Order|Customer> $rows */
function appendWithOneClassWithProperty(Order $order, array $rows): void
{
    $order->quantities = [];
    $rows[0]->quantities[] = 1;
    takesArray($order->quantities);  // not reported
}

// An assignment of a value that only some of the classes accept
/** @param list<Order|Ticket> $rows */
function assignValueOfOneClass(Order $order, array $rows, string $s): void
{
    $order->note = $s;
    $rows[0]->note = 'x';
    takesString($order->note);  // not reported
    $order->note = $s;
    [$rows[0]->note] = ['x'];
    takesString($order->note);  // not reported
}

/** @param list<Order|Quote> $rows */
function sortThroughElement(Order $order, array $rows): void
{
    $order->quantities = [2, 1];
    // @phan-suppress-next-line PhanTypeMismatchArgumentNullableInternal
    sort($rows[0]->quantities);
    takesArray($order->quantities);  // not reported
}

/** @param Order|Quote $other */
function sortThroughOtherVariable(Order $order, $other): void
{
    $order->quantities = [2, 1];
    // @phan-suppress-next-line PhanTypeMismatchArgumentNullableInternal
    sort($other->quantities);
    takesArray($order->quantities);  // not reported
}

/** @param Order|Ledger $other */
function sortThroughOtherVariableOfUnrelatedClasses(Order $order, $other): void
{
    $order->quantities = [2, 1];
    // @phan-suppress-next-line PhanTypeMismatchArgumentNullableInternal, PhanPartialTypeMismatchArgumentInternal
    sort($other->quantities);
    takesArrayObject($order->quantities);  // reported
}

// Nothing is inferred for $other->quantities itself after the call: a read gives the type of the property of one of the classes
/** @param Order|Quote $other */
function sortOwnPropertyOfOtherVariable($other): void
{
    $other->quantities = [2, 1];
    // @phan-suppress-next-line PhanTypeMismatchArgumentNullableInternal
    sort($other->quantities);
    takesArray($other->quantities);  // reported
}

/** @param list<Order|Quote> $rows */
function assignmentOperators(Order $order, array $rows, string $s): void
{
    $order->note = $s;
    $rows[0]->note .= 'x';
    takesString($order->note);  // not reported
    $order->note = $s;
    $rows[0]->note ??= 'x';
    takesString($order->note);  // not reported
}
