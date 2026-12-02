<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Scopes whose builder may produce another model, or that may fall off the end */
class Shop extends Model
{
    public function scopeSeparate($query)
    {
        $query->setModel(new Post());
        return $query;
    }

    public function scopeFallThrough($query, bool $switch)
    {
        if ($switch) {
            return $query->setModel(new Post());
        }
    }

    public function scopeVoidSwitch($query): void
    {
        $query->setModel(new Post());
    }

    public function scopeWhereThenReturn($query)
    {
        $query->where('a', 1);
        return $query;
    }

    public function scopeAllPaths($query, bool $switch)
    {
        if ($switch) {
            return $query->where('a', 1);
        }
        return $query;
    }
}
