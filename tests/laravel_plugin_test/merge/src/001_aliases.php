<?php

// The default aliases (Facade::defaultAliases()), the aliases that config/app.php merges into them, and a package's alias
function laravel_aliases(\Eloquent $model): void
{
    \DB::affectingStatement('delete from users');
    \Log::info('message');
    echo \App::version();
    \Arr::get([], 'key');
    $model->save();
    echo \Helper::help();
    \Debugbar::info('a package alias');

    // Still reported: a wrong argument type for a facade method
    \DB::affectingStatement(['not a string']);
    // The package acme/ignored is in 'dont-discover'
    \Ignored::x();
    // The class of this default alias does not exist
    \Missing::x();
    // Not an alias
    \Undeclared::x();
    // Thing is a declared class, so the alias with its name is not used
    echo \Thing::own();
    echo \Thing::help();
    // config/app.php forgets this default alias
    \Auth::user();
}
