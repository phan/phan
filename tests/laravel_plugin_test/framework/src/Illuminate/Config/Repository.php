<?php

namespace Illuminate\Config;

class Repository
{
    /** @return mixed */
    public function get(string $key, mixed $default = null)
    {
        return $default;
    }
}
