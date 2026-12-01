<?php
abstract class Base6117 {
    public const NAME = null;
    /** @var ?string */
    public const DOC = null;
    public const ENABLED = false;
    public const MAP = ['a' => 1];
    public const MODEL = Base6117::class;
    final public const FIN = null;
    protected function name(): string { return static::NAME; }
    protected function enabled(): bool { return static::ENABLED; }
    protected function map(): int { return static::MAP['b']; }
    protected function doc(): int { return static::DOC; }  // should warn: ?string
    protected function fin(): string { return static::FIN; }  // should warn: final constant
    protected function selfName(): string { return self::NAME; }  // should warn: self::
    protected function model(): void { $m = static::MODEL; $m::missing(); }  // should warn
}
final class Child6117 extends Base6117 {
    public const NAME = 'child';
    public const ENABLED = true;
    public function get(): string { return $this->name() . static::NAME; }
    public function finalClass(): int { return static::NAME; }  // should warn: final class
}
