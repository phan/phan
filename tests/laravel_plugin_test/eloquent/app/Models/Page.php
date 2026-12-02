<?php

namespace App\Models;

use App\Builders\UnboundBuilder;
use Illuminate\Database\Eloquent\Model;

/** A model whose builder does not bind TModel (as BookStack's EntityQueryBuilder) */
class Page extends Model
{
    /**
     * @param \Illuminate\Database\Query\Builder $query
     */
    public function newEloquentBuilder($query): UnboundBuilder
    {
        return new UnboundBuilder($query);
    }
}
