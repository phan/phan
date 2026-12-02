<?php

namespace App\Concerns;

use Illuminate\Support\Collection;

/**
 * @mixin Collection
 */
trait HasSchemalessAttributes
{
    /**
     * @param string $key
     * @return mixed|Collection
     */
    public function __get($key)
    {
        if ($key === 'extra_attributes') {
            return new Collection();
        }

        // (The real trait returns parent::__get($key))
        return null;
    }
}
