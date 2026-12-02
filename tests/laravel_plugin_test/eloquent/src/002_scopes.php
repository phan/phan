<?php

use App\Models\User;

/**
 * Local scopes
 */
function scopes(): void
{
    $active = User::active();                        '@phan-debug-var $active';
    $active_get = User::query()->active()->get();    '@phan-debug-var $active_get';
    $of_role = User::ofRole('admin');                '@phan-debug-var $of_role';
    $chained = User::where('a', 1)->active()->ofRole('admin')->first(); '@phan-debug-var $chained';
    // A scope with the Scope attribute (Laravel 12+): a protected method that __callStatic() and __call() call on the builder
    $verified = User::verified()->first();           '@phan-debug-var $verified';
    $verified2 = (new User())->verified();           '@phan-debug-var $verified2';
    // A dynamic where on a builder
    $where_email = User::query()->whereEmail('a@example.com'); '@phan-debug-var $where_email';
    // A scope that returns something else
    $weird = User::weird();                          '@phan-debug-var $weird';

    // Still reported: the arguments of the scope (without the builder)
    User::ofRole();
    User::query()->ofRole(['not a string']);
}
