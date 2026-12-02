<?php
// A function of the namespace with the name of a global function is not that function.
namespace NS6142 {
    function in_array($needle, $haystack): bool { return true; }
    function is_string($value): bool { return true; }

    function shadowed(string $e, int|string $v): void {
        if ($e === 'a') {
            $x = 1;
        }
        if (!in_array($e, ['a'])) {
            return;
        }
        echo $x;  // should warn: this in_array() is not the global function
        if (!is_string($v)) {
            return;
        }
        '@phan-debug-var $v';  // int|string: this is_string() is not the global function
    }
}

namespace NS6142b {
    use function NS6142\in_array;

    function imported(string $e): void {
        if ($e === 'a') {
            $x = 1;
        }
        if (!in_array($e, ['a'])) {
            return;
        }
        echo $x;  // should warn: in_array() is NS6142\in_array()
    }
}

namespace NS6142c {
    use function in_array as contains;

    function alias(string $e): void {
        if ($e === 'a') {
            $x = 1;
        }
        if (!contains($e, ['a'])) {
            return;
        }
        echo $x;  // the global in_array()
    }

    function fully_qualified(string $e): void {
        if ($e === 'a') {
            $x = 1;
        }
        if (!\in_array($e, ['a'])) {
            return;
        }
        echo $x;  // the global in_array()
    }

    function fallback(string $e): void {
        if ($e === 'a') {
            $x = 1;
        }
        if (!in_array($e, ['a'])) {
            return;
        }
        echo $x;  // the global in_array(): there is no NS6142c\in_array()
    }
}
