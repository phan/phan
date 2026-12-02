<?php

namespace App\Builders;

use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;

/**
 * A generic builder whose template type is not its model: the model is Post (from (at)extends), not its template argument
 *
 * @template TTag
 * @extends Builder<Post>
 * @suppress PhanGenericConstructorTypes (the constructor of Builder has no template type)
 */
class TaggedBuilder extends Builder
{
    /** @return TTag|null */
    public function tag()
    {
        return null;
    }
}
