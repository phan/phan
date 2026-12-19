<?php

declare(strict_types=1);

namespace Phan\Analysis\ConditionVisitor;

use ast\Node;
use Phan\Analysis\ConditionVisitor;
use Phan\Analysis\ConditionVisitorInterface;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\AssociativeArrayType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\GenericArrayTemplateKeyType;
use Phan\Language\Type\GenericArrayType;
use Phan\Language\Type\GenericIterableType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\ListType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NonEmptyAssociativeArrayType;
use Phan\Language\Type\NonEmptyGenericArrayType;
use Phan\Language\Type\NonEmptyListType;
use Phan\Language\Type\NullType;
use Phan\Language\UnionType;

/**
 * An expression with the side effect that the given node has type T, where the types that the node already has
 * are kept if they are subtypes of T: an `array{id:int}` that is asserted to be an `array` stays an `array{id:int}`.
 *
 * A generic array asserted to be an `iterable<K,V>` or a generic array, when neither type is a subtype of the other,
 * keeps its kind of array and gets the asserted element type: a `list<mixed>` asserted to be an `iterable<\stdClass>` becomes a `list<\stdClass>`,
 * and a `list<Foo>` asserted to be a `non-empty-list` becomes a `non-empty-list<Foo>`.
 * An object with a declared type that is asserted to be an `iterable<K,V>` is of both types: a `\Countable` becomes a `\Countable&\Traversable<K,V>`.
 *
 * (HasTypeCondition replaces the type with T)
 */
class NarrowsToTypeCondition extends HasTypeCondition
{
    /** @var UnionType the type that this is asserting an argument has */
    private $asserted_type;

    public function __construct(UnionType $type)
    {
        parent::__construct($type);
        $this->asserted_type = $type;
    }

    /**
     * @param Node $var
     * @param Node|int|string|float $expr @unused-param
     * @override
     */
    public function analyzeVar(ConditionVisitorInterface $visitor, Node $var, $expr): Context
    {
        $context = $visitor->getContext();
        try {
            $variable = $visitor->getVariableFromScope($var, $context);
        } catch (\Exception) {
            return $context;
        }
        if (\is_null($variable)) {
            return $context;
        }

        $variable = clone($variable);
        $variable->setUnionType(self::narrow($visitor->getCodeBase(), $context, $variable->getUnionType(), $this->asserted_type));

        return $context->withScopeVariable($variable);
    }

    /**
     * Returns the type that a value of type $old_type has after an assertion that it is of type $asserted_type.
     *
     * Each part of $old_type is kept if it is a subtype of a part of $asserted_type.
     * Otherwise, it is replaced by what each part of $asserted_type gives, the first of these that applies:
     * - A part of $asserted_type that is a subtype of it, or a class when both are classes, is used.
     * - For a generic array (not an array shape or a `callable-array`) and an `iterable<K,V>` or a generic array in $asserted_type:
     *   an array of its own kind, with its element type narrowed to the asserted element type in the same way,
     *   and with the key type that both allow (the asserted key type, if they have none in common).
     *   It is non-empty if either one is, and a list if the asserted part is a list, or if the old part is a list and the asserted part allows one.
     * - For a `callable` in $asserted_type: its callable subtype (`callable-string` for `string`), if every part of $old_type that gets here has one.
     *   Otherwise this gives nothing for any part: a part without a callable subtype (`int`, `\Countable`) would be missing from the type
     *   while it is still in the real type, and a later check such as `is_string()` would bring it back.
     *   But if all that is left comes from the array rule above and the object rule below, and a part can be callable (`string` or `\Countable`, not `int`),
     *   the asserted `callable` is kept: without these rules, $asserted_type would be returned as a whole.
     * - For an `iterable` or `iterable<K,V>` in $asserted_type, if $old_type has a real type: the intersection of an object with `\Traversable` or `\Traversable<K,V>`
     *   (a declared `\Countable` becomes a `\Countable&\Traversable<K,V>`), unless the object is of a final class that is not a `\Traversable`.
     *
     * If nothing is left, this returns $asserted_type, with the real type of $old_type if $asserted_type is within it.
     */
    public static function narrow(CodeBase $code_base, Context $context, UnionType $old_type, UnionType $asserted_type): UnionType
    {
        if ($old_type->isEmpty()) {
            return $asserted_type;
        }
        $asserted_type_set = $asserted_type->getTypeSet();
        $is_class_assertion = true;
        foreach ($asserted_type_set as $type) {
            // (`Box<int>` says more than `instanceof Box`: not narrowed as a class)
            if ($type->isNullable() || !$type->hasObjectWithKnownFQSEN() || $type->hasTemplateParameterTypes()) {
                $is_class_assertion = false;
                break;
            }
        }
        if ($is_class_assertion) {
            // As for `$x instanceof C`
            return ConditionVisitor::calculateNarrowedUnionType($code_base, $context, $old_type, $asserted_type);
        }
        $allows_null = $asserted_type->containsNullable();
        $old_real_type_set = $old_type->getRealTypeSet();
        $new_type_set = [];
        // The callable subtypes of the parts of $old_type, used only if every part that is narrowed to `callable` has one
        $callable_type_set = [];
        $asserted_callable_type_set = [];
        $has_part_without_callable_type = false;
        $has_possibly_callable_part_without_callable_type = false;
        // The number of types in $new_type_set that come from the array and object rules below
        $narrowed_type_count = 0;
        foreach ($old_type->getTypeSet() as $type) {
            if ($type instanceof NullType) {
                if ($allows_null) {
                    $new_type_set[] = $type;
                }
                continue;
            }
            if ($type->isNullable()) {
                if ($allows_null) {
                    // null is possible for both types, whatever happens to the rest of this type
                    $new_type_set[] = NullType::instance(false);
                }
                $type = $type->withIsNullable(false);
            }
            if (self::isSubtypeOfAny($type, $asserted_type_set, $code_base)) {
                $new_type_set[] = $type;
                continue;
            }
            if ($type instanceof MixedType) {
                return $asserted_type;
            }
            $is_class = $type->hasObjectWithKnownFQSEN();
            $is_narrowable_array = $type instanceof GenericArrayType && self::isNarrowableArrayType($type);
            foreach ($asserted_type_set as $asserted) {
                $asserted = $asserted->withIsNullable(false);
                // A value of this type may be of the asserted type, and nothing more is known about it:
                // the asserted type is a subtype, or both are classes or interfaces (an object can be an instance of both).
                if ($asserted->isSubtypeOf($type, $code_base) || ($is_class && $asserted->hasObjectWithKnownFQSEN())) {
                    $new_type_set[] = $asserted;
                } elseif ($is_narrowable_array && ($asserted instanceof GenericIterableType || ($asserted instanceof GenericArrayType && !($asserted instanceof GenericArrayTemplateKeyType)))) {
                    // An array of the same kind with the asserted element type, e.g. `list<\stdClass>` for `list<mixed>` and `iterable<\stdClass>`
                    foreach (self::combineArrayTypes($code_base, $context, $type, $asserted) as $combined) {
                        $new_type_set[] = $combined;
                        $narrowed_type_count++;
                    }
                } elseif ($asserted instanceof CallableType) {
                    // The values of this type that are callable, e.g. `callable-string` for `string`. These are used only if every part
                    // that gets here has such a type: a part without one (`int`, `\Countable`) would be left out of the type but not out of the real type,
                    // and a check such as `is_string()` would bring it back.
                    if (!\in_array($asserted, $asserted_callable_type_set, true)) {
                        $asserted_callable_type_set[] = $asserted;
                    }
                    $callable_type = $type->asCallableType($code_base);
                    if ($callable_type) {
                        $callable_type_set[] = $callable_type;
                    } else {
                        $has_part_without_callable_type = true;
                        // (a `\Countable` can be callable, an `int` cannot)
                        if (!$type->isDefiniteNonCallableType($code_base)) {
                            $has_possibly_callable_part_without_callable_type = true;
                        }
                    }
                } elseif ($old_real_type_set && $type->isObject() && $asserted instanceof IterableType && !($asserted instanceof ArrayType) && $type->isPossiblyIterable($code_base)) {
                    // An object can be a `\Traversable` without its declared type saying so, unless its class is final and is not one.
                    // It is then of both types. `\Traversable<\stdClass>` is the object type of `iterable<\stdClass>`: `\Countable&\Traversable<\stdClass>`
                    // has the methods of `\Countable`, is accepted by `foreach` and by `\Traversable` parameters, and has the asserted element type.
                    $new_type_set[] = IntersectionType::createFromTypes([$type, $asserted->asObjectType() ?? $asserted], $code_base, $context);
                    $narrowed_type_count++;
                }
            }
        }
        if (!$has_part_without_callable_type) {
            $new_type_set = \array_merge($new_type_set, $callable_type_set);
        } elseif ($new_type_set && \count($new_type_set) === $narrowed_type_count && ($callable_type_set || $has_possibly_callable_part_without_callable_type)) {
            // If all that is left comes from the array and object rules, $asserted_type would be returned as a whole without them: its `callable` is kept.
            $new_type_set = \array_merge($new_type_set, $asserted_callable_type_set);
        }
        if (!$new_type_set) {
            if ($old_real_type_set && $asserted_type->isStrictSubtypeOf($code_base, UnionType::of($old_real_type_set))) {
                return UnionType::of($asserted_type_set, $old_real_type_set);
            }
            // No part of the old type can be of the asserted type: the assertion is trusted.
            return $asserted_type;
        }
        return UnionType::of($new_type_set, $old_real_type_set);
    }

    /**
     * @param list<Type> $type_set
     */
    private static function isSubtypeOfAny(Type $type, array $type_set, CodeBase $code_base): bool
    {
        foreach ($type_set as $other_type) {
            if ($type->isSubtypeOf($other_type, $code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true for the generic arrays with a single element type and a known key type
     * (`T[]`, `list<T>`, `non-empty-array<K,T>`, `associative-array<T>`, etc.), and false for `array<TKey,T>` with a template key type.
     */
    private static function isNarrowableArrayType(GenericArrayType $type): bool
    {
        switch (\get_class($type)) {
            case GenericArrayType::class:
            case ListType::class:
            case NonEmptyListType::class:
            case NonEmptyGenericArrayType::class:
            case AssociativeArrayType::class:
            case NonEmptyAssociativeArrayType::class:
                return true;
            default:
                return false;
        }
    }

    /**
     * Returns the array types for a non-nullable array of type $old that is also of type $asserted.
     *
     * @return list<GenericArrayType>
     */
    private static function combineArrayTypes(CodeBase $code_base, Context $context, GenericArrayType $old, GenericIterableType|GenericArrayType $asserted): array
    {
        if ($asserted instanceof GenericIterableType) {
            $asserted_element_type = $asserted->getElementUnionType();
            $asserted_is_non_empty = false;
        } else {
            $asserted_element_type = $asserted->genericArrayElementType()->asPHPDocUnionType();
            $asserted_is_non_empty = $asserted->isDefinitelyNonEmptyArray();
        }
        $old_element_type = $old->genericArrayElementType()->asPHPDocUnionType();
        if ($asserted_element_type->isEmpty()) {
            $element_type = $old_element_type;
        } else {
            // (A contradiction, such as `int` asserted to be `string`, gives the asserted element type: the old type has no real type here)
            $element_type = self::narrow($code_base, $context, $old_element_type, $asserted_element_type);
            if ($element_type->isEmpty()) {
                $element_type = $asserted_element_type;
            }
        }
        // (`null|Foo` from the narrowing of `?Foo` becomes `?Foo` again, and `non-null-mixed|null` becomes `mixed`)
        $element_type_set = $element_type->asNormalizedTypes()->getTypeSet();

        $old_key_type = $old->getKeyType() ?: GenericArrayType::KEY_MIXED;
        $asserted_key_type = $asserted->getKeyType() ?: GenericArrayType::KEY_MIXED;
        // (The asserted key type is used if the key types have nothing in common)
        $key_type = ($old_key_type & $asserted_key_type) ?: $asserted_key_type;

        $is_list = $asserted instanceof ListType ||
            ($old instanceof ListType && !($asserted instanceof AssociativeArrayType) && ($key_type & GenericArrayType::KEY_INT));
        $is_associative = !$is_list && ($asserted instanceof AssociativeArrayType || $old instanceof AssociativeArrayType);
        $is_non_empty = $old->isDefinitelyNonEmptyArray() || $asserted_is_non_empty;

        $result = [];
        foreach ($element_type_set as $element) {
            if ($is_list) {
                $result[] = $is_non_empty
                    ? NonEmptyListType::fromElementType($element, false, GenericArrayType::KEY_INT)
                    : ListType::fromElementType($element, false, GenericArrayType::KEY_INT);
            } elseif ($is_associative) {
                $result[] = $is_non_empty
                    ? NonEmptyAssociativeArrayType::fromElementType($element, false, $key_type)
                    : AssociativeArrayType::fromElementType($element, false, $key_type);
            } else {
                $result[] = $is_non_empty
                    ? NonEmptyGenericArrayType::fromElementType($element, false, $key_type)
                    : GenericArrayType::fromElementType($element, false, $key_type);
            }
        }
        return $result;
    }
}
