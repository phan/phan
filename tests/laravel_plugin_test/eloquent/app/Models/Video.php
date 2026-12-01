<?php

namespace App\Models;

use App\Builders\VideoBuilder;
use Illuminate\Database\Eloquent\Model;

/** A model with a builder of its own, from newEloquentBuilder() */
class Video extends Model
{
    /**
     * @param \Illuminate\Database\Query\Builder $query
     */
    public function newEloquentBuilder($query): VideoBuilder
    {
        return new VideoBuilder($query);
    }
}
