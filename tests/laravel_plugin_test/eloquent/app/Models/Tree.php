<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Scopes without types that call themselves or each other: not known to return the builder (and no endless inspection) */
class Tree extends Model
{
    public function scopeDepth($query, int $n)
    {
        if ($n > 0) {
            return $query->depth($n - 1);
        }
        return $query;
    }

    public function scopePing($query, int $n)
    {
        if ($n > 0) {
            return $query->pong($n - 1);
        }
        return $query;
    }

    public function scopePong($query, int $n)
    {
        if ($n > 0) {
            return $query->ping($n - 1);
        }
        return $query;
    }

    public function scopeThroughModel($query, int $n)
    {
        if ($n > 0) {
            return static::throughModel($n - 1);
        }
        return $query;
    }
}
