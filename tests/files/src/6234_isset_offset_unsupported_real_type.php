<?php

// isset($s['x']) is always false for a string: the type of $s must not become non-empty-array|object|string after the branch.
function test6234String(string $s): int {
    if (isset($s['x'])) {
        echo "never\n";
    }
    '@phan-debug-var $s';
    echo $s['x']; // still a string: reported
    return strlen($s);
}

function test6234Int(int $i): int {
    if (isset($i[0])) {
        echo "never\n";
    }
    '@phan-debug-var $i';
    return abs($i);
}

function test6234NullableString(?string $s): ?string {
    if (isset($s['x'])) {
        echo "never\n";
    }
    '@phan-debug-var $s';
    return $s;
}

// Unchanged: an integer offset of a string can be set.
function test6234StringIntOffset(string $s): void {
    if (isset($s[0])) {
        '@phan-debug-var $s';
    }
}

// Unchanged: without a real type, the value is assumed to be an array or an object in the branch.
/** @param string $s */
function test6234PhpdocString($s): void {
    if (isset($s['x'])) {
        '@phan-debug-var $s';
    }
}

// Unchanged: the array is kept and the string is removed.
function test6234ArrayOrString(array|string $v): void {
    if (isset($v['x'])) {
        '@phan-debug-var $v';
    }
    '@phan-debug-var $v';
}

// Unchanged: a variable that is only falsey before a loop may be assigned an array later in the loop.
/** @param list<string> $lines */
function test6234LoopCarried(array $lines): void {
    $block = null;
    foreach ($lines as $line) {
        if (isset($block['type'])) {
            echo 'type ' . $block['type'], "\n";
        }
        $block = ['type' => $line];
    }
}

// Unchanged in a loop, also for a value that can be truthy: the loop body is analyzed with the type from before the loop.
/** @param list<string> $lines */
function test6234LoopCarriedString(array $lines, string $block): void {
    foreach ($lines as $line) {
        if (isset($block['type'])) {
            echo 'type ' . $block['type'], "\n";
        }
        $block = ['type' => $line];
    }
}

/** @param list<string> $lines */
function test6234LoopCarriedInt(array $lines): void {
    $block = 1;
    foreach ($lines as $line) {
        if (isset($block['type'])) {
            echo 'type ' . $block['type'], "\n";
        }
        $block = ['type' => $line];
    }
}

// Unchanged: PHP accepts these as string offsets (isset() can be true), although they are not canonical integers.
function test6234IntegerLikeOffsets(string $s, string $t): void {
    if (isset($s['01'])) {
        echo $s['01'], "\n";
    }
    if (isset($t['00'])) {
        echo $t['00'], "\n";
    }
}
