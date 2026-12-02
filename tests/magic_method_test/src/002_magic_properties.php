<?php

/** A class whose properties read through __get() the test plugin knows (MagicChild) */
class MagicHolder
{
    public function __get(string $name): mixed
    {
        return null;
    }
}

class MagicChild
{
    public string $name = '';

    public function isPublic(): bool
    {
        return true;
    }
}

/** A class whose properties the test plugin declines: the type is that of __get() */
class Wrapper
{
    public function __get(string $name): WrappedChild
    {
        return new WrappedChild();
    }
}

class WrappedChild
{
    public function name(): string
    {
        return '';
    }
}

/**
 * The type that a plugin gives a read through __get() is not a real type (only that of __get() is): no redundant or impossible conditions
 */
function magic_properties(MagicHolder $holder, ?MagicHolder $maybe): void
{
    $child = $holder->child;                         '@phan-debug-var $child';
    // Reported, as for a property that is declared with (at)property only (below): the type of the receiver is not nullable
    $public = (bool)$holder->child?->isPublic();
    $public2 = (bool)$maybe?->child?->isPublic();
    if (isset($holder->child)) {
        echo 'set';
    }
    $child2 = $holder->child ?? null;
    if (empty($holder->child)) {
        echo 'empty';
    }
    if ($holder->child) {
        echo 'truthy';
    }
    if ($holder->child !== null) {
        echo 'not null';
    }
    if ($holder->child instanceof MagicChild) {
        echo 'instance';
    }
    $name = $holder->child?->name;
    var_dump($public, $public2, $child2, $name);
}

/** @property MagicChild $child the same type as an annotation */
class AnnotatedHolder
{
    public function __get(string $name): mixed
    {
        return null;
    }
}

/** The same report as for MagicHolder, without a plugin */
function annotated_property(AnnotatedHolder $holder): bool
{
    $child = $holder->child;                         '@phan-debug-var $child';
    return (bool)$holder->child?->isPublic();
}

/** The plugin declines Wrapper: `$wrapper->child?->name()` is the string of the native return type of __get() */
function wrapped_name(Wrapper $wrapper): string
{
    return $wrapper->child?->name();
}
