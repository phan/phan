<?php

function legacy_bootstrap(): void
{
    // The default aliases
    \DB::select('select 1');
    \Log::info('message');
    // Not a default alias
    \Helper::help();
}
