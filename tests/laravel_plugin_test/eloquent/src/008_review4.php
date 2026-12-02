<?php

use App\Models\Library;
use App\Models\Page;
use App\Models\Video;

/**
 * Cases of the fourth review of the Eloquent support: scopes that return builders of the application's classes
 */
function review4(): void
{
    // Another builder class of the same model: that builder (and its own methods)
    $custom = Library::custom()->shelved();          '@phan-debug-var $custom';
    // The builder it was given, typed loosely
    $loose = Library::loose();                       '@phan-debug-var $loose';
    $recent = Video::recent();                       '@phan-debug-var $recent';
    // A builder class whose model is not known: unknown
    $unbound = Library::unbound();                   '@phan-debug-var $unbound';
    // A model whose builder does not bind TModel: the builder class, and what Phan infers on it
    $page_builder = Page::where('a', 1);             '@phan-debug-var $page_builder';
    $page = Page::where('a', 1)->first();            '@phan-debug-var $page';
}
