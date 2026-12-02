<?php

declare(strict_types=1);

namespace LaravelPlugin;

use ast;
use ast\Node;

/**
 * Reads the body of a relation method of an Eloquent model, without running it, to find the call that creates the relation:
 *
 * ```php
 * public function posts(): HasMany
 * {
 *     return $this->hasMany(Post::class, 'author_id');
 * }
 * ```
 *
 * Only a body that is a single `return` of a method call on `$this` whose arguments are all literals is read
 * (strings, numbers, `true`, `false`, `null`, `Foo::class` and arrays of them, also as named arguments).
 * Calls on the relation may follow it (`return $this->hasMany(Post::class)->latest();`).
 * Anything else (a variable, a condition, another statement, `static::class`, a call of another function, spread, ...)
 * is not read.
 */
final class RelationReader
{
    /**
     * @param Node $stmts the AST_STMT_LIST of the method
     * @return ?array{0:Node,1:bool,2:list<Node>} the AST_METHOD_CALL on `$this` that creates the relation, true if further calls follow it,
     * and those calls (AST_METHOD_CALL, the first one first). null if the body is not of that form.
     */
    public static function findRelationCall(Node $stmts): ?array
    {
        if ($stmts->kind !== ast\AST_STMT_LIST || \count($stmts->children) !== 1) {
            return null;
        }
        $return = $stmts->children[0] ?? null;
        if (!($return instanceof Node) || $return->kind !== ast\AST_RETURN) {
            return null;
        }
        $expr = $return->children['expr'];
        $chained_calls = [];
        // Go down the chain of calls to the call on `$this`
        while ($expr instanceof Node && $expr->kind === ast\AST_METHOD_CALL) {
            $receiver = $expr->children['expr'];
            if ($receiver instanceof Node && $receiver->kind === ast\AST_VAR && $receiver->children['name'] === 'this') {
                if (!\is_string($expr->children['method']) || !self::hasOnlyLiteralArguments($expr->children['args'])) {
                    return null;
                }
                return [$expr, (bool)$chained_calls, \array_reverse($chained_calls)];
            }
            $chained_calls[] = $expr;
            $expr = $receiver;
        }
        return null;
    }

    /**
     * @param Node|string|int|float|null $args the AST_ARG_LIST
     */
    private static function hasOnlyLiteralArguments(Node|string|int|float|null $args): bool
    {
        if (!($args instanceof Node) || $args->kind !== ast\AST_ARG_LIST) {
            // (e.g. first-class callable syntax `$this->hasMany(...)`)
            return false;
        }
        foreach ($args->children as $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                $arg = $arg->children['expr'];
            }
            if (!self::isLiteral($arg)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if $node is a literal: a string, a number, `true`, `false`, `null`, `Foo::class` (not `static::class`), or an array of them.
     * @param Node|string|int|float|bool|null $node
     */
    public static function isLiteral(Node|string|int|float|bool|null $node): bool
    {
        if (!($node instanceof Node)) {
            return $node !== null;
        }
        switch ($node->kind) {
            case ast\AST_CONST:
                $name = $node->children['name']->children['name'] ?? null;
                return \is_string($name) && \in_array(\strtolower(\ltrim($name, '\\')), ['null', 'true', 'false'], true);
            case ast\AST_CLASS_NAME:
                $class = $node->children['class'];
                if (!($class instanceof Node) || $class->kind !== ast\AST_NAME) {
                    // `$object::class`
                    return false;
                }
                // `static::class` is the class of the object, which is not known here
                return \strcasecmp((string)$class->children['name'], 'static') !== 0;
            case ast\AST_UNARY_OP:
                $expr = $node->children['expr'];
                return ($node->flags === ast\flags\UNARY_MINUS || $node->flags === ast\flags\UNARY_PLUS) && (\is_int($expr) || \is_float($expr));
            case ast\AST_ARRAY:
                foreach ($node->children as $elem) {
                    if (!($elem instanceof Node) || $elem->kind !== ast\AST_ARRAY_ELEM || $elem->flags) {
                        // spread, or a reference
                        return false;
                    }
                    $key = $elem->children['key'];
                    if (($key !== null && !self::isLiteral($key)) || !self::isLiteral($elem->children['value'])) {
                        return false;
                    }
                }
                return true;
        }
        return false;
    }
}
