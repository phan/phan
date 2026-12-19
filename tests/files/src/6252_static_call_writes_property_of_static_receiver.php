<?php

// A call whose body writes a property of the object in a static property (`self::$instance->id = null`)
// makes what the caller inferred for that property uncertain, as for `$this->a->b`, and keeps the type of the static property.
namespace NS6252;

// The example of the issue: reported, clear() makes the property null
final class Issue
{
    private static ?Issue $instance = null;
    public ?string $id = null;

    private static function clear(): void
    {
        self::$instance->id = null;
    }

    public static function f(): void
    {
        if (self::$instance === null) {
            return;
        }
        self::$instance->id = 'x';
        self::clear();
        takesString(self::$instance->id);
    }
}

// The callee is declared after the caller (not analyzed yet): reported
final class DeclaredAfter
{
    private static ?Item $item = null;

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::reset();
        takesString(self::$item->name);
    }

    private static function reset(): void
    {
        self::$item->name = null;
    }
}

// The callee writes another property of the object: what was inferred for this one is kept
final class OtherProperty
{
    private static ?Item $item = null;

    private static function clearLabel(): void
    {
        self::$item->label = null;
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::$item->label = 'x';
        self::clearLabel();
        takesString(self::$item->name);
        takesString(self::$item->label);  // reported
    }
}

// The callee assigns the static property itself: what was inferred for the properties of the old object is forgotten
final class StaticPropertyAssigned
{
    private static ?Item $item = null;

    private static function replace(): void
    {
        self::$item = new Item();
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::replace();
        takesString(self::$item->name);  // reported
        takesItem(self::$item);
    }
}

// The type inferred for the static property is kept: the callee only writes a property of its object
final class ReceiverKept
{
    private static ?Item $item = null;

    private static function clear(): void
    {
        self::$item->name = null;
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::clear();
        takesItem(self::$item);
        takesString(self::$item->name);  // reported
    }
}

// A write of a string keeps the property a string
final class StringWritten
{
    private static ?Item $item = null;

    private static function rename(string $name): void
    {
        self::$item->name = $name;
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::rename('y');
        takesString(self::$item->name);
    }
}

// `static::m()` and `ClassName::m()` call the method of the class in scope: reported
class LateStaticAndClassName
{
    protected static ?Item $item = null;

    protected static function clear(): void
    {
        static::$item->name = null;
    }

    public static function viaStatic(): void
    {
        if (static::$item === null) {
            return;
        }
        static::$item->name = 'x';
        static::clear();
        takesString(static::$item->name);  // reported
    }

    public static function viaClassName(): void
    {
        if (LateStaticAndClassName::$item === null) {
            return;
        }
        LateStaticAndClassName::$item->name = 'x';
        LateStaticAndClassName::clear();
        takesString(LateStaticAndClassName::$item->name);  // reported
    }
}

// A method inherited from the parent class, called with `parent::`: reported
final class Inherited extends LateStaticAndClassName
{
    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        parent::clear();
        takesString(self::$item->name);  // reported
    }
}

// An instance method called on $this: reported
final class InstanceCallee
{
    private static ?Item $item = null;

    private function clear(): void
    {
        self::$item->name = null;
    }

    public function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        $this->clear();
        takesString(self::$item->name);  // reported
    }
}

// An offset write and unset() in the callee
final class OffsetAndUnset
{
    private static ?Item $item = null;

    private static function addTag(): void
    {
        self::$item->tags[] = 'tag';
    }

    private static function forget(): void
    {
        unset(self::$item->name);
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->tags = [];
        self::$item->name = 'x';
        self::addTag();
        takesString(self::$item->tags);  // reported: array{}|list<string>, the callee adds to the array
        takesString(self::$item->name);
        self::forget();
        takesString(self::$item->name);  // reported
    }
}

// Known limit: a write through a local variable that holds the object is not seen
final class LocalAlias
{
    private static ?Item $item = null;

    private static function clear(): void
    {
        $item = self::$item;
        $item->name = null;
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::clear();
        takesString(self::$item->name);
    }
}

// A call of a method on the object in the callee may write any of its properties (the method is not looked at): reported
final class MethodCallInCallee
{
    private static ?Item $item = null;

    private static function clear(): void
    {
        self::$item->clearName();
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::clear();
        takesString(self::$item->name);  // reported
    }
}

// What was inferred to be null is forgotten after a call that writes the property: reported as possibly null, not as null
final class StaleNull
{
    private static ?Item $item = null;

    private static function setsName(): void
    {
        self::$item->name = 'y';
    }

    private static function callsSetter(): void
    {
        self::$item->setName('y');
    }

    public static function assigned(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = null;
        self::setsName();
        takesString(self::$item->name);  // reported: ?string
    }

    public static function viaSetter(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = null;
        self::callsSetter();
        takesString(self::$item->name);  // reported: ?string
    }
}

// A call of a method on the object in another static property does not change what was inferred for this one
final class MethodCallOnOtherReceiver
{
    private static ?Item $item = null;
    private static ?Item $other = null;

    private static function clearOther(): void
    {
        self::$other->clearName();
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::clearOther();
        takesString(self::$item->name);
    }
}

// Known limit: the methods that the callee calls are not looked at
final class Transitive
{
    private static ?Item $item = null;

    private static function clear(): void
    {
        self::$item->name = null;
    }

    private static function clearAll(): void
    {
        self::clear();
    }

    public static function f(): void
    {
        if (self::$item === null) {
            return;
        }
        self::$item->name = 'x';
        self::clearAll();
        takesString(self::$item->name);
    }
}

final class Item
{
    public ?string $name = null;
    public ?string $label = null;
    /** @var ?list<string> */
    public ?array $tags = null;

    public function clearName(): void
    {
        $this->name = null;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

function takesString(string $s): void {}
function takesItem(Item $item): void {}
