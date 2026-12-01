<?php

namespace Illuminate\Database\Concerns;

// A minimal stand-in for laravel/framework 10.x's BuildsQueries
trait BuildsQueries
{
    /**
     * Execute the query and get the first result.
     *
     * @param  array|string  $columns
     * @return \Illuminate\Database\Eloquent\Model|object|static|null
     */
    public function first($columns = ['*'])
    {
        return null;
    }
}
