<?php

use App\Models\Catalog;
use App\Models\Gadget;

/**
 * Cases of the second review of the Eloquent support
 */
function review2(Gadget $gadget): void
{
    // A scope that returns a builder of another model: that builder
    $posts = Catalog::posts()->first();              '@phan-debug-var $posts';
    $switched = Catalog::switched()->first();        '@phan-debug-var $switched';
    // A builder of the same model, or of an unspecified model, or null: the builder of the scope's model
    $same = Catalog::same()->first();                '@phan-debug-var $same';
    $plain = Catalog::plain()->first();              '@phan-debug-var $plain';
    $maybe_posts = Catalog::maybePosts();            '@phan-debug-var $maybe_posts';

    // A reference parameter of a scope takes a literal, and does not change the variable
    Catalog::tagged('literal');
    $tag = 'mine';
    Catalog::query()->tagged($tag);                  '@phan-debug-var $tag';

    // A get-only accessor is not a mutator: still reported
    $gadget->get_only = ['x'];
    $gadget->make_get = ['x'];
    $gadget->cached_get = ['x'];
    // A mutator (or an accessor whose body cannot be read): not reported
    $gadget->make_set = ['x'];
    $gadget->set_only = ['x'];
    $gadget->positional = ['x'];
    $gadget->cached_set = ['x'];
    $gadget->unreadable = ['x'];

    // A relation followed by calls that return another relation: unknown; by calls that return the relation: the relation's result
    $author = $gadget->author;                       '@phan-debug-var $author';
    $post = $gadget->post;                           '@phan-debug-var $post';
}
