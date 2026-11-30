<?php

namespace NS6060;

class Format {
    public $prop = 1;
    public static $static_prop = 2;
    public function getConfig(): int { return 1; }
    public static function make(): int { return 1; }
}

function service(string $name): ?object { return $name ? new Format() : null; }

// `?object` and `?mixed` may be objects: like `?Format` and `object|null`, they are not reported as non-class types
// (strict_method_checking warns about the null part).
function realNullableObject(?object $o): int { return $o->getConfig(); }
function realObjectOrNull(object|null $o): int { return $o->getConfig(); }
/** @param ?object $o */
function phpdocNullableObject($o): int { return $o->getConfig(); }
/** @param object|null $o */
function phpdocObjectOrNull($o): int { return $o->getConfig(); }
/** @param ?mixed $o */
function phpdocNullableMixed($o): int { return $o->getConfig(); }
function nullableClass(?Format $o): int { return $o->getConfig(); }
function returnedNullableObject(): int { return service('format')->getConfig(); }
function nullsafe(?object $o): ?int { return $o?->getConfig(); }
function staticStyle(?object $o): int { return $o::make(); }
function property(?object $o): int { return $o->prop; }
function staticProperty(?object $o): int { return $o::$static_prop; }
function nullsafeProperty(?object $o): ?int { return $o?->prop; }
function instanceofNarrowed(?object $o): int {
    if ($o instanceof Format) {
        return $o->getConfig();
    }
    return $o->getConfig();
}

// These are still reported
function nullableInt(?int $o): int { return $o->getConfig(); }
function nullableString(?string $o): int { return $o->getConfig(); }
function intOrNull(int|null $o): int { return $o->getConfig(); }
function onlyNull(): int { $o = null; return $o->getConfig(); }
function nullableIntProperty(?int $o): int { return $o->prop; }
function nullableIntStatic(?int $o): int { return $o::make(); }
