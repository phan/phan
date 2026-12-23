<?php

// PHP 8.0 added the specifiers %h and %H, and '*' to read the width or precision from an int argument.
function test_printf_h(float $value, string $string): void {
    printf("%h\n", $value);
    printf("%.3H\n", $value);
    printf("%h\n", $string);  // should warn about the type
    printf("%s is 100% happy\n", $string);  // should warn, PHP 8.0+ throws an ArgumentCountError for "% h"
}

function test_printf_asterisk(float $value, int $width, int $precision, string $string): void {
    printf("%.*f\n", $precision, $value);
    printf("%*d\n", $width, 42);
    printf("%-*s|%'x*s|%0*d\n", $width, $string, $width, $string, $width, 42);
    printf("%*.*f\n", $width, $precision, $value);
    printf("%*.*f %s\n", $width, $precision, $value, $string);
    printf('%1$*2$.*3$f', $value, $width, $precision);
    printf('%2$*1$d and %3$s', $width, 42, $string);
    printf('%1$.*2$f (rounded to %2$d digits)', $value, $precision);
    printf(_("%*d\n"), $width, 42);
    fprintf(STDERR, "%.*g\n", -1, $value);
    vprintf("%.*f\n", [$precision, $value]);
}

function test_printf_asterisk_invalid(float $value, int $width, int $precision, string $string): void {
    printf("%*d\n", 42);  // should warn about the missing argument #2
    printf("%*.*f\n", $width, $value);  // should warn about the missing argument #3 and the precision
    printf("%.*f\n", $precision, $value, $string);  // should warn about the unused argument #3
    printf("%*d\n", $string, 42);  // should warn, the width must be an int
    printf("%.*f\n", $value, $precision);  // should warn, the precision must be an int
    printf('%1$s %2$*1$d', $string, 42);  // should warn, the width must be an int
    printf('%1$*2$d', $width);  // should warn about the missing argument #2
}

function test_sprintf_literal(): void {
    $formatted = sprintf('%*d|%.*s', 5, 42, 2, 'abc');
    '@phan-debug-var $formatted';
    $long = sprintf('%*d', 1000000000, 42);  // should not create the string
    '@phan-debug-var $long';
    $short = sprintf('%.*s', 1000000000, 'abc');  // the precision only cuts the string
    '@phan-debug-var $short';
    $char = sprintf('%*c|%1000000000c', 1000000000, 65, 66);  // the width is ignored for %c
    '@phan-debug-var $char';
}

function test_printf_asterisk_zero_padding_after_alignment(int $width, string $string): void {
    printf("%+0*d\n", $width, 42);
    printf("%-0*d %s\n", $width, 42, $string);
    printf('%2$+0*1$d', $width, 42);
    printf("%+0*d\n", $string, 42);  // should warn, the width must be an int
    $formatted = sprintf('%+0*d', 5, 42);
    '@phan-debug-var $formatted';
    $long = sprintf('%+0*d', 1000000000, 42);  // should not create the string
    '@phan-debug-var $long';
}

// PHP accepts the padding, alignment and sign specifiers in any order.
function test_printf_flag_order(int $width, string $string): void {
    printf("%+-*d|%-+5d|%+'x*d|%+ 5d\n", $width, 42, 42, $width, 42, 42);
    printf('%1$+0*2$d %1$0+*2$d', 42, $width);  // both are the same
    printf('%1$+05d %1$0+5d', 42);  // both are the same
    printf('%1$+0*2$d %1$+*2$d', 42, $width);  // should warn, only one is padded with 0
    printf("%s has a 50% - discount\n", $string);  // should warn, PHP parses "% - d" as a specifier
    $formatted = sprintf("%+'x-0*d|%'x+5d", 5, 42, 42);
    '@phan-debug-var $formatted';
    $long = sprintf('%+-*d', 1000000000, 42);  // should not create the string
    '@phan-debug-var $long';
    $long_literal = sprintf("%+'x1000000000d", 42);  // should not create the string
    '@phan-debug-var $long_literal';
    printf("%'\n5d|%'\n*d\n", 42, $width, 42);  // a newline is a valid padding character
    $long_newline = sprintf("%'\n1000000000d", 42);  // should not create the string
    '@phan-debug-var $long_newline';
    printf("%+0d|%00d|%-0d|%+0.2f\n", 42, 42, 42, 1.5);  // a width of 0, the same as no width
}
