<?php

use App\Models\Server;
use App\Models\User;

function take_team(\App\Models\Team $team): void
{
}

/**
 * Relation properties
 */
function relations(User $user, Server $server, ?User $maybe_user): void
{
    $posts = $user->posts;                           '@phan-debug-var $posts';
    $profile = $user->profile;                       '@phan-debug-var $profile';
    $team = $user->team;                             '@phan-debug-var $team';
    $roles = $user->roles;                           '@phan-debug-var $roles';
    // A relation to a single model: the model, without null (whether there can be no related row depends on the schema)
    take_team($user->team);
    // A polymorphic relation: the related model is declared as Model, so the plugin gives no type (unless (at)property declares it)
    $imageable = $user->imageable;                   '@phan-debug-var $imageable';
    $owner = $user->owner;                           '@phan-debug-var $owner';
    $nullsafe = $maybe_user?->profile;               '@phan-debug-var $nullsafe';
    // Not known: a related class that is not a literal, a get mutator, a declared (at)property, not a relation
    $latest_thing = $user->latestThing;              '@phan-debug-var $latest_thing';
    $avatar = $user->avatar;                         '@phan-debug-var $avatar';
    $name = $user->name;                             '@phan-debug-var $name';
    $nothing = $user->nothing;                       '@phan-debug-var $nothing';
    // A model whose __get() is not that of the framework
    $server_team = $server->team;                    '@phan-debug-var $server_team';
    // Writes are not checked
    $user->posts = null;

    // Still reported
    $user->posts->first()?->save('extra');
}
