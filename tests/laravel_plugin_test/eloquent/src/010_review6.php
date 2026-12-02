<?php

use App\Builders\TaggedBuilder;
use App\Models\Ledger;
use App\Models\User;

/**
 * Cases of the sixth review of the Eloquent support
 *
 * @template T
 * @param User|object $user_or_object
 * @param User|mixed $user_or_mixed
 * @param User|T $user_or_template
 * @param TaggedBuilder<User> $tagged
 * @suppress PhanTemplateTypeNotUsedInFunctionReturn
 */
function review6(User $user, $user_or_object, $user_or_mixed, $user_or_template, TaggedBuilder $tagged): void
{
    // A relation property may be null: the existence checks are not redundant (the cast after `?->` is, as for an (at)property: see 011)
    if (isset($user->profile)) {
        echo 'set';
    }
    $profile = $user->profile ?? null;
    if (empty($user->profile) || !$user->profile) {
        echo 'empty';
    }
    $public = (bool)$user->profile?->isPublic();     '@phan-debug-var $public';

    // A receiver with an alternative that is not a known class: not known for every alternative
    $where_object = $user_or_object->where('a', 1);  '@phan-debug-var $where_object';
    $posts_object = $user_or_object->posts;          '@phan-debug-var $posts_object';
    $where_mixed = $user_or_mixed->where('a', 1);    '@phan-debug-var $where_mixed';
    $posts_template = $user_or_template->posts;      '@phan-debug-var $posts_template';

    // A builder whose template type is not its model: the model is Post (no scope active() of User)
    $tag_scope = $tagged->active();                  '@phan-debug-var $tag_scope';
    $tag_first = $tagged->first();                   '@phan-debug-var $tag_first';

    // A model with another base query builder: its methods are not known; scopes and the Eloquent builder's methods are
    $count = Ledger::count();                        '@phan-debug-var $count';
    $where_in = Ledger::whereIn('a', [1]);           '@phan-debug-var $where_in';
    $open = Ledger::open();                          '@phan-debug-var $open';
    $where = Ledger::where('a', 1);                  '@phan-debug-var $where';
}
