<?php

namespace NS345;

use Closure;
use RuntimeException;

function fail(string $m): never {
    throw new RuntimeException($m);
}

function consume(int $x): int {
    return $x;
}

class Failer {
    public function failMethod(string $m): never {
        throw new RuntimeException($m);
    }

    public static function failStatic(string $m): never {
        throw new RuntimeException($m);
    }

    /** @return list<Closure> */
    public function closures(): array {
        return [
            // Not reported: the body of an arrow function is an implicit return.
            static fn () => fail('function'),
            fn () => $this->failMethod('method'),
            static fn () => self::failStatic('static'),
            static fn () => exit(1),
            // Still reported: the value is used.
            static fn () => consume(fail('argument')),
            static fn () => fail('operand') + 1,
            static function () {
                return fail('explicit return');
            },
        ];
    }
}

function test(): void {
    $x = fail('assign');
    echo $x;
}
