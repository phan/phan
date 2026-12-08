<?php
namespace NS349;

interface StreamIface { public function __toString(): string; }

class Stream349 implements StreamIface {
    public function __toString(): string { return ''; }
}

function makeStream(): StreamIface {
    return new Stream349();
}

function castInterface(StreamIface $body): string {
    try {
        return (string) $body;
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

function castUntyped($value): string {
    try {
        return (string) $value;
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

// Not reported: the type of a variable at the cast is not known after the try statement.
function castInt(int $value): string {
    try {
        return (string) $value;
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

// Reported: the operand has no variables and cannot be an object.
function castConstant(): string {
    try {
        return (string) \PHP_INT_SIZE;
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

function castCallReturningObject(): string {
    try {
        return (string) makeStream();
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

function castIssetGuarded(bool $b, string $s): void {
    if ($b) {
        $value = $s;
    }
    try {
        if (isset($value)) {
            echo (string) $value;
        }
    } catch (\Exception $e) {
        echo $e->getMessage();
    }
}

/** @suppress PhanUnusedVariable */
function castThenFinallyNull(StreamIface $body): string {
    try {
        return (string) $body;
    } finally {
        $body = null;
    }
}

function use349(StreamIface $body): string {
    castIssetGuarded(true, 'x');
    return castInterface($body) . castUntyped(1) . castInt(1) . castConstant() . castCallReturningObject() . castThenFinallyNull($body);
}

class Holder349 {
    public static ?StreamIface $body = null;

    public static function castStaticPropThenFinallyNull(): string {
        try {
            return (string) self::$body;
        } finally {
            self::$body = null;
        }
    }
}
Holder349::$body = new Stream349();
echo Holder349::castStaticPropThenFinallyNull();
