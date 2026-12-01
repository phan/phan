<?php
abstract class Base6118 {
    public const ?string NAME = null;
    public const int|string ID = 1;
    protected function name(): string { return static::NAME; }  // should warn: ?string
    protected function id(): int|string { return static::ID; }
    protected function idInt(): int { return static::ID; }  // should warn
}

// A constant imported from a trait has no comment of its own: the (at)var type of the trait's constant is used.
trait Named6118 {
    /** @var ?string */
    const NAME = null;
}
class UsesNamed6118 {
    use Named6118;
    public function name(): ?string { return static::NAME; }
    public function wrong(): int { return static::NAME; }  // should warn
}
