<?php

namespace App\Builders;

use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends Builder<Post>
 */
class PostBuilder extends Builder
{
    public function published(): static
    {
        return $this->where('published', true);
    }
}
