<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A model that handles calls itself, with a protected method `mark()` and the (at)mixin methods of a collection
 * @mixin \Illuminate\Support\Collection
 */
class OwnCall extends Model
{
    protected function mark(): void
    {
    }

    /**
     * @param string $method
     * @param array<int,mixed> $parameters
     */
    public function __call($method, $parameters)
    {
        return null;
    }
}
