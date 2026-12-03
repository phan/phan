<?php

// ArrayObject<TKey,TValue>, ArrayIterator<TKey,TValue> and SeekableIterator<TKey,TValue> (#5730)

namespace NS6179;

use ArrayIterator;
use ArrayObject;

class Foo
{
    public function name(): string
    {
        return 'foo';
    }
}

/**
 * @param ArrayObject<string,Foo> $o
 */
function annotated_array_object(ArrayObject $o): void
{
    $x = $o['k'];
    '@phan-debug-var $x';
    $x = $o->offsetGet('k');
    '@phan-debug-var $x';
    $x = $o->getArrayCopy();
    '@phan-debug-var $x';
    $x = $o->exchangeArray([]);
    '@phan-debug-var $x';
    $it = $o->getIterator();
    '@phan-debug-var $it';
    foreach ($o->getIterator() as $k => $v) {
        '@phan-debug-var $k, $v';
    }
    // (The key and value of a foreach over the ArrayObject itself are not resolved through getIterator() yet)
    foreach ($o as $k => $v) {
        '@phan-debug-var $k, $v';
    }
    $o['a'] = new Foo();
    $o->append(new Foo());
    $o->offsetSet('b', 42);  // wrong value type
    $o->append('not a Foo');  // wrong value type
    echo \intdiv($o['k'], 2);  // Foo is not an int
}

/**
 * @return ArrayIterator<int,string>
 */
function make_iterator(): ArrayIterator
{
    return new ArrayIterator(['a', 'b']);
}

function annotated_array_iterator(): void
{
    $it = make_iterator();
    $x = $it->current();
    '@phan-debug-var $x';
    $x = $it->key();
    '@phan-debug-var $x';
    $x = $it[0];
    '@phan-debug-var $x';
    $x = $it->getArrayCopy();
    '@phan-debug-var $x';
    foreach ($it as $k => $v) {
        '@phan-debug-var $k, $v';
    }
    echo \intdiv($it->current(), 2);  // string is not an int
}

/**
 * @param \SeekableIterator<int,Foo> $s
 */
function annotated_seekable_iterator(\SeekableIterator $s): void
{
    foreach ($s as $k => $v) {
        '@phan-debug-var $k, $v';
    }
}

/**
 * @extends ArrayObject<int,Foo>
 */
class FooList extends ArrayObject
{
}

function subclass(FooList $l): void
{
    $x = $l[0];
    '@phan-debug-var $x';
    foreach ($l as $k => $v) {
        '@phan-debug-var $k, $v';
    }
    $l[] = 'not a Foo';  // (an assignment to an offset is not checked against TValue yet)
}

// Uses without template arguments are not checked against the templates
class PlainObject extends ArrayObject
{
}

class PlainIterator extends ArrayIterator
{
}

class PlainSeekable implements \SeekableIterator
{
    public function seek(int $offset): void
    {
    }
    public function current(): mixed
    {
        return 1;
    }
    public function key(): mixed
    {
        return 1;
    }
    public function next(): void
    {
    }
    public function rewind(): void
    {
    }
    public function valid(): bool
    {
        return false;
    }
}

/**
 * @param mixed $mixed
 */
function plain(ArrayObject $o, ArrayIterator $i, PlainObject $p, PlainIterator $pi, \RecursiveArrayIterator $r, $mixed, array $arr): void
{
    $x = $o['k'];
    '@phan-debug-var $x';
    foreach ($o as $k => $v) {
        echo \strlen($v), $k . 'x';
    }
    $o[] = 1;
    $o['x'] = 'y';
    $o->append(new Foo());
    $o->offsetSet('z', [1]);
    echo \strlen($i->current());
    $x = $i->key();
    '@phan-debug-var $x';
    $x = $p['a'];
    '@phan-debug-var $x';
    $p['b'] = new Foo();
    foreach ($pi as $k => $v) {
        echo \strlen($v), $k . 'x';
    }
    foreach ($r as $k => $v) {
        '@phan-debug-var $k, $v';
    }
    $n = new ArrayObject($mixed);
    echo \strlen($n['a']);
    $n['b'] = 2;
    $n2 = new ArrayObject($arr);
    $n2[] = new Foo();
    annotated_array_object($n2);
    $n3 = new ArrayObject(['a' => 1]);
    $n3['b'] = 'str';
}
