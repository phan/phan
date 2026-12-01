<?php

namespace App\Models;

use App\Concerns\HasSchemalessAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A model with a trait that has (at)mixin Collection and its own __get() (as spatie/laravel-schemaless-attributes) */
class Server extends Model
{
    use HasSchemalessAttributes;

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
