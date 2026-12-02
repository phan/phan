<?php

namespace App\Models;

use App\Builders\OwnCallBuilder;
use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    /** @param \Illuminate\Database\Query\Builder $query */
    public function newEloquentBuilder($query): OwnCallBuilder
    {
        return new OwnCallBuilder($query);
    }

    public function scopeOpen($query): void
    {
    }
}
