<?php

use Illuminate\Http\Request;

function literal_config(Request $request): void
{
    echo \App::version();
    \Auth::check();
    // Not in the literal 'aliases' of config/app.php (the default aliases are not added)
    \DB::select('select 1');

    // The model of the provider is not known: as declared
    $user = auth()->user();                '@phan-debug-var $user';
    $user2 = $request->user();             '@phan-debug-var $user2';
    $user3 = \Auth::user();                '@phan-debug-var $user3';
}
