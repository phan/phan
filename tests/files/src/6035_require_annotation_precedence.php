<?php

// An interface that inherits both a real method and the copy made for `@phpstan-require-extends` of another interface
// keeps the real method, whichever parent interface is listed first.

class Base6035 {
    public function accept(int $x): void {}
}

interface Accepts6035 {
    public function accept(mixed $x): void;
}

/** @phpstan-require-extends Base6035 */
interface NeedsBase6035 {}

interface AcceptsFirst6035 extends Accepts6035, NeedsBase6035 {}
interface NeedsBaseFirst6035 extends NeedsBase6035, Accepts6035 {}

function accepts6035(AcceptsFirst6035 $a, NeedsBaseFirst6035 $b): void {
    $a->accept('s');
    $b->accept('s');
}

// The required class and the other parent interface share the defining method:
// a class implementing the child interface must still implement it.
interface HasRun6035 {
    public function run(): void;
}

abstract class RunBase6035 implements HasRun6035 {}

/** @phpstan-require-extends RunBase6035 */
interface NeedsRunBase6035 {}

interface RunFirst6035 extends HasRun6035, NeedsRunBase6035 {}
interface RunBaseFirst6035 extends NeedsRunBase6035, HasRun6035 {}

class MissingRun6035 extends RunBase6035 implements RunFirst6035 {}
class MissingRunReversed6035 extends RunBase6035 implements RunBaseFirst6035 {}

// Also reported when the required class is not extended
class NotRunBase6035 implements RunFirst6035 {}
class NotRunBaseReversed6035 implements RunBaseFirst6035 {}

class Runs6035 extends RunBase6035 implements RunBaseFirst6035 {
    public function run(): void {}
}
