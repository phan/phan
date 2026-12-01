<?php

namespace App\Models;

use App\Builders\PostBuilder;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;

/** A model with a builder of its own, with the attribute of Laravel 12+ */
#[UseEloquentBuilder(PostBuilder::class)]
class Post extends BaseModel
{
}
