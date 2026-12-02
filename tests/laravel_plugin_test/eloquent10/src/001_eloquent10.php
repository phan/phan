<?php

use App\Models\User;

/**
 * The same calls as in ../eloquent: nothing is resolved by the plugin
 */
function eloquent10(int $id): void
{
    $query = User::query();                      '@phan-debug-var $query';
    $where = User::where('name', 'x');           '@phan-debug-var $where';
    $find = User::find($id);                     '@phan-debug-var $find';
    $first = User::query()->first();             '@phan-debug-var $first';
    $create = User::create(['name' => 'x']);     '@phan-debug-var $create';
    $count = User::count();                      '@phan-debug-var $count';
    $active = User::active();                    '@phan-debug-var $active';
    $all = User::all();                          '@phan-debug-var $all';
    $posts = (new User())->posts;                '@phan-debug-var $posts';
}
