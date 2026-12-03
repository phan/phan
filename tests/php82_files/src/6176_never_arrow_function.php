<?php

// @phan-file-suppress PhanUnreferencedClass, PhanUnreferencedPublicMethod, PhanUnreferencedClosure, PhanUnreferencedFunction, PhanPluginUnknownClosureReturnType, PhanUseReturnValueOfNever

namespace NS6176;

use Closure;
use RuntimeException;

function fail6176(string $m): never {
    throw new RuntimeException($m);
}

class A6176 {
    public function fail(string $m): never {
        throw new RuntimeException($m);
    }

    public static function staticFail(string $m): never {
        throw new RuntimeException($m);
    }

    public function returnsInt(): int {
        return 42;
    }

    /** @return list<Closure> */
    public function closures(): array {
        return [
            fn (): never => $this->fail('method'),
            fn (): never => self::staticFail('static'),
            fn (): never => fail6176('function'),
            fn (): never => throw new RuntimeException('throw'),
            fn (): never => exit(1),
            fn (): never => die('die'),
            fn () => fn (): never => $this->fail('nested'),
            // Still reported: these return normally, which is a TypeError at run time.
            fn (): never => 42,
            fn (int $x): never => $x,
            fn (): never => $this->returnsInt(),
            fn (): never => strlen('x'),
        ];
    }
}

function explicitReturn(): Closure {
    return function (): never {
        return;
    };
}
