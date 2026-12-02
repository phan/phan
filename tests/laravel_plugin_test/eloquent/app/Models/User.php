<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $name
 * @property Team|Profile|null $owner a polymorphic relation that the model declares
 */
class User extends Model
{
    // Relations

    /** The related model is read from the body */
    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'author_id');
    }

    /** @return HasOne<Profile, $this> the declared template arguments */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    /** A call on the relation follows: the declared class is that of the call */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class)->where('active', true);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user')->withPivot('expires_at');
    }

    public function imageable(): MorphTo
    {
        return $this->morphTo();
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /** The related class is not a literal */
    public function latestThing(): HasMany
    {
        return $this->hasMany($this->thingClass());
    }

    public function thingClass(): string
    {
        return Post::class;
    }

    /** A relation, but `$avatar` is the get mutator below */
    public function avatar(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function getAvatarAttribute(): string
    {
        return '';
    }

    /** A relation, but `$name` is declared with (at)property */
    public function name(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    // Local scopes

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('active', true);
    }

    /** Without types: returns the result of calls on its builder */
    public function scopeOfRole($query, string $role)
    {
        return $query->where('role', $role);
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function verified(Builder $query): void
    {
        $query->where('verified', true);
    }

    /** Returns something else than the builder: the result is not known */
    public function scopeWeird($query)
    {
        return 42;
    }
}
