<?php

namespace NS6216;

enum Method: string { case GET = 'GET'; }

class Dep {}

// isset() and ?? on a typed property without a default are not redundant: it is uninitialized until assigned
class Req {
    protected Method $method;
    protected array $decoded;
    private int $count;
    private Dep $dep;
    public readonly string $name;
    protected static Dep $shared;
    // These have a default, or are always initialized by the constructor
    private int $withDefault = 0;
    private static string $staticWithDefault = '';

    public function __construct(private Dep $promoted) {}

    public function getMethod(): Method {
        if (! isset($this->method)) {
            throw new \LogicException('missing');
        }
        return $this->method;
    }

    public function json(): array {
        if (!isset($this->decoded)) {
            $this->decoded = [1];
        }
        return $this->decoded;
    }

    public function others(Req $other): void {
        if (isset($this->count)) { echo 1; }
        if (isset($this->dep)) { echo 2; }
        if (isset($this->name)) { echo 3; }
        if (isset(self::$shared)) { echo 4; }
        if (isset(static::$shared)) { echo 5; }
        if (isset($other->method)) { echo 6; }
        echo $this->count ?? 0;
        var_dump(self::$shared ?? null);
    }

    public function stillRedundant(Dep $local): void {
        if (isset($this->withDefault)) { echo 1; }
        if (isset(self::$staticWithDefault)) { echo 2; }
        if (isset($this->promoted)) { echo 3; }
        if (isset($local)) { echo 4; }
        $this->dep = new Dep();
        if (isset($this->dep)) { echo 5; }
        echo $this->withDefault ?? 0;
        self::$shared = new Dep();
        if (isset(self::$shared)) { echo 6; }
    }
}

enum Verb: string {
    case Get = 'GET';
}

class Holder {
    public int $value;
}

// Not reported: the nullsafe form of the same check.
function nullsafe6216(Holder $o): int {
    if (isset($o?->value)) {
        return 1;
    }
    return $o?->value ?? 42;
}

// Reported: the properties of an enum case and of an internal class are always initialized.
function alwaysInitialized6216(Verb $m, \ReflectionClass $r): string {
    if (isset($m->name)) {
        return $m->value ?? 'fallback';
    }
    return $r->name ?? 'x';
}
