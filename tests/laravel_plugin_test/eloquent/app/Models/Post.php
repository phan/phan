<?php

namespace App\Models;

use App\Builders\PostBuilder;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A model with a builder of its own, with the attribute of Laravel 12+ */
#[UseEloquentBuilder(PostBuilder::class)]
class Post extends BaseModel
{
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
