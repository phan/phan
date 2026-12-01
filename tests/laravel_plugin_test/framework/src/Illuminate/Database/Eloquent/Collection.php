<?php

namespace Illuminate\Database\Eloquent;

use Illuminate\Support\Collection as BaseCollection;

// A minimal stand-in for laravel/framework 13.x's Eloquent Collection
/**
 * @template TKey of array-key
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends \Illuminate\Support\Collection<TKey, TModel>
 */
class Collection extends BaseCollection
{
}
