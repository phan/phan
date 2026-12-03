<?php

namespace NS6176;

use Closure;
use RuntimeException;

// PHP 8.1 rejects every arrow function with the return type never at compile time
// ("A never-returning function must not return"), so these are reported with minimum_target_php_version 8.1.
// (tests/php82_files/src/6176_never_arrow_function.php tests minimum_target_php_version 8.2)
class A6176 {
    public function fail(string $m): never {
        throw new RuntimeException($m);
    }

    public function closure(): Closure {
        return fn (): never => $this->fail('method');
    }
}

$f = fn (): never => throw new RuntimeException('throw');
