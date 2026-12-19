<?php
namespace QuickStaticProperty;

// What a called function, method or closure writes to static properties, and to the properties of the objects in them,
// is found from its body, which quick mode doesn't keep: the result is the same as without quick mode.
// (See also static_property_after_call_other.php, for the classes declared in another file)

function takesString(string $s): void {
}

function clearItemOfHolder(): void {
    Holder::$item->id = null;
}

trait ClearsItem {
    private static function clearFromTrait(): void {
        Holder::$item->id = null;
    }
}

final class Holder extends HolderBase {
    use ClearsItem;

    public static ?Item $other = null;
    /** @var ?string */
    private static $label = null;

    public static function calleeWritesProperty(): void {
        self::$item->id = 'x';
        self::clearId();
        takesString(self::$item->id);
    }

    public static function staleNull(): void {
        self::$item->id = null;
        self::setId();
        takesString(self::$item->id);
    }

    public static function staleNullFromMethodOfObject(): void {
        self::$item->id = null;
        self::callSetId();
        takesString(self::$item->id);
    }

    public static function calleeWritesOtherReceiver(): void {
        self::$item->id = 'x';
        self::clearOther();
        takesString(self::$item->id);
    }

    public static function calleeCallsMethodOfObject(): void {
        self::$item->id = 'x';
        self::callClear();
        takesString(self::$item->id);
    }

    public static function calleeDeclaredLaterAssignsStaticProperty(): void {
        self::$label = 'x';
        self::resetLabel();
        takesString(self::$label);
    }

    public static function calleeInOtherClass(): void {
        self::$item->id = 'x';
        Other::clearItemOfHolder();
        takesString(self::$item->id);
    }

    public static function inheritedCallee(): void {
        self::$item->id = 'x';
        self::clearInBase();
        takesString(self::$item->id);
    }

    public static function globalFunction(): void {
        self::$item->id = 'x';
        clearItemOfHolder();
        takesString(self::$item->id);
    }

    public static function closure(): void {
        $clear = static function (): void {
            Holder::$item->id = null;
        };
        self::$item->id = 'x';
        $clear();
        takesString(self::$item->id);
    }

    public static function arrowFunction(): void {
        $clear = static fn() => Holder::$item->id = null;
        self::$item->id = 'x';
        $clear();
        takesString(self::$item->id);
    }

    // Not looked at, as without quick mode: the class gets a copy of the method of the trait without its node,
    // and a call of an undeclared method calls a copy of `__callStatic()` without its node.
    public static function calleeFromTrait(): void {
        self::$item->id = 'x';
        self::clearFromTrait();
        takesString(self::$item->id);
    }

    public static function undeclaredCallee(): void {
        self::$item->id = 'x';
        self::undeclared();
        takesString(self::$item->id);
    }

    /** @param list<mixed> $args */
    public static function __callStatic(string $name, array $args): void {
        self::$item->id = null;
    }

    private static function clearId(): void {
        self::$item->id = null;
    }

    private static function setId(): void {
        self::$item->id = 'y';
    }

    private static function callSetId(): void {
        self::$item->setId('y');
    }

    private static function clearOther(): void {
        self::$other->id = null;
    }

    private static function callClear(): void {
        self::$item->clear();
    }

    private static function resetLabel(): void {
        self::$label = null;
    }
}

// A function whose name starts with `closure_` is not a closure: it is found by its line and name, as other functions are.
function closure_setItemId(): void {
    Holder::$item->id = 'y';
}

function closure_clearItemId(): void {
    Holder::$item->id = null;
}

final class OtherHolder extends HolderBase {
    public static function staleNullFromFunctionNamedLikeClosure(): void {
        self::$item->id = null;
        closure_setItemId();
        takesString(self::$item->id);
    }

    public static function functionNamedLikeClosure(): void {
        self::$item->id = 'x';
        closure_clearItemId();
        takesString(self::$item->id);
    }
}
