<?php

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StoreUserRequest extends FormRequest
{
}

function laravel_auth(Request $request, StoreUserRequest $form_request, string $guard_name): void
{
    $manager = auth();                     '@phan-debug-var $manager';
    $manager_null = auth(null);            '@phan-debug-var $manager_null';
    $guard = auth('admin');                '@phan-debug-var $guard';
    // The default guard 'web' (env('AUTH_GUARD', 'web')) uses the model App\Models\User (env('AUTH_MODEL', User::class))
    $user1 = auth()->user();               '@phan-debug-var $user1';
    $user2 = Auth::user();                 '@phan-debug-var $user2';
    $user3 = $request->user();             '@phan-debug-var $user3';
    $user4 = $form_request->user();        '@phan-debug-var $user4';
    // A guard that is named
    $admin = $request->user('admin');      '@phan-debug-var $admin';
    // Any guard
    $any1 = Auth::guard('admin')->user();  '@phan-debug-var $any1';
    $any2 = auth('admin')->user();         '@phan-debug-var $any2';
    $any3 = $request->user($guard_name);   '@phan-debug-var $any3';
    // A guard that is not in config/auth.php
    $unknown = $request->user('api');      '@phan-debug-var $unknown';
    // As declared
    $id1 = auth()->id();                   '@phan-debug-var $id1';
    $id2 = Auth::id();                     '@phan-debug-var $id2';
    $check = auth()->check();              '@phan-debug-var $check';

    if ($user1) {
        echo count($user1->posts());
        // Still reported: a call of a method of the user model with a wrong argument
        // (models forward unknown methods to their query builder with __call(), so an unknown method is not reported)
        $user1->getAuthIdentifier('extra');
    }
}

function laravel_auth_alternatives(bool $flag, Request $request): void
{
    // auth() with a guard name or null
    $manager_or_guard = auth($flag ? 'admin' : null);   '@phan-debug-var $manager_or_guard';
    // The default guard or the guard 'admin'
    $user_or_admin = $request->user($flag ? 'admin' : null); '@phan-debug-var $user_or_admin';
    // A guard that is not in config/auth.php among the alternatives: as declared
    $unknown = $request->user($flag ? 'admin' : 'api'); '@phan-debug-var $unknown';
}
