<?php
// A polyfill of an internal function in `if (!function_exists('name'))` does not redefine it, also when its optional parameters differ.
if (!function_exists('json_encode')) {
    function json_encode($value) {
        return serialize($value);
    }
}
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle, bool $extra = false): bool {
        return $extra || strpos($haystack, $needle) !== false;
    }
}
// Calls are still checked against the internal function
echo json_encode([1], 0, 512), str_contains('a');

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
