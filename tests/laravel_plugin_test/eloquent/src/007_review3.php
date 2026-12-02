<?php

use App\Models\Counter;
use App\Models\NeedsArg;
use App\Models\OwnCall;
use App\Models\Shop;

/**
 * Cases of the third review of the Eloquent support
 */
function review3(Counter $counter, NeedsArg|OwnCall $either, OwnCall|NeedsArg $other): void
{
    // From outside: a public native property is written by PHP (reported); protected and private ones go to __set() (not reported)
    $counter->visible = 'bad';
    $counter->count = '3';
    $counter->own = '3';
    $counter->votes = '3';

    // Scopes that may change the model of their builder: unknown
    $separate = Shop::separate();                    '@phan-debug-var $separate';
    $void_switch = Shop::voidSwitch();               '@phan-debug-var $void_switch';
    // Falling off the end gives the builder (null for callScope())
    $fall_through = Shop::fallThrough(true);         '@phan-debug-var $fall_through';
    // Calls declared to return the same builder keep it
    $where = Shop::whereThenReturn();                '@phan-debug-var $where';
    $all_paths = Shop::allPaths(true);               '@phan-debug-var $all_paths';

    // A union where a plugin does not know the method for one class: its scope is not used for the arguments
    // (the missing method, the protected method and the (at)mixin copy of OwnCall go to its own __call()).
    // PhanAccessMethodProtectedWithCallMagicMethod for OwnCall::mark() is what Phan reports without the plugin.
    $either->mark();
    $other->mark();
    $either->toArray();
    // Still reported: the scope of a single class
    NeedsArg::mark();
}
