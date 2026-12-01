<?php

namespace Illuminate\Support;

class Arr
{
    /**
     * @param array<mixed> $array
     * @return mixed
     */
    public static function get(array $array, string $key)
    {
        return $array[$key] ?? null;
    }
}
