<?php

// An assignment to a property through a static property (`self::$instance->id = $id`) makes the static property a receiver,
// as `if (self::$instance !== null)` does: the property has the assigned type until the static property changes.
namespace NS6250;

final class Holder
{
    /** @var ?Holder */
    private static $instance = null;
    private static ?Holder $typed = null;
    private static Holder $typedNoDefault;
    private static $untyped;
    public ?string $id = null;
    public ?string $name = null;
    public ?Holder $child = null;
    /** @var list<int> */
    public array $list = [];

    private function load(string $id): void
    {
        echo $id;
    }

    public static function getInstance(string $current_id): Holder
    {
        if (self::$instance == null) {
            self::$instance = new self();
        } else {
            if (self::$instance->id != $current_id) {
                self::$instance->id = $current_id;
                self::$instance->load(self::$instance->id);
            }
        }
        return self::$instance;
    }

    public static function noCheck(string $s): void
    {
        self::$instance->id = $s;
        self::$instance->load(self::$instance->id);
    }

    public static function lateStatic(string $s): void
    {
        static::$instance->id = $s;
        static::$instance->load(static::$instance->id);
    }

    public static function otherClass(string $s): void
    {
        Registry::$holder->id = $s;
        takesString(Registry::$holder->id);
    }

    public static function typed(string $s): void
    {
        self::$typed->id = $s;
        takesString(self::$typed->id);
    }

    public static function receiverAssignedOnOneBranch(string $s, bool $flag): void
    {
        if ($flag) {
            self::$instance = new self();
        }
        self::$instance->id = $s;
        takesString(self::$instance->id);
    }

    public static function storesAssignedType(string $s): void
    {
        self::$instance->id = $s;
        takesInt(self::$instance->id);  // reported: string
    }

    public static function storesNull(): void
    {
        self::$instance->id = null;
        takesString(self::$instance->id);  // reported: null
    }

    public static function receiverTypeUnchanged(string $s): void
    {
        self::$instance->id = $s;
        takesHolder(self::$instance);  // reported: ?Holder
        self::$typed->id = $s;
        takesHolder(self::$typed);  // reported: ?Holder
    }

    public static function receiverReassigned(string $s): void
    {
        self::$instance->id = $s;
        self::$instance = new self();
        takesString(self::$instance->id);  // reported: a new object
    }

    private static function reset(): void
    {
        self::$instance = new self();
    }

    public static function receiverAssignedByCall(string $s): void
    {
        self::$instance->id = $s;
        self::reset();
        takesString(self::$instance->id);  // reported: the call assigned self::$instance
    }

    public static function writeOnOneBranch(string $s, bool $flag): void
    {
        if ($flag) {
            self::$instance->id = $s;
            takesString(self::$instance->id);
        }
        takesString(self::$instance->id);  // reported: not assigned on the other branch
    }

    public static function receiverAndPropertyAssignedOnOneBranch(string $s, bool $flag): void
    {
        if ($flag) {
            self::$instance = new self();
            self::$instance->name = $s;
        }
        self::$instance->id = $s;
        takesString(self::$instance->id);
        takesString(self::$instance->name);  // reported: not assigned on the other branch
    }

    public function clear(): void
    {
        $this->id = null;
    }

    public static function receiverMethodCall(string $s): void
    {
        self::$instance->id = $s;
        self::$instance->clear();
        takesString(self::$instance->id);  // reported: the call assigned the property
    }

    public static function noWrite(): void
    {
        takesString(self::$instance->id);  // reported
    }

    public function instanceReceiver(string $s): void
    {
        $this->child->id = $s;
        takesString($this->child->id);  // reported: $this->child has no inferred type
    }

    public static function offsetWrite(): void
    {
        self::$instance->list[] = 1;
        takesString(self::$instance->list);  // reported: the write to an offset does not make self::$instance a receiver
    }

    public static function compoundAssignment(string $s): void
    {
        self::$instance->id .= $s;
        takesInt(self::$instance->id);  // reported: ?string, the compound assignment does not make self::$instance a receiver
    }

    public static function untypedStatic(string $s): void
    {
        // (No known type: self::$untyped does not become a receiver)
        self::$untyped->id = $s;
        takesString(self::$untyped->id);
    }

    public static function issetTypedNoDefault(): void
    {
        self::$typedNoDefault->id = 'x';
        // reported: the write throws if the property is not initialized
        if (isset(self::$typedNoDefault)) {
            echo "set\n";
        }
    }

    // (self::$instance does not become a receiver: that would change how self::$typed, inferred on one branch only, is read)
    public static function otherStaticPropertyAssignedOnOneBranch(string $s, bool $flag): void
    {
        if ($flag) {
            self::$typed = new self();
        }
        self::$instance->id = $s;
        takesHolder(self::$typed);
        takesString(self::$instance->id);  // reported
    }

    public static function receiverAssignedAfterLooseNullCheck(string $s): void
    {
        if (self::$instance == null) {
            self::$instance = new self();
        }
        self::$instance->id = $s;
        takesString(self::$instance->id);
    }

    public static function otherStaticPropertyNarrowedBefore(string $s): void
    {
        if (self::$typed === null) {
            return;
        }
        self::$instance->id = $s;
        takesHolder(self::$typed);
        takesString(self::$instance->id);
    }

    private static function touch(string $s): void
    {
        self::$instance->id = $s;
    }

    public static function callerOfMethodThatWritesThroughStaticProperty(string $s): void
    {
        if (self::$instance !== null) {
            self::touch($s);
            takesHolder(self::$instance);
        }
    }
}

final class Registry
{
    /** @var ?Holder */
    public static $holder = null;
}

function takesString(string $s): void {}
function takesInt(int $i): void {}
function takesHolder(Holder $h): void {}
