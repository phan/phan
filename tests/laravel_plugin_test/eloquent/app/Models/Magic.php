<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A model that handles calls itself: what its __call() and __callStatic() return is not known */
class Magic extends Model
{
    /**
     * @param string $method
     * @param array<int,mixed> $parameters
     */
    public function __call($method, $parameters)
    {
        if ($method === 'where') {
            return 42;
        }
        return parent::__call($method, $parameters);
    }

    /**
     * @param string $method
     * @param array<int,mixed> $parameters
     */
    public static function __callStatic($method, $parameters)
    {
        return 'static';
    }
}
