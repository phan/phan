<?php

namespace App\Models;

use App\Builders\CommentBuilder;
use Illuminate\Database\Eloquent\Model;

/** A model with a builder of its own, in the static property $builder */
class Comment extends Model
{
    protected static string $builder = CommentBuilder::class;
}
