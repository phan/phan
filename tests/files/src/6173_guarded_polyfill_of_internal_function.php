<?php
// A polyfill of an internal function in `if (!function_exists('name'))` does not redefine it, also when it leaves out optional parameters.
if (!function_exists('json_encode')) {
    function json_encode($value) {
        return serialize($value);
    }
}
if (!function_exists('bin2hex')) {
    function bin2hex(string $string): string {
        return $string;
    }
}
// Calls are still checked against the internal function
echo json_encode([1], 0, 512), bin2hex();

// A polyfill with more parameters than the internal function is reported: the call below would otherwise be accepted
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle, bool $extra = false): bool {
        return $extra || strpos($haystack, $needle) !== false;
    }
}
var_dump(str_contains('a', 'b', true));

// A variadic polyfill has to take the same number of parameters
if (!function_exists('array_merge')) {
    function array_merge(array ...$arrays): array {
        return $arrays[0] ?? [];
    }
}
if (!function_exists('strrev')) {
    function strrev(string $string, ...$args): string {
        return $string . implode('', $args);
    }
}
var_dump(strrev('a', '1', '2'));

// Not guarded by its own name
if (!function_exists('json_encode')) {
    function json_decode($value) {
        return unserialize($value);
    }
}
// Not guarded
function strlen($value) {
    return 0;
}
