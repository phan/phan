<?php

use App\Models\Profile;
use App\Models\User;

/**
 * Cases of the seventh review: the type of a relation property is not a real type (that of Model::__get(), none),
 * so null checks on it are not redundant
 */
function review7(User $user, ?User $maybe, ?Profile $default): void
{
    $profile = $user->profile;                       '@phan-debug-var $profile';
    // Reported, as on v6 for a relation declared with (at)property Profile $profile: the type of the receiver is not nullable
    $public = (bool)$user->profile?->isPublic();
    $public2 = (bool)$maybe?->profile?->isPublic();
    if (isset($user->profile)) {
        echo 'set';
    }
    $either = $user->profile ?? $default;
    if (empty($user->profile)) {
        echo 'empty';
    }
    if ($user->profile) {
        echo 'truthy';
    }
    if ($user->profile !== null) {
        echo 'not null';
    }
    if ($user->profile instanceof Profile) {
        echo 'instance';
    }
    $name = $user->profile?->name;
    // Forwarded calls keep their types (`?User` from the framework's declaration)
    if (User::first()) {
        echo 'first';
    }
    $found = User::find(1) ?? $default;
    var_dump($public, $public2, $either, $name, $found);
}
