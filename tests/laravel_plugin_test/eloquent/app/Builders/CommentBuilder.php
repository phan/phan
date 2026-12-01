<?php

namespace App\Builders;

use Illuminate\Database\Eloquent\Builder;

/**
 * @template TModel of \App\Models\Comment
 * @extends Builder<TModel>
 * @suppress PhanGenericConstructorTypes (the constructor of Builder has no template type)
 */
class CommentBuilder extends Builder
{
    /** @return $this */
    public function approved()
    {
        return $this->where('approved', true);
    }
}
