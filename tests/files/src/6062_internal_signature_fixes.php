<?php

namespace NS6062;

/** @param array<string, mixed> $parameters */
function callWithNamedArguments(\Closure $closure, array $parameters): mixed {
    return call_user_func_array($closure, $parameters);
}
function forwardWithNamedArguments(): mixed {
    return forward_static_call_array('strlen', ['string' => 'x']);
}
function newInstanceWithNamedArguments(\ReflectionClass $class): object {
    return $class->newInstanceArgs(['a' => 1]);
}
function assertions(int $x, ?object $o): void {
    assert(0);
    assert($x);
    assert($o);
}
/** @param int $i */
function takesInt($i): void {}
function intervalFromString(string $s): void {
    // DateInterval|false before PHP 8.4 (PHP 8.3 throws instead of returning false, but its signature still includes false)
    takesInt(\DateInterval::createFromDateString($s));
    takesInt(date_interval_create_from_date_string($s));
}

class SessionHandlerReturningInt implements \SessionHandlerInterface {
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return ''; }
    public function write(string $id, string $data): bool { return true; }
    public function destroy(string $id): bool { return true; }
    public function gc(int $max_lifetime): int|false { return 0; }
}
class SessionHandlerReturningIntOnly extends SessionHandlerReturningInt {
    public function gc(int $max_lifetime): int { return 1; }
}
class SessionHandlerReturningBool extends \SessionHandler {
    public function gc(int $max_lifetime): bool { return true; }  // allowed by the tentative return type
}
class SessionHandlerCallingParent extends \SessionHandler {
    public function gc(int $max_lifetime): int|false { return parent::gc($max_lifetime); }
}
