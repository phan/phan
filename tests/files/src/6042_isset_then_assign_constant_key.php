<?php
namespace NS6042;

class Ctx6042 { const NAME = 'context'; }
const KEY6042 = 'key';

/** @param array<string, mixed> $options */
function saveObj6042(array $options = []): mixed {
    if (!isset($options[Ctx6042::NAME])) {
        $options[Ctx6042::NAME] = new Ctx6042();
    }
    return $options[Ctx6042::NAME];
}

/** @param array<string, mixed> $options */
function globalConst6042(array $options): mixed {
    if (!isset($options[KEY6042])) {
        $options[KEY6042] = 1;
    }
    $k = 'other';
    if (!isset($options[$k])) {
        $options[$k] = 2;
    }
    return [$options[KEY6042], $options[$k]];
}

// Still warns: no array in the union could have the key
/** @param array{a:int} $o */
function shapeOnly6042(array $o, bool $c): mixed {
    if ($c) {
        $o[Ctx6042::NAME] = 1;
    }
    return $o[Ctx6042::NAME];
}

// Still warns: array<int,mixed> cannot have a string key
/** @param array<int, mixed> $o */
function intKeys6042(array $o, bool $c): mixed {
    if ($c) {
        $o[Ctx6042::NAME] = 1;
    }
    return $o[Ctx6042::NAME];
}

// Still warns: `namespace\false` is not the built-in false (which would be the int key 0 that list<int> can have)
/** @param array{0?:int}|list<int> $o */
function namespacedFalseKey6042(array $o): mixed {
    return [$o[namespace\false], $o[\false]];
}
