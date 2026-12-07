<?php

class MockClient344 {
    protected static ?MockClient344 $globalMockClient = null;
    protected static ?self $selfClient = null;
    protected ?MockClient344 $client = null;
    protected ?self $client2 = null;

    public function __construct(array $data = []) {
        echo count($data);
    }

    // `static` in MockClient344 is always a MockClient344: none of these are reported.
    public static function global(array $mockData = []): static {
        return static::$globalMockClient ??= new static($mockData);
    }

    public static function viaSelf(): static {
        return self::$selfClient ??= new static();
    }

    public static function ternary(bool $cond): void {
        static::$globalMockClient = $cond ? new static() : null;
    }

    public function instance(): static {
        $this->client ??= new static();
        $this->client2 ??= new static();
        return $this;
    }

    // Still reported: stdClass is not a MockClient344.
    public static function badStatic(): void {
        static::$globalMockClient ??= new stdClass();
    }

    public function badInstance(): void {
        $this->client ??= new stdClass();
    }
}

class Unrelated344 {
}

class Other344 {
    public ?Unrelated344 $u = null;
    public static ?Unrelated344 $su = null;

    // Still reported: `static` in Other344 is not an Unrelated344.
    public function f(bool $c): void {
        $this->u = $c ? new static() : null;
        static::$su = $c ? new static() : new Unrelated344();
    }
}

MockClient344::global([1]);
MockClient344::viaSelf();
MockClient344::ternary(true);
(new MockClient344())->instance();
MockClient344::badStatic();
(new MockClient344())->badInstance();
(new Other344())->f(true);

class NonNullable344 {
    private static self $instance;

    // Reported as possibly null, not as `static is incompatible`.
    public static function set(bool $c): self {
        $v = $c ? new static() : null;
        self::$instance = $v;
        return self::$instance;
    }
}
NonNullable344::set(true);
