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

// (The type of what this returns is unknown: it has no return type)
function truthy_nested_dim_unknown_6124($x) { return $x; }

/**
 * isset() of a field shows that the variable is defined, also when its type is unknown,
 * and a truthy field shows that the variable is defined and not null.
 */
function truthy_nested_dim_possibly_undefined_6124(bool $b, array $ids, $p): void {
    if ($b) {
        $a = truthy_nested_dim_unknown_6124($p);
    }
    foreach ($ids as $id) {
        if (isset($a['r'][$id])) {
            echo $a['r'][$id];
        }
    }
    if ($a['x']['y']) {  // still reported: $a is possibly undeclared
        echo $a['x']['z'];
    }
    echo $a['z'];  // still reported
}

// A truthy field shows that the root is not null or false (it isn't made an array shape when it may be an object)
/** @param ArrayAccess<string,bool>|false $obj */
function truthy_field_root_1_6124($obj): void { if (@$obj['enabled']) { '@phan-debug-var $obj'; $obj->offsetGet('x'); } }
/** @param ArrayAccess<string,bool>|null $obj */
function truthy_field_root_2_6124($obj): void { if (@$obj['enabled']) { '@phan-debug-var $obj'; $obj->offsetGet('x'); } }
/** @param ArrayAccess<string,bool>|false|null $obj */
function truthy_field_root_3_6124($obj): void { if (@$obj['enabled']) { '@phan-debug-var $obj'; $obj->offsetGet('x'); } }
/** @param array|false $obj */
function truthy_field_root_4_6124($obj): void { if (@$obj['enabled']) { '@phan-debug-var $obj'; } }
function truthy_field_root_5_6124(mixed $obj): void { if (@$obj['enabled']) { '@phan-debug-var $obj'; } }
/** @param ArrayAccess<string,array>|false $obj */
function truthy_field_root_6_6124($obj): void { if (@$obj['a']['b']) { '@phan-debug-var $obj'; $obj->offsetGet('x'); } }
