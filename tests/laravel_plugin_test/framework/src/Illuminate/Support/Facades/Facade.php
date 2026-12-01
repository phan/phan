<?php

namespace Illuminate\Support\Facades;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

// A minimal stand-in for laravel/framework's Facade (LaravelPlugin reads defaultAliases() from this file)
abstract class Facade
{
    /**
     * Get the application default aliases.
     *
     * @return \Illuminate\Support\Collection
     */
    public static function defaultAliases()
    {
        return new Collection([
            'App' => App::class,
            'Arr' => Arr::class,
            'Auth' => Auth::class,
            'DB' => DB::class,
            'Eloquent' => Model::class,
            'Log' => Log::class,
            'Missing' => Missing::class,
        ]);
    }

    /**
     * @param string $method
     * @param array<int,mixed> $args
     * @return mixed
     */
    public static function __callStatic($method, $args)
    {
        return null;
    }
}
