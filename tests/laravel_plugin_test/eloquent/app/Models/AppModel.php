<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The application's base model, whose __call() may handle some calls before the framework's */
abstract class AppModel extends Model
{
    /**
     * @param string $method
     * @param array<int,mixed> $parameters
     */
    public function __call($method, $parameters)
    {
        return parent::__call($method, $parameters);
    }
}
