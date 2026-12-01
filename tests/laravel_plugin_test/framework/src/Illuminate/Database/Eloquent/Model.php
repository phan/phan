<?php

namespace Illuminate\Database\Eloquent;

abstract class Model
{
    public function save(): bool
    {
        return true;
    }
}
