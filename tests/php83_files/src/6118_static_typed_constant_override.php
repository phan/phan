<?php
abstract class Base6118 {
    public const ?string NAME = null;
    public const int|string ID = 1;
    protected function name(): string { return static::NAME; }  // should warn: ?string
    protected function id(): int|string { return static::ID; }
    protected function idInt(): int { return static::ID; }  // should warn
}
