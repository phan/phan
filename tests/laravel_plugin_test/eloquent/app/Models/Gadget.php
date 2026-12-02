<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Accessors and mutators of Laravel 9+, and relations with calls after the call that creates them
 *
 * @property int $get_only
 * @property int $make_get
 * @property int $cached_get
 * @property int $make_set
 * @property int $set_only
 * @property int $positional
 * @property int $cached_set
 * @property int $unreadable
 */
class Gadget extends Model
{
    protected function getOnly(): Attribute
    {
        return Attribute::get(fn () => 1);
    }

    protected function makeGet(): Attribute
    {
        return Attribute::make(get: fn () => 1);
    }

    protected function cachedGet(): Attribute
    {
        return Attribute::get(fn () => 1)->withoutObjectCaching();
    }

    protected function makeSet(): Attribute
    {
        return Attribute::make(set: fn ($value) => (int)$value);
    }

    protected function setOnly(): Attribute
    {
        return Attribute::set(fn ($value) => (int)$value);
    }

    protected function positional(): Attribute
    {
        return new Attribute(null, fn ($value) => (int)$value);
    }

    protected function cachedSet(): Attribute
    {
        return Attribute::make(set: fn ($value) => (int)$value)->shouldCache();
    }

    /** The body cannot be read: taken to be a mutator */
    protected function unreadable(): Attribute
    {
        return $this->buildAttribute();
    }

    private function buildAttribute(): Attribute
    {
        return Attribute::make();
    }

    /** The calls after belongsTo() return another relation */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Post::class)->getRelated()->owner();
    }

    /** A call after belongsTo() that returns the relation */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class)->where('published', true);
    }
}
