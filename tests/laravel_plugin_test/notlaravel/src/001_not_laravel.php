<?php

function not_laravel(): void
{
    \DB::select('select 1');
    $user = auth()->user();
}
