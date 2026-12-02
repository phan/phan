<?php

namespace App\Models;

use App\Builders\LibraryBuilder;
use App\Builders\UnboundBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Scopes that return builders of the application's classes */
class Library extends Model
{
    /** @return LibraryBuilder another builder class of the same model: that builder */
    public function scopeCustom($query)
    {
        return new LibraryBuilder(new \Illuminate\Database\Query\Builder());
    }

    /** @return Builder the builder it was given, typed loosely: the builder */
    public function scopeLoose($query)
    {
        return $query;
    }

    /** @return UnboundBuilder a builder class whose model is not known: unknown */
    public function scopeUnbound($query)
    {
        return new UnboundBuilder(new \Illuminate\Database\Query\Builder());
    }
}
