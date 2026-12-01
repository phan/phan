<?php
// An untyped parameter with the default null accepts null, whatever its (at)param annotation says.
interface Loader6104 { public function supports(mixed $resource, ?string $type = null): bool; }
final class L6104 implements Loader6104 {
    /**
     * @param mixed $resource
     * @param string $type
     */
    public function supports($resource, $type = null): bool { return $type === null; }
}
function f6104(?string $t): bool { return (new L6104())->supports('x', $t); }

/** @param string $x */
function g6104($x = null): string { return (string)$x; }
/** @param string $x */
function h6104($x = 'a'): string { return $x; }
/** @param string $x */
function i6104($x): string { return $x; }
function j6104(string $x = 'a'): string { return $x; }
function test6104(?string $t): void {
    g6104($t);
    g6104(null);
    h6104($t);  // still reported
    i6104($t);  // still reported
    j6104($t);  // still reported
}
// The body is analyzed with the documented type, as before.
/** @param array $data */
function k6104($data = null): bool { return array_key_exists('a', $data) && isset($data['b']); }
function l6104(?array $a): bool { return k6104($a); }
