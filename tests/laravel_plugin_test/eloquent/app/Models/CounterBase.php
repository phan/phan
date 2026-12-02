<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A base model with native properties */
abstract class CounterBase extends Model
{
    protected int $count = 0;

    public int $visible = 0;
}
