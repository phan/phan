<?php

namespace NS6077;

// Array shape syntax of PHPStan and Psalm
/**
 * @param array{files ?: list<string>, name : string} $spaced
 * @param array{
 *     // The name of the user
 *     name: string, // required
 *     age?: int, // optional
 *     url?: 'http://example.com', // a literal with `//` in it
 * } $commented
 * @param list{int, string} $list_shape
 * @param non-empty-array{id: int} $non_empty_shape
 * @param non-empty-list{int} $non_empty_list_shape
 * @param array{0: int, 1?: string} $numeric_keys
 * @param array{a: int, b: string,} $trailing_comma
 * @param array{'a b': int, "c-d"?: string} $quoted_keys
 * @param array{a: int, ...} $unsealed
 * @param array{a: int, ...<string, mixed>} $unsealed_typed
 * @param array{
 *     outer: array{
 *         inner: int,
 *         list: list<string>,
 *     },
 *     other?: string,
 * } $nested
 */
function shapes($spaced, $commented, $list_shape, $non_empty_shape, $non_empty_list_shape, $numeric_keys, $trailing_comma, $quoted_keys, $unsealed, $unsealed_typed, $nested): void {
    '@phan-debug-var $spaced, $commented, $list_shape, $non_empty_shape, $non_empty_list_shape, $numeric_keys';
    '@phan-debug-var $trailing_comma, $quoted_keys, $unsealed, $unsealed_typed, $nested';
}

/** @param array{files ?: list<string>} $options */
function upload(array $options): void {}

/**
 * @param array{
 *     name: string, // the name
 *     age?: int,
 * } $person
 */
function person(array $person): void {}

/** @param list{int, string} $pair */
function pair(array $pair): void {}

function test(): void {
    upload([]);
    upload(['files' => ['a.txt']]);
    upload(['files' => 'a.txt']);  // reported
    person(['name' => 'x']);
    person(['name' => 'x', 'age' => 'old']);  // reported
    pair([1, 'a']);
    pair(['a', 1]);  // reported
}

/**
 * An `@` in a comment in an array shape does not start an annotation, and `//` in a literal or a URL is not a comment.
 * (PHPStan has comments with `//` only: `#` is not one)
 * @param array{
 *     id: int, // @see Shapes
 *     url: 'http://example.com', // a URL in a literal
 *     'a//b'?: string,
 *     name: string // @deprecated use title
 * } $with_at See https://example.com/@user for more
 * @param array{
 *     # not a comment
 *     id: int,
 * } $hash_comment
 */
function atInComments(array $with_at, array $hash_comment): void {
    '@phan-debug-var $with_at, $hash_comment';
}

/**
 * Where a comment starts: `//` at the start of the line content or after whitespace or a bracket, comma, `|` or `&`.
 * `a//b` is a key, and `int// x` is not a comment.
 * @param array{ // the fields
 *     a//b: string,
 *     c: int // the count
 * } $key_with_slashes
 * @param array{
 *     id: int// @see Shapes
 *     ,name: string
 * } $no_space
 * @param array{'k ?: v': int, 'w' ?: string} $quoted_question
 * @param '__benevolent<int>'|int $quoted_benevolent
 * @param 'a ?: b'|'c' $literal_question
 */
function commentStart(array $key_with_slashes, array $no_space, array $quoted_question, int|string $quoted_benevolent, string $literal_question): void {
    '@phan-debug-var $key_with_slashes, $no_space, $quoted_question, $quoted_benevolent, $literal_question';
}
