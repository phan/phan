<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Scopes whose result is a builder of another model, the same model, or an unspecified model */
class Catalog extends Model
{
    /** @return Builder<Post> */
    public function scopePosts($query)
    {
        return Post::query();
    }

    public function scopeSwitched($query)
    {
        return $query->setModel(new Post());
    }

    /** @return Builder<self> */
    public function scopeSame($query)
    {
        return $query->where('a', 1);
    }

    /** @return Builder */
    public function scopePlain($query)
    {
        return $query;
    }

    /** @return ?Builder<Post> */
    public function scopeMaybePosts($query)
    {
        return null;
    }

    /** A reference parameter of a scope gets a copy of the argument (__call() and __callStatic() get the arguments in an array) */
    public function scopeTagged($query, string &$tag): void
    {
        $tag = 'changed';
    }
}
