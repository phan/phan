<?php
namespace NS349;

interface StreamIface { public function __toString(): string; }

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

function castInt(int $value): string {
    try {
        return (string) $value;
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

function use349(StreamIface $body): string {
    return castInterface($body) . castInt(1);
}
