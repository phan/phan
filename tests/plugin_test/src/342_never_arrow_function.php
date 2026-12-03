<?php

namespace NS342;

use Closure;
use RuntimeException;

class NeverArrow {
    public function fail(string $m): never {
        throw new RuntimeException($m);
    }

    public function returnsInt(): int {
        return 42;
    }

    /** @return list<Closure> */
    public function closures(): array {
        return [
            fn (): never => $this->fail('method'),
            fn (): never => throw new RuntimeException('throw'),
            // Still reported: these return normally.
            fn (): never => 42,
            fn (): never => $this->returnsInt(),
        ];
    }
}
