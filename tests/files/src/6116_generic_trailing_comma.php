<?php
/**
 * @param array<string, array<array-key, string,>> $c
 * @param list<int,> $l
 * @param array<int, 'a,>'|'b'> $lit
 * @return array<string, int ,>
 */
function trailing_comma_6116(array $c, array $l, array $lit): array {
    '@phan-debug-var $c';
    '@phan-debug-var $l';
    '@phan-debug-var $lit';
    echo intdiv($c['x'][0], 2);  // should warn
    echo strlen($l[0]);  // should warn
    return ['a' => 'b'];  // should warn
}
/**
 * @param array<string , int> $spaced
 */
function spaced_6116(array $spaced): void {
    '@phan-debug-var $spaced';
}
/**
 * A literal string with `<` and `,>` before the type arguments is kept as written.
 * @param 'a<b,>c'|list<int,> $literal
 */
function literal_6116($literal): void {
    '@phan-debug-var $literal';
}
