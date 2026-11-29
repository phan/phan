<?php
// The test config targets PHP 8.1 only (minimum_target_php_version and target_php_version are 8.1),
// so PHP_VERSION_ID is between 80100 and 80199.

namespace NS6025;

function each_spelling(array $a): void {
    if (PHP_VERSION_ID < 80000) { each($a); }
    if (\PHP_VERSION_ID < 80000) { each($a); }
    if (80000 > PHP_VERSION_ID) { each($a); }
    if (PHP_VERSION_ID <= 79999) { each($a); }
    if (\PHP_VERSION_ID < 80100) { strftime('%Y'); }
    if (PHP_VERSION_ID === 70400) { each($a); }
    if (PHP_MAJOR_VERSION < 8) { each($a); }
    if (\PHP_MAJOR_VERSION == 7) { each($a); }
    if (PHP_MAJOR_VERSION !== 8) { each($a); }
    if (PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION < 1) { each($a); }
    if (version_compare(PHP_VERSION, '8.0', '<')) { each($a); }
    if (\version_compare(\PHP_VERSION, '8.0.0', 'lt')) { each($a); }
    if (version_compare(PHP_VERSION, '8.0') < 0) { each($a); }
    if (version_compare(PHP_VERSION, '8') === -1) { each($a); }
    if (version_compare('8.0.5', PHP_VERSION, '>')) { each($a); }
    if (0 > version_compare(PHP_VERSION, '7.4.0')) { each($a); }
}

function dead_if_with_live_else(array $a): void {
    if (PHP_VERSION_ID < 80000) {
        $value = each($a);
    } elseif (PHP_VERSION_ID < 80150) {
        // Live: PHP 8.1.0 to 8.1.49
        $value = undefined_function_6025();
    } else {
        $value = create_function('', '');
    }
    echo \count($value);
}

function always_true_with_dead_else(array $a): int {
    if (PHP_VERSION_ID >= 80000) {
        $result = \strlen($a);
    } elseif (\strlen($a)) {
        $result = each($a);
    } else {
        $result = create_function('', '');
    }
    return $result;
}

function live_guard(): void {
    if (PHP_VERSION_ID < 80150) {
        each([]);
    }
    if (version_compare(PHP_VERSION, '8.1.20', '>=')) {
        create_function('', '');
    }
}

function and_or_ternary(array $a): void {
    $x = PHP_VERSION_ID < 80000 && each($a);
    $y = PHP_VERSION_ID >= 80000 || each($a);
    if (PHP_VERSION_ID < 80000 && \is_array(each($a))) {
        create_function('', '');
    }
    $z = PHP_VERSION_ID < 80000 ? each($a) : \strlen($a);
    $w = PHP_VERSION_ID >= 80000 ? \strlen($a) : each($a);
    var_dump($x, $y, $z, $w);
}

function nested(array $a): void {
    if (PHP_VERSION_ID < 80000) {
        if (\count($a) > 1) {
            each($a);
            $f = function () use ($a) {
                return each($a);
            };
            $f();
        }
        while (each($a)) {
        }
    }
}

function takes_int(int $i): int {
    return $i;
}

function ternary_argument_and_return(array $a): int {
    takes_int(PHP_VERSION_ID < 80000 ? each($a) : 1);
    takes_int(PHP_VERSION_ID >= 80000 ? 'live' : each($a));
    return PHP_VERSION_ID < 80000 ? each($a) : \count($a);
}

function same_condition(\DOMDocument $d): void {
    if (\PHP_VERSION_ID < 80000) {
        $orig = libxml_disable_entity_loader(true);
    }
    $d->loadXML('<a/>');
    if (\PHP_VERSION_ID < 80000) {
        libxml_disable_entity_loader($orig);
    }
}

const NOT_A_VERSION = 5;

function not_a_version_guard(array $a): void {
    if (NOT_A_VERSION < 3) {
        each($a);
    }
    if (\E_ALL < 80000) {
        create_function('', '');
    }
}

function minor_version_and_other_forms(array $a, bool $flag): void {
    // The test config targets 8.1 only: PHP_MINOR_VERSION is 1.
    if (PHP_MINOR_VERSION === 1) {
        undefined_function_6025_minor();
    }
    if (PHP_MINOR_VERSION !== 1) {
        each($a);
    }
    if (PHP_VERSION_ID < 9223372036854775807) {
        undefined_function_6025_large();
    }
    if (-1 === version_compare(PHP_VERSION, '8')) {
        each($a);
    }
    if (PHP_VERSION_ID < 80000 and each($a)) {
        create_function('', '');
    }
    $x = (PHP_VERSION_ID >= 80000 or each($a));
    takes_int($flag ? (PHP_VERSION_ID < 80000 ? $missing6025 : 1) : 2);
    var_dump($x);
}

namespace NS6025\LocalConstant;

const PHP_VERSION_ID = 70400;

function local_constant(): void {
    if (PHP_VERSION_ID < 80000) {
        undefined_function_6025_local_constant();
    }
}

namespace NS6025\RelativeName;

function relative_name(): void {
    if (namespace\PHP_VERSION_ID < 80000) {
        undefined_function_6025_relative_constant();
    }
    if (namespace\version_compare(PHP_VERSION, '8.0', '<')) {
        undefined_function_6025_relative_function();
    }
}

namespace NS6025\Imported;

use const NS6025\LocalConstant\PHP_VERSION_ID;

function imported_constant(): void {
    if (PHP_VERSION_ID < 80000) {
        undefined_function_6025_imported_constant();
    }
}

namespace NS6025\LocalFunction;

function version_compare(string $a, string $b, string $operator = ''): bool {
    return $a !== $b || $operator !== '';
}

function local_function(): void {
    if (version_compare(PHP_VERSION, '8.0', '<')) {
        undefined_function_6025_local_function();
    }
    if (\version_compare(\PHP_VERSION, '8.0', '<')) {
        undefined_function_6025_global_function_hidden();
    }
}

namespace NS6025\Round2;

function takes_string_6025($x): void {
    strlen($x);
}

function analyzed_with_hidden_issues_first(): void {
    // A call in code that cannot run is analyzed with its issues hidden;
    // the same call in live code is still analyzed and reported.
    if (PHP_VERSION_ID < 80000) {
        takes_string_6025([]);
    }
    takes_string_6025([]);
}

function conditions_with_dead_operands(array $a, bool $flag): void {
    if (PHP_VERSION_ID >= 80000 || each($a)) {
        echo 1;
    }
    $v = (PHP_VERSION_ID >= 80000 || each($a)) ? 1 : 2;
    $w = (PHP_VERSION_ID < 80000 && each($a)) ? 1 : 2;
    echo $v, $w;
    if (PHP_VERSION_ID < 80000) {
        while ($flag) {
            echo '.';
        }
    }
    while ($flag) {
        echo '.';
    }
}

namespace NS6025\Round3;

function dead_self_call_6025($x): bool {
    return PHP_VERSION_ID < 80000 ? dead_self_call_6025($x) : false;
}

function dead_self_call_else_6025($x): bool {
    return PHP_VERSION_ID >= 80000 ? false : dead_self_call_else_6025($x);
}

function prerelease_of_minimum_version(array $a): void {
    // PHP 8.1.0RC1 is below '8.1.0', so this is live for the 8.1 target
    if (version_compare(PHP_VERSION, '8.1.0', '<')) {
        undefined_function_6025_prerelease();
    }
    // and this is dead: every 8.1 version, prereleases included, is above '8.1'
    if (version_compare(PHP_VERSION, '8.1', '<')) {
        each($a);
    }
}

namespace NS6025\Round4;

function callback_live_dead_live(): void {
    $c = function ($x) {
        return strlen($x);
    };
    $first = array_map($c, ['a']);
    if (PHP_VERSION_ID < 80000) {
        // Not analyzed with these argument types: this cannot run on any targeted PHP version
        $dead = array_map($c, [[1]]);
        echo \count($dead);
    }
    // Still analyzed with array arguments, and reported
    $last = array_map($c, [[2]]);
    echo \count($first), \count($last);
}
