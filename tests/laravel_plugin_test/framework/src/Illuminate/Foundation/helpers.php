<?php

// Minimal stand-ins for laravel/framework's helpers, with the framework's doc comments.

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;

if (! function_exists('abort')) {
    /**
     * @param  int  $code
     * @param  string  $message
     * @return never
     */
    function abort($code, $message = '')
    {
        throw new \RuntimeException($message, $code);
    }
}

if (! function_exists('abort_if')) {
    /**
     * Throw an HttpException with the given data if the given condition is true.
     *
     * @param  bool  $boolean
     * @param  int  $code
     * @param  string  $message
     * @return void
     */
    function abort_if($boolean, $code, $message = ''): void
    {
        if ($boolean) {
            abort($code, $message);
        }
    }
}

if (! function_exists('abort_unless')) {
    /**
     * Throw an HttpException with the given data unless the given condition is true.
     *
     * @param  bool  $boolean
     * @param  int  $code
     * @param  string  $message
     * @return void
     */
    function abort_unless($boolean, $code, $message = ''): void
    {
        if (! $boolean) {
            abort($code, $message);
        }
    }
}

if (! function_exists('app')) {
    /**
     * Get the available container instance.
     *
     * @template TClass of object
     *
     * @param  string|class-string<TClass>|null  $abstract
     * @param  array<mixed>  $parameters
     * @return ($abstract is class-string<TClass> ? TClass : ($abstract is null ? \Illuminate\Foundation\Application : mixed))
     */
    function app($abstract = null, array $parameters = [])
    {
        return null;
    }
}

if (! function_exists('auth')) {
    /**
     * Get the available auth instance.
     *
     * @param  string|null  $guard
     * @return ($guard is null ? \Illuminate\Contracts\Auth\Factory : \Illuminate\Contracts\Auth\Guard)
     */
    function auth($guard = null): AuthFactory|Guard
    {
        return new \Illuminate\Auth\AuthManager();
    }
}

if (! function_exists('now')) {
    /**
     * Create a new Carbon instance for the current time.
     *
     * @param  \DateTimeZone|string|null  $tz
     */
    function now($tz = null): CarbonInterface
    {
        return new \Illuminate\Support\Carbon();
    }
}

if (! function_exists('resolve')) {
    /**
     * Resolve a service from the container.
     *
     * @template TClass of object
     *
     * @param  string|class-string<TClass>  $name
     * @param  array<mixed>  $parameters
     * @return ($name is class-string<TClass> ? TClass : mixed)
     */
    function resolve($name, array $parameters = [])
    {
        return app($name, $parameters);
    }
}

if (! function_exists('today')) {
    /**
     * Create a new Carbon instance for the current date.
     *
     * @param  \DateTimeZone|string|null  $tz
     * @return \Illuminate\Support\Carbon
     */
    function today($tz = null): CarbonInterface
    {
        return new \Illuminate\Support\Carbon();
    }
}
