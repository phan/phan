<?php

namespace Illuminate\Database\Concerns;

// A minimal stand-in for laravel/framework 13.x's BuildsQueries
/**
 * @template TValue
 */
trait BuildsQueries
{
    /**
     * Execute the query and get the first result.
     *
     * @param  array|string  $columns
     * @return TValue|null
     */
    public function first($columns = ['*'])
    {
        return null;
    }
}
