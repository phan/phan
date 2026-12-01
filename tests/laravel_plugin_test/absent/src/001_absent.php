<?php

function absent_config(): void
{
    // The default aliases
    \DB::select('select 1');
    \Log::info('message');
    // Not a default alias
    \Helper::help();

    // The base config/auth.php: env('AUTH_MODEL', App\Models\User::class)
    $user = auth()->user();                '@phan-debug-var $user';
}
