<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Team extends Model
{
    /**
     * A static method of the model: it is called, not forwarded to the builder
     *
     * @param array<string,mixed> $attributes
     */
    public static function create(array $attributes): string
    {
        return '';
    }
}
