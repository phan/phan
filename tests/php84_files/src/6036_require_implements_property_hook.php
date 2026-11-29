<?php

// An interface that inherits both a real property with a hook and the copy made for `@phpstan-require-implements`
// of another interface keeps the real property, whichever parent interface is listed first.

interface HasId6036 {
    public int $id { get; }
}

/** @phpstan-require-implements HasId6036 */
interface NeedsId6036 {}

interface NeedsIdFirst6036 extends NeedsId6036, HasId6036 {}
interface HasIdFirst6036 extends HasId6036, NeedsId6036 {}

class MissingId6036 implements NeedsIdFirst6036 {}
class MissingIdReversed6036 implements HasIdFirst6036 {}

class HasIdImpl6036 implements NeedsIdFirst6036 {
    public int $id = 1;
}

function readId6036(NeedsIdFirst6036 $a, HasIdFirst6036 $b): int {
    return $a->id + $b->id;
}
