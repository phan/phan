<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UnknownScope extends Model
{
    public function scopeMark($query)
    {
        return 42;
    }
}
