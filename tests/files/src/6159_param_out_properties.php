<?php

namespace ParamOut6159;

// A property passed by reference to a parameter with `@param-out` has the type of the annotation in the rest of the scope,
// as after an assignment: its declared type does not change.

class Matcher
{
    /**
     * @param mixed $matches
     * @param-out list<string> $matches
     */
    public static function match(string $s, &$matches): bool
    {
        $matches = [$s];
        return true;
    }

    /**
     * @param mixed $count
     * @param-out int $count
     */
    public static function count(string $s, &$count): void
    {
        $count = \strlen($s);
    }
}

class Holder
{
    /** @var ?list<string> */
    public $matches = null;
    /** @var ?array<string,mixed> */
    public $labels = null;
    /** @var array<string,mixed> */
    public $values = [];
    /** @var ?list<string> */
    public static $static_matches = null;

    public function declaredNullable(string $s): void
    {
        Matcher::match($s, $this->matches);
        $matches = $this->matches;
        '@phan-debug-var $matches';
        echo \count($matches);
        // Not reported: the call assigned a list
        echo $this->matches[0];
    }

    public function outsideDeclaredType(string $s): void
    {
        // The type of the annotation is not compatible with the type of the property: reported, and the property keeps its declared type
        Matcher::count($s, $this->labels);
        echo \count($this->labels);
    }

    public function staticProperty(string $s): void
    {
        Matcher::match($s, self::$static_matches);
        echo self::$static_matches[0];
        Matcher::match($s, static::$static_matches);
        echo static::$static_matches[0];
    }

    public static function otherObject(self $other, string $s): void
    {
        Matcher::match($s, $other->matches);
        echo $other->matches[0];
    }

    public function offsetOfProperty(string $s): void
    {
        Matcher::count($s, $this->values['k']);
        $values = $this->values;
        '@phan-debug-var $values';
        echo \count($values);
    }
}

function without_call(Holder $h): void
{
    // Still reported where nothing was assigned
    echo $h->matches[0];
}
