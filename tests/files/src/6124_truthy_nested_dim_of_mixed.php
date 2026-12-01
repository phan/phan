<?php
// The truthiness of $x['a']['b'] doesn't make $x['a'] an array shape when $x['a'] may be an ArrayAccess object.
function truthy_nested_dim_6124($app, ArrayAccess $obj): void {
    if ($app['config']['useRedis']) {
        $app['config']->set('cache.prefix', '');
    }
    if ($app['b']) {
        $app->set('x', '');
    }
    if ($obj['a']['b']) {
        '@phan-debug-var $obj';
        $obj->offsetGet('a');
    }
}

/**
 * @param array{a?:array{b?:int}} $s
 * @param array<string,array<string,?int>> $nested
 */
function truthy_nested_dim_array_6124(array $s, array $nested): void {
    if ($s['a']['b']) {
        '@phan-debug-var $s';
        $s['a']->set();  // still reported: $s['a'] is an array
    }
    if ($nested['a']['b']) {
        '@phan-debug-var $nested';
    }
}

/**
 * @param array{config:ArrayAccess} $app
 * @param array|bool|null|object $row
 */
function truthy_nested_dim_known_6124(array $app, $row): void {
    if ($app['config']['useRedis']) {
        $app['config']->offsetGet('x');  // $app['config'] is an object, not an array shape
    }
    if ($row['total']) {
        '@phan-debug-var $row';  // still narrowed: not null or false
    }
}
