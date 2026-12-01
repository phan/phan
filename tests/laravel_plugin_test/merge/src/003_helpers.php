<?php

use App\Models\User;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\Facades\App;

function laravel_container(string $key): void
{
    // Container keys from Application::registerCoreContainerAliases()
    $cache = app('cache');                           '@phan-debug-var $cache';
    $config = resolve('config');                     '@phan-debug-var $config';
    $cache2 = App::make('cache');                    '@phan-debug-var $cache2';
    echo app('config')->get('app.name');
    // Class names
    $cache3 = app(CacheManager::class);              '@phan-debug-var $cache3';
    $cache4 = App::make(CacheManager::class);        '@phan-debug-var $cache4';
    $cache5 = App::makeWith(CacheManager::class, []); '@phan-debug-var $cache5';
    $app = app();                                    '@phan-debug-var $app';
    // As declared: unknown keys, a key whose class does not exist, a key that is not a literal
    $unknown = app('unknown');                       '@phan-debug-var $unknown';
    $missing = app('missing');                       '@phan-debug-var $missing';
    $dynamic = App::make($key);                      '@phan-debug-var $dynamic';
    // Still reported
    app('cache')->undeclaredMethod();
}

function laravel_dates(): void
{
    $now = now();                                    '@phan-debug-var $now';
    $today = today();                                '@phan-debug-var $today';
    $now->when(true)->toDateString();
}

function laravel_assertions(?User $a, ?User $b, ?User $c, ?User $d): void
{
    abort_if($a === null, 404);
    '@phan-debug-var $a';
    abort_unless($b !== null, 403);
    '@phan-debug-var $b';
    throw_if(!$c, \RuntimeException::class);
    '@phan-debug-var $c';
    throw_unless($d, \RuntimeException::class);
    '@phan-debug-var $d';
}

function laravel_container_interface(): void
{
    // A key bound to an interface
    $guard = app('auth.driver');                     '@phan-debug-var $guard';
}

function laravel_container_alternatives(bool $flag, string $any): void
{
    // Each possible value of the argument is resolved: the key or the null of the helper's conditional return type
    $maybe_key = $flag ? 'cache' : null;
    $cache_or_app = app($maybe_key);                 '@phan-debug-var $cache_or_app';
    $two_keys = app($flag ? 'cache' : 'config');     '@phan-debug-var $two_keys';
    // A string that may be any string: as declared
    $key_or_any = app($flag ? 'cache' : $any);       '@phan-debug-var $key_or_any';
    $made = App::make($flag ? 'cache' : $any);       '@phan-debug-var $made';
}

function laravel_container_unknown_alternative(bool $flag): void
{
    // One possible value is a key that is not known (an application binding): the type of the call is not known
    $unknown = app($flag ? 'cache' : 'unknown');     '@phan-debug-var $unknown';
}

/**
 * An unpacked argument may supply nothing, and a class-string without a class may be any class:
 * the declared types are kept.
 * @param class-string<\Illuminate\Cache\CacheManager>|class-string $class
 */
function unpacked_and_unknown_class(bool $flag, string $class, \Illuminate\Http\Request $request): void
{
    $args = $flag ? ['cache'] : [];
    $unpacked = app(...$args);
    '@phan-debug-var $unpacked';
    $unpacked_auth = auth(...($flag ? ['admin'] : []));
    '@phan-debug-var $unpacked_auth';
    $unpacked_user = $request->user(...($flag ? ['admin'] : []));
    '@phan-debug-var $unpacked_user';
    $any_class = \App::make($class);
    '@phan-debug-var $any_class';
}
