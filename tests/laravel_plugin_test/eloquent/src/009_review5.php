<?php

use App\Models\User;

/**
 * Cases of the fifth review of the Eloquent support: receivers whose model is a template type
 *
 * @template T of User
 * @param class-string<T> $class
 * @param T $model
 * @return T
 */
function make_model(string $class, User $model)
{
    // The model is T (not User, the bound of T): unknown, and no PhanTypeMismatchReturn for `return $class::create([])`
    $where = $class::where('a', 1);                  '@phan-debug-var $where';
    $instance = $model->where('a', 1);               '@phan-debug-var $instance';
    return $class::create([]);
}

/**
 * Without a template type: the class-string's class
 *
 * @param class-string<User> $class
 */
function make_user(string $class): User
{
    $user = $class::create([]);                      '@phan-debug-var $user';
    return $user;
}
