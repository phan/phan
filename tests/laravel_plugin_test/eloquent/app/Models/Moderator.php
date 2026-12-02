<?php

namespace App\Models;

/** A subclass of a model: parent::, self:: and static:: forward the called class to __call()/__callStatic() (late static binding) */
class Moderator extends User
{
    public function firstViaParent(): ?self
    {
        $first = parent::first();                    '@phan-debug-var $first';
        return $first;
    }

    public static function firstViaParentStatic(): ?static
    {
        return parent::first();
    }

    public function viaSelfAndStatic(): void
    {
        $self = self::first();                       '@phan-debug-var $self';
        $static = static::first();                   '@phan-debug-var $static';
        $create = static::create(['name' => 'x']);   '@phan-debug-var $create';
    }
}
