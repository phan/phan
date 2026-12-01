<?php

use Illuminate\Http\Request;

function unresolved_config(Request $request): void
{
    // Neither the aliases of config/app.php nor the default aliases are known
    \DB::select('select 1');

    // The guards of config/auth.php are not known: as declared
    $user = auth()->user();                '@phan-debug-var $user';
    $user2 = $request->user();             '@phan-debug-var $user2';
}
