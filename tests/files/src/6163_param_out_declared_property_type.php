<?php

namespace ParamOut6163;

/**
 * @param mixed $out
 * @param-out array $out
 */
function fill_array(&$out): void
{
    $out = [];
}

/**
 * @param mixed $out
 * @param-out int $out
 */
function fill_int(&$out): void
{
    $out = 1;
}

// The type of the annotation is checked against the declared type of the property, not against what it is known to be before the call
class P
{
    public ?array $p = null;
    public static ?array $sp = null;

    public function afterNull(): void
    {
        $this->p = null;
        fill_array($this->p);
        echo \count($this->p);
    }

    public function staticAfterNull(): void
    {
        self::$sp = null;
        fill_array(self::$sp);
        echo \count(self::$sp);
    }

    public static function otherObject(P $o): void
    {
        $o->p = null;
        fill_array($o->p);
        echo \count($o->p);
    }

    public function afterCondition(): void
    {
        if ($this->p === null) {
            fill_array($this->p);
            echo \count($this->p);
        }
    }

    public function incompatible(): void
    {
        // Still reported
        fill_int($this->p);
    }
}
