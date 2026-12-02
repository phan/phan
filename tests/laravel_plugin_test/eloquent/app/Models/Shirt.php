<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Shirt extends Model
{
    /**
     * A scope with the name of a method of the base query builder: Builder::__call() calls it before the base query builder
     * @param Builder<self> $query
     */
    public function scopeLimit(Builder $query, string $size): void
    {
    }

    /** @param Builder<self> $query */
    public function scopeColor(Builder $query, int $code): void
    {
    }

    /**
     * Model::callNamedScope() prefers the method with the Scope attribute to scopeColor()
     * @param Builder<self> $query
     */
    #[Scope]
    protected function color(Builder $query, string $name): void
    {
    }
}
