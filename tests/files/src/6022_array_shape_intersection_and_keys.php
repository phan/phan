<?php

namespace NS6022;

// An intersection of array shapes is one shape with the fields of both
class Share
{
    /** @return array{id: string}&array{name: string, types?: list<string>} */
    public function info(): array
    {
        return ['id' => '', 'name' => ''];
    }
}

function shapes(Share $s): void
{
    $info = $s->info();
    '@phan-debug-var $info';
    if (isset($info['types'])) {
        echo $info['name'];
    }
    echo intdiv($info['id'], 2);  // string, not int
    echo $info['nope'];  // still an invalid offset
}

/** @param array{a: int}&\ArrayAccess $x */
function shapeAndClass($x): void
{
    '@phan-debug-var $x';
}

// `{` and `}` in a quoted key of an array shape
/** @return array{'{DAV:}displayname': string, uri: string, "{x}y"?: int} */
function props(): array
{
    return ['{DAV:}displayname' => 'a', 'uri' => 'b'];
}

/**
 * @return array{
 *   '{DAV:}displayname': string,
 *   '{http://owncloud.org/ns}id': int,
 * }
 */
function props2(): array
{
    return ['{DAV:}displayname' => 'a', '{http://owncloud.org/ns}id' => 1];
}

function keys(): void
{
    $p = props();
    '@phan-debug-var $p';
    echo intdiv($p['{DAV:}displayname'], 2);  // string, not int
    echo $p['nope'];
    $q = props2();
    '@phan-debug-var $q';
    echo intdiv($q['{http://owncloud.org/ns}id'], 2);
    echo $q['{DAV:}nope'];
}

/**
 * A type alias whose type starts on the next line
 *
 * @psalm-type ColumnArrayType =
 *   array{name: string, type: string}
 * @phpstan-type IndexType =
 *   array{
 *     cols: list<string>,
 *     unique: bool,
 *   }
 * @phan-type IntOrString =
 *   int|string
 */
class Columns
{
    /** @param ColumnArrayType $c */
    public function col(array $c): string
    {
        '@phan-debug-var $c';
        return $c['name'] . $c['nope'];
    }

    /** @param IndexType $i */
    public function idx(array $i): bool
    {
        '@phan-debug-var $i';
        return $i['unique'];
    }

    /** @param IntOrString $s */
    public function scalar($s): void
    {
        '@phan-debug-var $s';
        echo undeclared_after_alias();  // the line number is kept
    }
}

// mime_content_type() takes a file name or a stream
function mime(): void
{
    $stream = fopen('php://memory', 'r');
    if ($stream) {
        echo mime_content_type($stream);
    }
    echo mime_content_type('/tmp/x');
    echo mime_content_type(42);
}

/**
 * A type alias without brackets, with its type in the next line
 * @phan-type IntOrString6022 =
 *   int|string
 */
class Nested6022 {
    /** @param IntOrString6022 $value */
    public function alias($value): void {
        '@phan-debug-var $value';
    }
    /**
     * A field that is an array shape in both parts has the keys of both
     * @return array{item: array{id: int}, opt?: array{a: int}}&array{item: array{name: string}, opt?: array{b: int}}
     */
    public function nested(): array {
        return ['item' => ['id' => 1, 'name' => '']];
    }
}
function test_nested_6022(Nested6022 $n): void {
    $x = $n->nested();
    '@phan-debug-var $x';
    echo $x['item']['name'], $x['item']['id'], $x['item']['nope'];
}

/**
 * Type aliases with their type in the next line: a tag in capitals, and string literals
 * @PHPSTAN-TYPE Scalar6022 =
 *   int|string
 * @psalm-type Comparison6022 =
 *   '<='|'>='
 */
class AliasForms6022 {
    /**
     * @param Scalar6022 $scalar
     * @param Comparison6022 $comparison
     */
    public function forms($scalar, $comparison): void {
        '@phan-debug-var $scalar, $comparison';
    }
}

/**
 * A field that is a union of array shapes in one part: each of them has the keys of the other part
 * @return array{item: array{id: int}|array{alt: string}}&array{item: array{name: string}}
 */
function union_field_6022(): array {
    return ['item' => ['id' => 1, 'name' => '']];
}
function test_union_field_6022(): void {
    $x = union_field_6022();
    '@phan-debug-var $x';
    echo $x['item']['name'], $x['item']['nope'];
}

/**
 * A field that can be null in one part only is not null
 * @return array{item: array{id: int}|null}&array{item: array{name: string}}
 */
function nullable_field_6022(): array {
    return ['item' => ['id' => 1, 'name' => '']];
}
/**
 * A field that can be null in both parts
 * @return array{item: array{id: int}|null}&array{item: array{name: string}|null}
 */
function nullable_in_both_6022(): array {
    return ['item' => null];
}
/**
 * Too many combinations to list: the keys of the field are not known
 * @return array{item: array{a: int}|array{b: int}|array{c: int}}&array{item: array{x: int}|array{y: int}|array{z: int}}
 */
function many_shapes_6022(): array {
    return ['item' => ['a' => 1, 'x' => 1]];
}
function test_fields_6022(): void {
    $a = nullable_field_6022();
    $b = nullable_in_both_6022();
    $c = many_shapes_6022();
    '@phan-debug-var $a, $b, $c';
    echo $a['item']['name'], $c['item']['x'];
}

/**
 * A type that is not an array shape next to the shapes: what fits both fields is not worked out, the field is mixed
 * @return array{item: int|array{id: int}}&array{item: int|array{name: string}}
 */
function shared_other_type_6022(): array {
    return ['item' => 1];
}
function test_shared_other_type_6022(): void {
    $x = shared_other_type_6022();
    '@phan-debug-var $x';
}

/**
 * An array that is not an array shape next to the shapes, in either part: the field is mixed
 * @return array{item: array<string,string>|array{id: int}}&array{item: array{name: string}}
 */
function generic_array_first_6022(): array {
    return ['item' => ['name' => 'x']];
}
/** @return array{item: array{name: string}}&array{item: array{id: int}|array<string,string>} */
function generic_array_second_6022(): array {
    return ['item' => ['name' => 'x']];
}
/**
 * Types that are not arrays, different in the two parts: the field is mixed
 * @return array{item: object|string|array{id: int}}&array{item: \stdClass|string|array{name: string}}
 */
function other_types_6022(): array {
    return ['item' => new \stdClass()];
}
function test_mixed_fields_6022(): void {
    $a = generic_array_first_6022();
    $b = generic_array_second_6022();
    $c = other_types_6022();
    '@phan-debug-var $a, $b, $c';
}

/**
 * A type that an array can be a value of, next to a shape: the field is mixed
 * @return array{item: iterable<string,string>|array{id: int}}&array{item: array{name: string}}
 */
function iterable_field_6022(): array {
    return ['item' => ['name' => 'x']];
}
/** @return array{item: mixed|array{id: int}}&array{item: array{name: string}} */
function mixed_field_6022(): array {
    return ['item' => ['name' => 'x']];
}
/** @return array{item: mixed|array{id: int}}&array{item: object|array{name: string}} */
function object_in_mixed_field_6022(): array {
    return ['item' => new \stdClass()];
}
/** @return array{item: iterable|array{id: int}}&array{item: \Traversable|array{name: string}} */
function traversable_field_6022(): array {
    return ['item' => new \ArrayIterator([])];
}
