<?php

namespace NS346;

abstract class WithCtor {
    /** @param callable|array<string,callable> $cb */
    public function __construct(public $cb) {}
    abstract public function run(): void;
}

abstract class NoCtor {
    abstract public function run(): void;
}

/**
 * @param class-string<WithCtor> $c
 * @param class-string<NoCtor> $d
 */
function make(string $c, string $d): void {
    // The constructor that runs is a subclass's: the closures are used, not unreferenced.
    (new $c(static fn() => 42))->run();
    (new $c(['k' => static function (): int { return 43; }]))->run();
    (new $d(static fn() => 44))->run();
}

class ImplWithCtor extends WithCtor {
    public function run(): void {
        echo \is_callable($this->cb) ? 'callable' : 'array';
    }
}

class ImplNoCtor extends NoCtor {
    public function __construct(private \Closure $cb) {}
    public function run(): void {
        echo ($this->cb)();
    }
}
make(ImplWithCtor::class, ImplNoCtor::class);
