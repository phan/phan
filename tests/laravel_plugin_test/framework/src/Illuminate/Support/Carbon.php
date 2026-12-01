<?php

namespace Illuminate\Support;

use Carbon\CarbonInterface;

class Carbon implements CarbonInterface
{
    public function toDateString(): string
    {
        return '';
    }

    /** A method that only Illuminate\Support\Carbon has (in the framework, it has the Macroable and Conditionable methods) */
    public function when(bool $value): static
    {
        return $this;
    }
}
