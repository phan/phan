<?php

namespace Illuminate\Database\Query;

// A minimal stand-in for laravel/framework 10.x's base query builder
class Builder
{
    /**
     * @param  \Closure|string|array  $column
     * @param  mixed  $operator
     * @param  mixed  $value
     * @param  string  $boolean
     * @return $this
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        return $this;
    }

    /**
     * @param  string  $columns
     * @return int
     */
    public function count($columns = '*')
    {
        return 0;
    }
}
