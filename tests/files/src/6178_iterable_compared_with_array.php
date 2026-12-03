<?php
// An iterable can be an array: comparing it with an array is not suspicious
final class Attr6178 {
    /** @param iterable<int, string> $arguments */
    public function __construct(public iterable $arguments = []) {}
}
function iterable_property(Attr6178 $a): bool {
    return $a->arguments === [];
}
/** @param iterable<int,string> $it */
function iterable_param(iterable $it, iterable $plain): bool {
    return $it === [] || [] == $plain || $it !== ['a'];
}
// Still reported
function not_iterable(Traversable $t, int $i, string $s): bool {
    return $t === [] || $i === [] || [] === $s;
}
