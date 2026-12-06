<?php
// A class can declare a static property and a magic property (with @property, through __get()/__set()) of the same name:
// `$obj->type` goes to the magic methods, `Cls::$type` reads the static property.

function static_magic_expects_int(int $x): void {}

/**
 * @property ?array $type
 */
class StaticMagicSame {
    public static string $type = '';
    public function __get(string $name) { return null; }
    public function __set(string $name, $value) {}
    public function __unset(string $name) {}

    public static function f(self $post): string {
        return $post::$type . static::$type . self::$type;
    }

    public function g(): void {
        static_magic_expects_int(self::$type);
        static_magic_expects_int($this->type);
        $this->type = [1];
        $x = $this->type;
        static_magic_expects_int($x);
        $this->type = null;
        unset($this->type);
        self::$type = 'x';
    }
}

function static_magic_same(StaticMagicSame $obj): void {
    static_magic_expects_int(StaticMagicSame::$type);
    static_magic_expects_int($obj::$type);
    static_magic_expects_int($obj->type);
    $obj->type = ['a'];
    unset($obj->type);
    StaticMagicSame::$type = 'y';
}

// The static property is declared in a parent class, and the @property on the child class
class StaticMagicParent {
    public static string $kind = '';
    public function __get(string $name) { return null; }
    public function __set(string $name, $value) {}
}

/**
 * @property ?array $kind
 */
class StaticMagicChild extends StaticMagicParent {
    public function g(): void {
        static_magic_expects_int(static::$kind);
        static_magic_expects_int($this->kind);
    }
}

function static_magic_child(StaticMagicChild $obj): void {
    static_magic_expects_int(StaticMagicChild::$kind);
    static_magic_expects_int($obj->kind);
    $obj->kind = [2];
}

// The @property is on a parent class, and the static property on the child class
/**
 * @property ?array $label
 */
class StaticMagicAnnotatedParent {
    public function __get(string $name) { return null; }
    public function __set(string $name, $value) {}
}

class StaticMagicDeclaringChild extends StaticMagicAnnotatedParent {
    public static string $label = '';
    public function g(): void {
        static_magic_expects_int(self::$label);
        static_magic_expects_int($this->label);
    }
}

function static_magic_declaring_child(StaticMagicDeclaringChild $obj): void {
    static_magic_expects_int(StaticMagicDeclaringChild::$label);
    static_magic_expects_int($obj->label);
}

// A protected static property
/**
 * @property ?array $secret
 */
class StaticMagicProtected {
    protected static string $secret = '';
    public function __get(string $name) { return null; }
    public function __set(string $name, $value) {}
    public function g(): void {
        static_magic_expects_int(static::$secret);
        static_magic_expects_int($this->secret);
    }
}

function static_magic_protected(StaticMagicProtected $obj): void {
    static_magic_expects_int($obj->secret);
    echo StaticMagicProtected::$secret;  // still inaccessible
}

// Control: a static property without @property is still reported when accessed as an instance property
class StaticMagicControl {
    public static string $type = '';
    public function __get(string $name) { return null; }
}

function static_magic_control(StaticMagicControl $obj): void {
    echo $obj->type;
    echo StaticMagicControl::$type;
}

/**
 * @property string $count
 */
class StaticMagicNarrowed
{
    public static ?int $count = null;

    public function __get(string $name)
    {
        return '';
    }

    public static function assignStatic(): void
    {
        // An assignment to the static property stores the value
        self::$count = 42;
        static_magic_expects_int(self::$count);
    }

    public function assignInstance(): void
    {
        // An assignment to the magic property goes through __set()
        $this->count = 'x';
        static_magic_expects_int($this->count);
    }
}

class StaticMagicNullableParent
{
    public static ?int $level = null;

    public function __get(string $name)
    {
        return '';
    }
}

/**
 * @property string $level
 */
class StaticMagicNullableChild extends StaticMagicNullableParent
{
    public static function narrowed(): void
    {
        // A check of the inherited static property through the child narrows it, as does an assignment
        if (StaticMagicNullableChild::$level !== null) {
            static_magic_expects_int(StaticMagicNullableChild::$level);
        }
        if (static::$level !== null) {
            static_magic_expects_int(static::$level);
        }
        StaticMagicNullableChild::$level = 5;
        static_magic_expects_int(StaticMagicNullableChild::$level);
    }
}

/**
 * @property int $size
 */
class StaticMagicDestructured
{
    public static float $size = 1.5;

    public function __get(string $name)
    {
        return 1;
    }

    public function __set(string $name, $value): void
    {
    }
}

function static_magic_destructure(StaticMagicDestructured $obj): void
{
    // An array destructuring into the magic property does not give it the type of the static property
    [$obj->size] = [1];
    static_magic_expects_int($obj->size);
}

/**
 * @property ?string $label
 */
class StaticMagicWidened
{
    public static int $label = 1;

    public function __get(string $name)
    {
        return null;
    }

    public function __set(string $name, $value): void
    {
    }

    public function setLabel(): void
    {
        $this->label = 'x';
    }

    public function check(): void
    {
        if ($this->label === null) {
            $this->setLabel();
            // After the call, the magic property has its own declared type (not the type of the static property)
            static_magic_expects_int($this->label);
        }
    }
}
