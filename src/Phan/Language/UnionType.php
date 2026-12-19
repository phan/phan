<?php

declare(strict_types=1);

namespace Phan\Language;

use Closure;
use Generator;
use InvalidArgumentException;
use Phan\Analysis\DuplicateClassAnalyzer;
use Phan\CodeBase;
use Phan\Config;
use Phan\Debug\Frame;
use Phan\Exception\CodeBaseException;
use Phan\Exception\IssueException;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\AssociativeArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\CallableArrayType;
use Phan\Language\Type\CallableDeclarationType;
use Phan\Language\Type\CallableInterface;
use Phan\Language\Type\CallableObjectType;
use Phan\Language\Type\CallableStringType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\ClassStringType;
use Phan\Language\Type\ClosureDeclarationType;
use Phan\Language\Type\ClosureType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\FunctionLikeDeclarationType;
use Phan\Language\Type\GenericArrayInterface;
use Phan\Language\Type\GenericArrayType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IntRangeType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\ListType;
use Phan\Language\Type\LiteralFloatType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\LiteralTypeInterface;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\MultiType;
use Phan\Language\Type\NeverType;
use Phan\Language\Type\NonEmptyArrayInterface;
use Phan\Language\Type\NonEmptyAssociativeArrayType;
use Phan\Language\Type\NonEmptyListType;
use Phan\Language\Type\NonEmptyMixedType;
use Phan\Language\Type\NonNullMixedType;
use Phan\Language\Type\NonFalsyStringType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\ScalarRawType;
use Phan\Language\Type\ScalarType;
use Phan\Language\Type\StaticOrSelfType;
use Phan\Language\Type\StdClassShapeType;
use Phan\Language\Type\StaticType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TemplateType;
use Phan\Language\Type\TrueType;
use Phan\Language\Type\VoidType;
use Serializable;
use Stringable;

use function array_push;
use function count;
use function implode;
use function in_array;
use function is_int;
use function preg_match;
use function substr;

/**
 * Phan's internal representation of union types, and methods for working with union types.
 *
 * This representation is immutable.
 * Phan represents union types as a list of unique `Type`s
 * (This was the most efficient representation, since most union types have 0, 1, or 2 unique types in practice)
 * To add/remove a type to a UnionType, you replace it with a UnionType that had that type added.
 *
 * Unlike Type, UnionType objects are not interned. Two UnionTypes representing the same type may
 * not even compare equal with `==`, because the order of entries in the list of Types may be
 * different. Code dealing with UnionType should not depend on the order. Types are always shown in
 * canonical order when printing the objects, e.g. in __toString().
 *
 * @see AnnotatedUnionType for the way Phan represents extra information about types
 * @see https://github.com/phan/phan/wiki/About-Union-Types
 *
 * > Union types can be any native type such as int, string, bool, or array, any class such as DateTime,
 * > arrays of types such as string[], DateTime[],
 * > or a union of any other types such as string|int|null|DateTime|DateTime[],
 * > and many other types
 *
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod TODO: Document the public methods
 * @phan-pure types/union types are immutable, but technically not pure (some methods cause issues to be emitted with Issue::maybeEmit()).
 *            However, it's useful to treat them as if they were pure, to warn about not using return values.
 */
class UnionType implements Serializable, Stringable
{
    /**
     * @var string
     * A list of one or more types delimited by the '|'
     * character (e.g. 'int|DateTime|string[]')
     */
    // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName
    public const union_type_regex =
        Type::type_regex
        . '(\s*[|&]\s*' . Type::type_regex . ')*';

    /**
     * @var string
     * A list of one or more types delimited by the '|'
     * character (e.g. 'int|DateTime|string[]' or 'null|$this')
     * This may be used for return types.
     *
     * TODO: Equivalent variants with no capturing? (May not improve performance much)
     */
    // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName
    public const union_type_regex_or_this =
        Type::type_regex_or_this
        . '(\s*[|&]\s*' . Type::type_regex_or_this . ')*';

    /**
     * @var list<Type> This is an immutable list of unique types.
     */
    private $type_set;

    /**
     * @var list<Type> * This is an immutable list of unique types.
     */
    private $real_type_set;

    private function clampLargeTypeSets(): void
    {
        $type_set_count = \count($this->type_set);
        $real_type_set_count = \count($this->real_type_set);
        if ($type_set_count <= 1 && $real_type_set_count <= 1) {
            // getMaxTypeSetSize() is always at least 1, so there is nothing to clamp.
            return;
        }
        $max_size = self::getMaxTypeSetSize();
        if ($type_set_count > $max_size) {
            [$this->type_set] = self::summarizeLargeTypeSet($this->type_set);
        }
        if ($real_type_set_count > $max_size) {
            [$this->real_type_set] = self::summarizeLargeTypeSet($this->real_type_set);
        }
    }

    /**
     * @param list<Type> $type_list
     * @return array{0:list<Type>,1:bool}
     */
    private static function summarizeLargeTypeSet(array $type_list): array
    {
        $max_size = self::getMaxTypeSetSize();

        if (\count($type_list) <= $max_size) {
            return [$type_list, false];
        }

        $non_array_types = [];
        $has_nullable_array = false;
        $has_non_nullable_array = false;
        $has_null = false;

        foreach ($type_list as $type) {
            if ($type instanceof ArrayType) {
                if ($type->isNullable()) {
                    $has_nullable_array = true;
                } else {
                    $has_non_nullable_array = true;
                }
                continue;
            }
            if ($type instanceof NullType) {
                $has_null = true;
            }
            $non_array_types[] = $type;
        }

        if (\count($non_array_types) > $max_size) {
            $result = [MixedType::instance(false)];
            if ($has_nullable_array) {
                $result[] = ArrayType::instance(true);
            } elseif ($has_non_nullable_array) {
                $result[] = ArrayType::instance(false);
            }
            if ($has_null) {
                $result[] = NullType::instance(false);
            }
            return [self::getUniqueTypes($result), true];
        }

        if ($has_nullable_array) {
            $non_array_types[] = ArrayType::instance(true);
        } elseif ($has_non_nullable_array) {
            $non_array_types[] = ArrayType::instance(false);
        }

        $non_array_types = self::getUniqueTypes($non_array_types);
        if (\count($non_array_types) > $max_size) {
            $non_array_types = [MixedType::instance(false)];
        }

        return [$non_array_types, true];
    }

    private static function getMaxTypeSetSize(): int
    {
        $value = (int)Config::getValue('max_union_type_set_size');
        return $value > 0 ? $value : 1;
    }

    /**
     * @param list<Type> $type_list
     * An optional list of types represented by this union
     * @param bool $is_unique - Whether or not this is already unique. Only set to true within UnionType code.
     * @param list<Type> $real_type_set
     * @see UnionType::of() for a more memory efficient equivalent.
     * @phan-pure
     */
    public function __construct(array $type_list, bool $is_unique = false, array $real_type_set = [])
    {
        $this->type_set = ($is_unique || \count($type_list) <= 1) ? $type_list : self::getUniqueTypes($type_list);
        $this->real_type_set = ($is_unique || \count($real_type_set) <= 1) ? $real_type_set : self::getUniqueTypes($real_type_set);
        $this->clampLargeTypeSets();
    }

    /**
     * @param Type[] $type_list
     * @param Type[] $real_type_set
     * @phan-pure
     */
    public static function of(array $type_list, array $real_type_set = []): UnionType
    {
        $n = \count($type_list);
        if ($n === 0) {
            if ($real_type_set) {
                if (\count($real_type_set) === 1) {
                    // Use foreach instead of reset() to avoid copying the shared array.
                    foreach ($real_type_set as $type) {
                        return $type->asRealUnionType();
                    }
                }
                return new self($real_type_set, false, $real_type_set);
            }
            return self::$empty_instance;
        }
        if ($n === 1 && \count($real_type_set) <= 1) {
            if (!$real_type_set) {
                foreach ($type_list as $type) {
                    return $type->asPHPDocUnionType();
                }
            } elseif ($real_type_set === $type_list) {
                foreach ($type_list as $type) {
                    return $type->asRealUnionType();
                }
            }
            return new self($type_list, true, $real_type_set);
        } else {
            return new self($type_list, false, $real_type_set);
        }
    }

    /**
     * @param Type[] $type_list
     * @param Type[] $real_type_set
     * @phan-pure
     */
    private static function ofUnique(array $type_list, array $real_type_set = []): UnionType
    {
        $n = \count($type_list);
        if ($n === 0) {
            if ($real_type_set) {
                if (\count($real_type_set) === 1) {
                    // Use foreach instead of reset() to avoid copying the shared array.
                    foreach ($real_type_set as $type) {
                        return $type->asRealUnionType();
                    }
                }
                return new self($real_type_set, true, $real_type_set);
            }
            return self::$empty_instance;
        }
        if ($n === 1 && \count($real_type_set) <= 1) {
            if (!$real_type_set) {
                foreach ($type_list as $type) {
                    return $type->asPHPDocUnionType();
                }
            } elseif ($real_type_set === $type_list) {
                foreach ($type_list as $type) {
                    return $type->asRealUnionType();
                }
            }
        }
        return new self($type_list, true, $real_type_set);
    }

    /** @var EmptyUnionType an empty union type - Cached here for quick access. */
    private static $empty_instance;

    /**
     * @return EmptyUnionType (Real return type omitted for performance)
     */
    public static function empty(): EmptyUnionType
    {
        return self::$empty_instance;
    }

    /**
     * @var EmptyUnionType an empty union type that marks a variable narrowed to no possible type by an impossible condition
     * (see Context::withScopeVariable()). It behaves like UnionType::empty() everywhere; only ContextMergeVisitor
     * tells the two apart, so that a dead branch contributes nothing to the merged type of a variable
     * while a branch where the type is unknown contributes `mixed`.
     */
    private static $impossible_instance;

    /**
     * The empty union type of a variable narrowed by an impossible condition (e.g. `!is_string($s)` on a string).
     * Distinguishable from UnionType::empty() by identity only.
     * @return EmptyUnionType (Real return type omitted for performance)
     */
    public static function impossible(): EmptyUnionType
    {
        return self::$impossible_instance;
    }

    /**
     * @internal
     */
    public static function init(): void
    {
        if (\is_null(self::$empty_instance)) {
            self::$empty_instance = EmptyUnionType::instance();
            self::$impossible_instance = new EmptyUnionType();
        }
    }

    /**
     * @suppress PhanAccessReadOnlyProperty
     */
    public function __clone()
    {
        $this->with_erased_real_type_set = null;
        $this->as_normalized = null;
        $this->is_static_resolution_no_op = null;
    }

    // __clone of $this->type_set would be a no-op due to copy on write semantics.
    // And clone isn't necessary anymore now that type_set is immutable

    /**
     * @param string $fully_qualified_string
     * A '|' delimited string representing a type in the form
     * 'int|string|null|ClassName'.
     * @throws InvalidArgumentException if any type name in the union type was invalid
     *
     * @see self::fromFullyQualifiedRealString() if you are absolutely sure this is the real type of the expression.
     * @phan-pure
     */
    public static function fromFullyQualifiedPHPDocString(
        string $fully_qualified_string
    ): UnionType {
        if ($fully_qualified_string === '') {
            return self::$empty_instance;
        }

        /** @var array<string,UnionType> annotation not read by phan */
        static $memoize_map = [];
        $union_type = $memoize_map[$fully_qualified_string] ?? null;

        if (\is_null($union_type)) {
            /** Convert the `|` separated types in the union type to a list of types */
            $types = \array_map(static function (string $type_name): Type {
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall FIXME: Standardize on InvalidArgumentException
                return Type::fromFullyQualifiedString($type_name);
            }, self::extractTypeParts($fully_qualified_string));

            $unique_types = self::getUniqueTypes(self::normalizeMultiTypes($types));
            if (\count($unique_types) === 1) {
                $union_type = \reset($unique_types)->asPHPDocUnionType();
            } else {
                // TODO: Support template types within <> and test?
                $union_type = new UnionType(
                    $unique_types,
                    true
                );
            }
            $memoize_map[$fully_qualified_string] = $union_type;
        }

        return $union_type;
    }

    /**
     * @return list<Type> the corresponding set of types for this string.
     * @throws InvalidArgumentException if any type name in the union type was invalid
     */
    public static function typeSetFromString(string $fully_qualified_string): array
    {
        return self::fromFullyQualifiedPHPDocString($fully_qualified_string)->type_set;
    }

    /**
     * Returns a type with the following phpdoc types and real types.
     * Use this if they are both non-empty but different.
     * The caller should pass in phpdoc types that are subtypes of the real types
     * (e.g. phpdoc='int|float' real='int')
     * @phan-pure
     */
    public static function fromFullyQualifiedPHPDocAndRealString(
        string $fully_qualified_phpdoc_string,
        string $fully_qualified_real_string
    ): UnionType {
        if ($fully_qualified_real_string === $fully_qualified_phpdoc_string) {
            return self::fromFullyQualifiedRealString($fully_qualified_real_string);
        }
        static $memoize_map = [];
        $key = "$fully_qualified_real_string@$fully_qualified_phpdoc_string";
        $union_type = $memoize_map[$key] ?? null;

        if (\is_null($union_type)) {
            $phpdoc = UnionType::fromFullyQualifiedPHPDocString($fully_qualified_phpdoc_string);
            $real = UnionType::fromFullyQualifiedPHPDocString($fully_qualified_real_string);
            $union_type = UnionType::ofUnique($phpdoc->getTypeSet(), $real->getTypeSet());
            $memoize_map[$key] = $union_type;
        }
        return $union_type;
    }

    /**
     * @param string $fully_qualified_string
     * A '|' delimited string representing a type in the form
     * 'int|string|null|ClassName'.
     * @throws InvalidArgumentException if any type name in the union type was invalid
     * @phan-pure
     */
    public static function fromFullyQualifiedRealString(
        string $fully_qualified_string
    ): UnionType {
        if ($fully_qualified_string === '') {
            return self::$empty_instance;
        }

        /** @var array<string,UnionType> annotation not read by phan */
        static $memoize_map = [];
        $union_type = $memoize_map[$fully_qualified_string] ?? null;

        if (\is_null($union_type)) {
            /** Convert the `|` separated types in the union type to a list of types */
            $types = \array_map(static function (string $type_name): Type {
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall FIXME: Standardize on InvalidArgumentException
                return Type::fromFullyQualifiedString($type_name);
            }, self::extractTypeParts($fully_qualified_string));

            $unique_types = self::getUniqueTypes(self::normalizeMultiTypes($types));
            if (\count($unique_types) === 1) {
                $union_type = \reset($unique_types)->asRealUnionType();
            } else {
                // TODO: Support template types within <> and test?
                $union_type = new UnionType(
                    $unique_types,
                    true,
                    $unique_types
                );
            }
            $memoize_map[$fully_qualified_string] = $union_type;
        }

        return $union_type;
    }

    /**
     * Returns a list of unique types in the provided type list.
     *
     * @param list<Type> $type_list
     * @return list<Type>
     * @phan-pure
     */
    public static function getUniqueTypes(array $type_list): array
    {
        // Use phan_unique_types() which is provided by either:
        // - The phan_helpers C extension (fast, always O(1) lookups)
        // - PHP polyfill (loaded via composer autoload)
        return \phan_unique_types($type_list);
    }

    /**
     * @param list<Type> $type_list a list of unique types
     * @param list<Type> $other_type_list a list of unique types
     * @return list<Type> a list of the unique types from both lists
     * @phan-pure
     */
    private static function mergeUniqueTypes(array $type_list, array $other_type_list): array
    {
        if ($type_list === $other_type_list) {
            // Same types in the same order: every type is already present.
            return $type_list;
        }
        if (\count($type_list) * \count($other_type_list) <= 64) {
            foreach ($other_type_list as $type) {
                $type_list = self::addTypeToList($type_list, $type);
            }
            return $type_list;
        }
        // For large lists, check membership with a set of object ids instead of a linear scan.
        // Types are interned, so this is the same identity check that addTypeToList does.
        $id_set = [];
        foreach ($type_list as $type) {
            $id_set[\spl_object_id($type)] = true;
        }
        foreach ($other_type_list as $type) {
            if (isset($id_set[\spl_object_id($type)])) {
                continue;
            }
            if ($type instanceof StdClassShapeType || self::isPlainStdClass($type)) {
                // These helpers may replace or remove existing entries, so rebuild the set.
                $type_list = $type instanceof StdClassShapeType
                    ? self::addStdClassShapeTypeToSet($type_list, $type)
                    : self::addPlainStdClassTypeToSet($type_list, $type);
                $id_set = [];
                foreach ($type_list as $existing_type) {
                    $id_set[\spl_object_id($existing_type)] = true;
                }
                continue;
            }
            $type_list[] = $type;
            $id_set[\spl_object_id($type)] = true;
        }
        return $type_list;
    }

    /**
     * @param list<Type> $type_list
     * @return list<Type>
     */
    private static function addTypeToList(array $type_list, Type $type): array
    {
        foreach ($type_list as $existing_type) {
            if ($existing_type === $type) {
                return $type_list;
            }
        }
        if ($type instanceof StdClassShapeType) {
            return self::addStdClassShapeTypeToSet($type_list, $type);
        }
        if (self::isPlainStdClass($type)) {
            return self::addPlainStdClassTypeToSet($type_list, $type);
        }
        $type_list[] = $type;
        return $type_list;
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function addStdClassShapeTypeToSet(array $type_set, StdClassShapeType $new_type): array
    {
        foreach ($type_set as $idx => $existing_type) {
            if (self::isPlainStdClass($existing_type)) {
                if ($new_type->isNullable() && !$existing_type->isNullable()) {
                    $type_set[$idx] = $existing_type->withIsNullable(true);
                }
                return \array_values($type_set);
            }
            if ($existing_type instanceof StdClassShapeType) {
                $new_type = $existing_type->mergeWithShape($new_type);
                unset($type_set[$idx]);
            }
        }
        $type_set[] = $new_type;
        return \array_values($type_set);
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function addPlainStdClassTypeToSet(array $type_set, Type $plain_type): array
    {
        $found_plain = false;
        $removed_shape_was_nullable = false;
        foreach ($type_set as $idx => $existing_type) {
            if ($existing_type instanceof StdClassShapeType) {
                $removed_shape_was_nullable = $removed_shape_was_nullable || $existing_type->isNullable();
                unset($type_set[$idx]);
                continue;
            }
            if (self::isPlainStdClass($existing_type)) {
                $found_plain = true;
                if ($plain_type->isNullable() && !$existing_type->isNullable()) {
                    $type_set[$idx] = $existing_type->withIsNullable(true);
                }
            }
        }
        if (!$found_plain) {
            if (($removed_shape_was_nullable && !$plain_type->isNullable())) {
                $type_set[] = $plain_type->withIsNullable(true);
            } else {
                $type_set[] = $plain_type;
            }
        }
        return \array_values($type_set);
    }

    private static function isPlainStdClass(Type $type): bool
    {
        return !($type instanceof StdClassShapeType)
            && $type->getNamespace() === '\\'
            && $type->getName() === StdClassShapeType::NAME;
    }

    /**
     * @param string $type_string
     * A '|' delimited string representing a type in the form
     * 'int|string|null|ClassName'.
     *
     * @param Context $context
     * The context in which the type string was
     * found
     *
     * @param int $source one of the constants in Type::FROM_*
     *
     * @param ?CodeBase $code_base
     * May be provided to resolve 'parent' in the context
     * (e.g. if parsing complex phpdoc).
     * Unnecessary in most use cases.
     * @phan-pure
     */
    public static function fromStringInContext(
        string $type_string,
        Context $context,
        int $source,
        ?CodeBase $code_base = null
    ): UnionType {
        if ($type_string === '') {
            // NOTE: '0' is a valid LiteralIntType
            return self::$empty_instance;
        }
        if (str_contains($type_string, '"')) {
            // `"UTF-8"` is `'UTF-8'`: done before the string is split at `|`, `&` and `,`
            $type_string = Type::normalizeDoubleQuotedLiterals($type_string);
        }

        $types = [];
        foreach (self::extractTypePartsForStringInContext($type_string) as $type_name) {
            $types[] = Type::fromStringInContext(
                $type_name,
                $context,
                $source,
                $code_base
            );
        }
        return UnionType::of(self::normalizeMultiTypes($types));
    }

    /**
     * @return list<string>
     */
    private static function extractTypePartsForStringInContext(string $type_string): array
    {
        static $cache = [];
        $parts = $cache[$type_string] ?? null;
        if (\is_array($parts)) {
            return $parts;
        }
        $parts = [];
        foreach (self::extractTypeParts($type_string) as $type_name) {
            // Exclude empty type names
            // Exclude namespaces without type names (e.g. `\`, `\NS\`)
            if ($type_name === '' || \preg_match('@\\\\[\[\]]*$@D', $type_name)) {
                $parts[] = $type_name;
                continue;
            }
            if (str_ends_with($type_name, ')')) {
                if (str_starts_with($type_name, '(')) {
                    foreach (self::extractTypePartsForStringInContext(substr($type_name, 1, -1)) as $inner_type_name) {
                        $parts[] = $inner_type_name;
                    }
                    continue;
                } elseif (str_starts_with($type_name, '?(')) {
                    foreach (self::extractTypePartsForStringInContext(substr($type_name, 2, -1)) as $inner_type_name) {
                        if (str_starts_with($inner_type_name, '?')) {
                            $parts[] = $inner_type_name;
                        } else {
                            $parts[] = '?' . $inner_type_name;
                        }
                    }
                    continue;
                }
            }
            $parts[] = $type_name;
        }
        $cache[$type_string] = $parts;
        return $parts;
    }

    /**
     * @return list<string>
     */
    private static function extractTypeParts(string $type_string): array
    {
        // The `&` of a literal string is not the `&` of an intersection type: `'R&D'`, `array{sep: '&'|'&amp;'}`.
        // It is hidden while the type is split. (A `|` cannot be written in a literal string, only `\x7c`)
        $has_literal_ampersand = str_contains($type_string, '&') && str_contains($type_string, "'");
        if ($has_literal_ampersand) {
            $type_string = \preg_replace_callback(
                '/\'(?:[^\'\\\\]|\\\\.)*\'/',
                /** @param array{0:string} $match */
                static function (array $match): string {
                    return \str_replace('&', "\0", $match[0]);
                },
                $type_string
            ) ?? $type_string;
            $has_literal_ampersand = str_contains($type_string, "\0");
        }
        $parts = [];
        foreach (\preg_split('@[|&]@', $type_string, -1, \PREG_SPLIT_OFFSET_CAPTURE) as [$part, $offset]) {
            $parts[] = new TypePart(\trim($has_literal_ampersand ? \str_replace("\0", '&', $part) : $part), $offset > 0 ? $type_string[$offset - 1] : '|');
        }

        if (\count($parts) <= 1) {
            return $parts ? [$parts[0]->type] : [];
        }
        if (!\preg_match('/[<({&]/', $type_string)) {
            return \array_map(static function (TypePart $part): string {
                return $part->type;
            }, $parts);
        }
        return self::mergeTypeParts($parts);
    }

    /**
     * Expands any GenericMultiArrayType and ScalarRawType instances in $types if necessary.
     *
     * @param list<Type> $types
     * @return array<int,Type>
     */
    public static function normalizeMultiTypes(array $types): array
    {
        foreach ($types as $i => $type) {
            if ($type instanceof MultiType) {
                foreach ($type->asIndividualTypeInstances() as $new_type) {
                    $types[] = $new_type;
                }
                unset($types[$i]);
            }
        }
        return $types;
    }

    /**
     * @param list<TypePart> $parts (already trimmed)
     * @return list<string>
     * @see Type::extractTemplateParameterTypeNameList() (Similar method)
     */
    private static function mergeTypeParts(array $parts): array
    {
        $prev_parts = [];
        $delta = 0;
        $results = [];
        foreach ($parts as $part) {
            $type = $part->type;
            if (\count($prev_parts) > 0) {
                $prev_parts[] = $part;
                $delta += \substr_count($type, '<') + \substr_count($type, '(') + \substr_count($type, '{') - \substr_count($type, '>') - \substr_count($type, ')') - \substr_count($type, '}');
                if ($delta <= 0) {
                    if ($delta === 0) {
                        $results[] = TypePart::combine($prev_parts);
                    }  // ignore unparsable data such as "<T,T2>>"
                    $prev_parts = [];
                    $delta = 0;
                    continue;
                }
                continue;
            }
            $bracket_count = \substr_count($type, '<') + \substr_count($type, '(') + \substr_count($type, '{');
            if ($bracket_count === 0) {
                $results[] = $part;
                continue;
            }
            $delta = $bracket_count - \substr_count($type, '>') - \substr_count($type, ')') - \substr_count($type, '}');
            if ($delta === 0) {
                $results[] = $part;
            } elseif ($delta > 0) {
                $prev_parts[] = $part;
            }  // otherwise ignore unparsable data such as ">" (should be impossible)
        }
        return self::convertTypePartsToParseableStrings($results);
    }

    /**
     * @param list<TypePart> $parts
     * @return list<string>
     */
    private static function convertTypePartsToParseableStrings(array $parts): array
    {
        $union = [];
        $intersection = [];
        foreach ($parts as $part) {
            if ($part->separator === '&') {
                $intersection[] = $part->type;
                continue;
            }
            if ($intersection) {
                $union[] = count($intersection) >= 2 ? 'phan-intersection-type<' . implode(',', $intersection) . '>' : $intersection[0];
            }
            $intersection = [$part->type];
        }
        if ($intersection) {
            $union[] = count($intersection) >= 2 ? 'phan-intersection-type<' . implode(',', $intersection) . '>' : $intersection[0];
        }
        return $union;
    }

    /**
     * @return UnionType
     * A UnionType with 0 or more nullable/non-nullable Types
     */
    public static function fromReflectionType(?\ReflectionType $reflection_type): UnionType
    {
        if ($reflection_type !== null) {
            return self::fromStringInContext(
                Type::stringFromReflectionType($reflection_type),
                new Context(),
                Type::FROM_TYPE
            );
        }
        return self::$empty_instance;
    }

    /**
     * @return array<string,string>
     * Get a map from property name to its type for the given
     * class name.
     */
    public static function internalPropertyMapForClassName(
        string $class_name
    ): array {
        $map = self::internalPropertyMap();

        $canonical_class_name = \strtolower($class_name);

        return $map[$canonical_class_name] ?? [];
    }

    /**
     * @return array<string,array<string,string>>
     * A map from builtin class properties to type information
     *
     * @see \Phan\Language\Internal\PropertyMap
     */
    public static function internalPropertyMap(): array
    {
        static $map = [];

        if (!$map) {
            $map_raw = require(__DIR__ . '/Internal/PropertyMap.php');
            foreach ($map_raw as $key => $value) {
                $map[\strtolower($key)] = $value;
            }

            // Merge in an empty type for dynamic properties on any
            // classes listed as supporting them.
            foreach (require(__DIR__ . '/Internal/DynamicPropertyMap.php') as $class_name) {
                $map[\strtolower($class_name)]['*'] = '';
            }
        }

        return $map;
    }

    /**
     * A list of types for parameters associated with the
     * given builtin function with the given name
     *
     * @return list<array{return_type:?UnionType,parameter_name_type_map:array<string,UnionType>}>
     *
     * @see internal_varargs_check
     * Formerly `function internal_varargs_check`
     */
    public static function internalFunctionSignatureMapForFQSEN(
        FullyQualifiedFunctionName|FullyQualifiedMethodName $function_fqsen
    ): array {
        $map = self::internalFunctionSignatureMap(Config::get_closest_target_php_version_id());

        if ($function_fqsen instanceof FullyQualifiedMethodName) {
            $class_fqsen =
                $function_fqsen->getFullyQualifiedClassName();
            $class_name = $class_fqsen->getNamespacedName();
            $function_name =
                $class_name . '::' . $function_fqsen->getName();
        } else {
            $function_name = $function_fqsen->getNamespacedName();
        }

        $function_name = \strtolower($function_name);

        $function_name_original = $function_name;
        $alternate_id = 0;

        /**
         * @param string|null $type_name
         * @return UnionType|null
         */
        $get_for_global_context = static function (?string $type_name): ?UnionType {
            if (!\is_string($type_name) || $type_name === '') {
                return null;
            }

            static $internal_fn_cache = [];


            $result = $internal_fn_cache[$type_name] ?? null;
            if ($result === null) {
                $context = new Context();
                $result = UnionType::fromStringInContext($type_name, $context, Type::FROM_PHPDOC);
                $internal_fn_cache[$type_name] = $result;
            }
            return $result;
        };

        $configurations = [];
        while (isset($map[$function_name])) {
            // Get some static data about the function
            $type_name_struct = $map[$function_name];

            // Figure out the return type
            $return_type_name = $type_name_struct[0];
            $return_type = $get_for_global_context($return_type_name);

            $parameter_name_type_map = [];

            foreach ($type_name_struct as $name => $type_name) {
                if (\is_int($name)) {
                    // Integer key names are reserved for metadata in the future.
                    continue;
                }
                $parameter_name_type_map[$name] = $get_for_global_context($type_name) ?? self::$empty_instance;
            }

            $configurations[] = [
                'return_type' => $return_type,
                'parameter_name_type_map' => $parameter_name_type_map,
            ];

            $function_name =
                $function_name_original . '\'' . (++$alternate_id);
        }

        return $configurations;
    }

    /**
     * @return list<Type>
     * The list of simple types associated with this
     * union type. Keys are consecutive.
     */
    public function getTypeSet(): array
    {
        return $this->type_set;
    }

    /**
     * @return list<Type>
     * The list of simple types associated with this
     * union type. Keys are consecutive. Intersection types are flattened.
     */
    public function getUniqueFlattenedTypeSet(): array
    {
        if (!$this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type instanceof IntersectionType;
        })) {
            return $this->type_set;
        }
        $new_types = [];
        foreach ($this->type_set as $inner) {
            foreach ($inner instanceof IntersectionType ? $inner->getTypeParts() : [$inner] as $part) {
                if (!in_array($part, $new_types, true)) {
                    $new_types[] = $part;
                }
            }
        }
        return $new_types;
    }

    /**
     * @return bool true if this has a non-empty real type set.
     */
    public function hasRealTypeSet(): bool
    {
        return (bool)$this->real_type_set;
    }

    /**
     * @return list<Type>
     * The list of real simple types associated with this
     * union type. Keys are consecutive.
     *
     * If this is empty, the real union type is unknown
     */
    public function getRealTypeSet(): array
    {
        return $this->real_type_set;
    }

    /**
     * Add a type name to the list of types
     * @phan-pure
     */
    public function withType(Type $type): UnionType
    {
        // TODO: Figure out a better way to specify if involved types are real
        $type_set = $this->type_set;
        if (\count($type_set) === 0) {
            return $type->withErasedUnionTypes()->asPHPDocUnionType();
        }
        $new_type_set = self::addTypeToList($type_set, $type);
        if ($new_type_set === $type_set) {
            return $this->eraseRealTypeSetRecursively();
        }
        return new UnionType($new_type_set, true, []);
    }

    /**
     * Returns a new union type
     * which removes this type from the list of types,
     * keeping the keys in a consecutive order.
     *
     * Each type in $this->type_set occurs exactly once.
     * @phan-pure
     */
    public function withoutType(Type $type): UnionType
    {
        return UnionType::ofUnique(
            \array_values(array_diff($this->type_set, [$type])),
            \array_values(array_diff($this->real_type_set, [$type])),
        );
    }

    /**
     * @return bool
     * True if this union type contains the given named
     * type.
     */
    public function hasType(Type $type): bool
    {
        return \in_array($type, $this->type_set, true);
    }

    /**
     * Returns a union type with an empty real type set
     * @phan-pure
     * @suppress PhanUnreferencedPublicMethod
     */
    public function eraseRealTypeSet(): UnionType
    {
        if ($this->real_type_set) {
            if (\count($this->type_set) === 1) {
                foreach ($this->type_set as $type) {
                    return $type->asPHPDocUnionType();
                }
            }
            return new UnionType($this->type_set, true, []);
        }
        return $this;
    }

    /**
     * @var ?UnionType|?true this union type, with the real type set erased.
     *
     * True if this union type already has all real types erased, to make it possible to garbage collect this with cycle detection disabled.
     */
    private $with_erased_real_type_set = null;

    /**
     * Returns a union type with an empty real type set (including in elements of generic arrays, etc.)
     * @suppress PhanAccessReadOnlyProperty
     */
    public function eraseRealTypeSetRecursively(): UnionType
    {
        $with_erased_real_type_set = $this->with_erased_real_type_set;
        if (\is_null($with_erased_real_type_set)) {
            $this->with_erased_real_type_set = $with_erased_real_type_set = $this->computeEraseRealTypeSetRecursively();
        }
        if (\is_object($with_erased_real_type_set)) {
            return $with_erased_real_type_set;
        }
        return $this;
    }

    /** @return UnionType|true */
    private function computeEraseRealTypeSetRecursively() : UnionType|bool
    {
        $new_type_set = [];
        foreach ($this->type_set as $type) {
            $new_type_set[] = $type->withErasedUnionTypes();
        }
        if (!$this->real_type_set && $new_type_set === $this->type_set) {
            return $this;
        }
        return UnionType::of($new_type_set);
    }

    /**
     * Returns a union type which adds the given types to this type
     * @phan-pure
     */
    public function withUnionType(UnionType $union_type): UnionType
    {
        // Precondition: Both UnionTypes have lists of unique types.
        $type_set = $this->type_set;
        if (\count($type_set) === 0) {
            return $union_type->eraseRealTypeSetRecursively();
        }
        $other_type_set = $union_type->type_set;

        if (\count($other_type_set) === 0) {
            return $this->eraseRealTypeSetRecursively();
        }
        return UnionType::ofUnique(
            self::mergeUniqueTypes($type_set, $other_type_set),
            ($this->real_type_set && $union_type->real_type_set) ? self::mergeUniqueTypes($this->real_type_set, $union_type->real_type_set) : []
        );
    }

    /**
     * @return bool
     * True if this type has a type referencing the
     * class context in which it exists such as 'self'
     * or '$this'
     */
    public function hasSelfType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isSelfType()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if this union type has any types that are bool/false/true types
     */
    public function hasTypeInBoolFamily(): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type->isInBoolFamily();
        });
    }

    /**
     * Returns the types for which is_bool($x) would be true.
     *
     * @return UnionType
     * A UnionType with known bool types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod this is referenced dynamically in RedundantConditionCallPlugin
     */
    public function getTypesInBoolFamily(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return $type->isInBoolFamily();
        });
    }

    /**
     * Returns this union type after asserting is_bool($x)
     * @suppress PhanUnreferencedPublicMethod this is referenced dynamically in ConditionVisitor
     */
    public function boolTypes(): UnionType
    {
        return UnionType::of(
            self::filterTypesInBoolFamily($this->type_set),
            self::filterTypesInBoolFamily($this->real_type_set)
        )->asNormalizedTypes();
    }

    /**
     * @param Type[] $type_list
     * @return list<Type>
     */
    private static function filterTypesInBoolFamily(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            if ($type->isInBoolFamily()) {
                $result[] = $type->withIsNullable(false);
            } elseif ($type instanceof MixedType) {
                if ($type instanceof NonEmptyMixedType) {
                    $result[] = TrueType::instance(false);
                } else {
                    return [BoolType::instance(false)];
                }
            }
        }
        return $result ?: [BoolType::instance(false)];
    }

    /**
     * @param CodeBase $code_base
     * The code base to look up classes against
     *
     * @param bool $omit_missing
     * If the type is missing some type parameters expected by the class,
     * omit them in the result instead of returning empty union types.
     *
     * TODO: Defer resolving the template parameters until parse ends. Low priority.
     *
     * @return array<string,UnionType>
     * A map from template type identifiers to the UnionType
     * to replace it with
     */
    public function getTemplateParameterTypeMap(
        CodeBase $code_base,
        bool $omit_missing = false
    ): array {
        if ($this->isEmpty()) {
            return [];
        }

        /** @var array<string,UnionType> $map */
        $map = [];
        foreach ($this->type_set as $type) {
            foreach ($type->getTemplateParameterTypeMap($code_base, $omit_missing) as $name => $template_union_type) {
                // `Box<int>|Box<string>`: T is `int|string` (each type of the union may be the object)
                $old_union_type = $map[$name] ?? null;
                $map[$name] = $old_union_type ? $old_union_type->withUnionType($template_union_type) : $template_union_type;
            }
        }
        return $map;
    }


    /**
     * @param array<string,UnionType> $template_parameter_type_map
     * A map from template type identifiers to concrete types
     *
     * @return UnionType
     * This UnionType with any template types contained herein
     * mapped to concrete types defined in the given map.
     */
    public function withTemplateParameterTypeMap(
        array $template_parameter_type_map
    ): UnionType {
        if (!$template_parameter_type_map) {
            return $this;
        }
        $has_template = false;
        $concrete_type_list = [];
        foreach ($this->type_set as $type) {
            $new_union_type = $type->withTemplateParameterTypeMap($template_parameter_type_map);
            if ($new_union_type->isType($type)) {
                $concrete_type_list[] = $type;
            } else {
                $has_template = true;
                foreach ($new_union_type->getTypeSet() as $new_type) {
                    $concrete_type_list[] = $new_type;
                }
            }
        }

        if ($has_template && !$concrete_type_list && $this->real_type_set) {
            // Can't have an empty union type with a real type set
            $concrete_type_list = UnionType::typeSetFromString('mixed');
        }

        return $has_template ? UnionType::of($concrete_type_list, $this->real_type_set) : $this;
    }

    /**
     * Like withTemplateParameterTypeMap(), but if a template type that is a member of this union type has an unknown type
     * (empty in the map, e.g. inferred from an argument of an unknown type), the result is unknown (`mixed` with the real type, if any):
     * the remaining members are not the complete type. (`T|null` with an unknown `T` is not `null`)
     *
     * @param array<string,UnionType> $template_parameter_type_map
     * A map from template type identifiers to concrete types
     */
    public function withTemplateParameterTypeMapKeepingUnknownMembers(
        array $template_parameter_type_map
    ): UnionType {
        foreach ($this->type_set as $type) {
            if ($type instanceof TemplateType) {
                $mapped_type = $template_parameter_type_map[$type->getName()] ?? null;
                if ($mapped_type && $mapped_type->isEmpty()) {
                    // (As withTemplateParameterTypeMap() does when nothing is left: can't have an empty union type with a real type set)
                    return $this->real_type_set ? UnionType::of(UnionType::typeSetFromString('mixed'), $this->real_type_set) : UnionType::empty();
                }
            }
        }
        return $this->withTemplateParameterTypeMap($template_parameter_type_map);
    }

    /**
     * @return bool
     * True if this union type has any types that are template types
     * (e.g. true for the template type T, false for MyClass<T>)
     */
    public function hasTemplateType(): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return ($type instanceof TemplateType);
        });
    }

    /**
     * @return bool
     * True if this union type has any types that are template types
     * (e.g. true for the template type T, true for MyClass<T>, true for T[], false for \MyClass<\stdClass>)
     */
    public function hasTemplateTypeRecursive(): bool
    {
        // Inlined instead of hasTypeMatchingCallback() to avoid allocating a closure.
        // Method::checkForTemplateTypes() calls this once per parameter of every
        // method in the codebase, so the allocation is measurable.
        foreach ($this->type_set as $type) {
            if ($type->hasTemplateTypeRecursive()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return UnionType
     * Removes template types from this union type, e.g. converts T|\stdClass to \stdClass.
     * You probably don't want to use this method.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function withoutTemplateTypeRecursive(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return !$type->hasTemplateTypeRecursive();
        });
    }

    /**
     * Convert `\MyClass<T>` and `\MyClass<\OtherClass>` to just `\MyClass`.
     */
    public function eraseTemplatesRecursive(): UnionType
    {
        return $this->asMappedUnionType(static function (Type $type): Type {
            return $type->eraseTemplatesRecursive();
        });
    }

    /**
     * @return bool
     * True if this union type has any types that have generic
     * types
     */
    public function hasTemplateParameterTypes(): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type->hasTemplateParameterTypes();
        });
    }

    /**
     * @return bool
     * True if this type has a type referencing the
     * class context 'static' at the top level.
     */
    public function hasStaticType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof StaticType) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return UnionType
     * A new UnionType with any references to 'static' resolved
     * in the given context.
     */
    public function withStaticResolvedInContext(
        Context $context
    ): UnionType {

        // If the context isn't in a class scope,
        // there's nothing we can do
        if (!$context->isInClassScope()) {
            return $this;
        }
        if ($this->isStaticResolutionNoOp()) {
            // Same result as mapping every type to itself below, without allocating a closure.
            return $this;
        }
        return $this->asMappedUnionType(static function (Type $type) use ($context): Type {
            return $type->withStaticResolvedInContext($context);
        });
    }

    /**
     * Returns true if withStaticResolvedInContext() returns $this for every Context,
     * i.e. if every type in this union type (and its real type set) is a static resolution no-op.
     *
     * @see Type::isStaticResolutionNoOp()
     * @suppress PhanAccessReadOnlyProperty this lazily caches a pure function of the immutable type sets
     */
    public function isStaticResolutionNoOp(): bool
    {
        return $this->is_static_resolution_no_op ??= $this->computeIsStaticResolutionNoOp();
    }

    /** @var ?bool the cached result of isStaticResolutionNoOp() (the type sets are immutable) */
    private $is_static_resolution_no_op = null;

    private function computeIsStaticResolutionNoOp(): bool
    {
        foreach ($this->type_set as $type) {
            if (!$type->isStaticResolutionNoOp()) {
                return false;
            }
        }
        foreach ($this->real_type_set as $type) {
            if (!$type->isStaticResolutionNoOp()) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return UnionType
     * A new UnionType with any references to 'static' resolved
     * to the given type.
     */
    public function withStaticResolvedTo(Type $static_type): UnionType
    {
        return $this->asMappedUnionType(static function (Type $type) use ($static_type): Type {
            return $type->withStaticResolvedTo($static_type);
        });
    }

    /**
     * @return UnionType
     * A new UnionType with any references to 'static' resolved
     * in the given function or method's context.
     */
    public function withStaticResolvedInFunctionLike(
        FunctionInterface $function
    ): UnionType {
        if ($this->isStaticResolutionNoOp()) {
            // withStaticResolvedInContext() would return $this, so skip creating the Context and Scope.
            return $this;
        }
        $context = $function->getContext();
        if ($function instanceof Method) {
            // `self` is the class that declares the method: resolve it before `static`, which is the class after inheritance.
            $self_resolved = $this->withSelfResolvedInContext($function->getSelfContext());
            if ($self_resolved !== $this) {
                return $self_resolved->withStaticResolvedInFunctionLike($function);
            }
            // Gets the context of the method *after* inheritance
            $context = $context->withScope(new class ($function->getClassFQSEN()) extends Scope {
                /** @var FullyQualifiedClassName the name being resolved */
                private $class_fqsen;
                public function __construct(FullyQualifiedClassName $fqsen)
                {
                    $this->class_fqsen = $fqsen;
                }

                /**
                 * @override
                 */
                public function isInClassScope(): bool
                {
                    return true;
                }

                /**
                 * @override
                 */
                public function getClassFQSEN(): FullyQualifiedClassName
                {
                    return $this->class_fqsen;
                }
            });
        }
        return $this->withStaticResolvedInContext($context);
    }

    /**
     * @return UnionType
     * A new UnionType with any references to 'self' (but not 'static') resolved
     * in the given context.
     */
    public function withSelfResolvedInContext(
        Context $context
    ): UnionType {
        // If the context isn't in a class scope, or if it has neither 'self' nor 'static' anywhere,
        // there's nothing we can do
        if (!$context->isInClassScope() || $this->isStaticResolutionNoOp()) {
            return $this;
        }

        // Also where 'self' is nested in a type, e.g. array<self> or Closure(self):static
        return $this->asMappedUnionType(static function (Type $type) use ($context): Type {
            return $type->withSelfResolvedInContext($context);
        });
    }

    /**
     * @return UnionType
     * A new UnionType *plus* any references to 'self' (but not 'static') resolved
     * in the given context.
     */
    public function withAddedClassForResolvedSelf(
        Context $context
    ): UnionType {
        // If the context isn't in a class scope, or if it doesn't have 'self',
        // there's nothing we can do
        if (!$context->isInClassScope() || !$this->hasSelfType()) {
            return $this;
        }

        $is_nullable = $this->containsNullable();
        $resolved_type = $context->getClassFQSEN()->asType()->withIsNullable($is_nullable);
        return UnionType::of(
            \array_merge($this->type_set, [$resolved_type]),
            $this->real_type_set
        );
    }

    /**
     * @return bool
     * True if and only if this UnionType contains
     * the given type and no others.
     */
    public function isType(Type $type): bool
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return false;
        }

        foreach ($type_set as $only_type) {
            return $only_type === $type;
        }
        return false;
    }

    /**
     * @return bool
     * True if this UnionType is exclusively native
     * types
     */
    public function isNativeType(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type->isNativeType();
        });
    }

    /**
     * isEqualTo() and isIdenticalTo() compare type sets with in_array() up to this size,
     * which is faster than building a hash set of spl_object_id() for small sets.
     */
    private const MAX_TYPE_SET_SIZE_FOR_LINEAR_SEARCH = 32;

    /**
     * @return bool
     * True iff this union contains the exact set of types
     * represented in the given union type.
     *
     * This does not check real types.
     */
    public function isEqualTo(UnionType $union_type): bool
    {
        if ($this === $union_type) {
            // true about half the time.
            return true;
        }
        $type_set = $this->type_set;
        $other_type_set = $union_type->type_set;
        $n = \count($type_set);
        if ($n !== \count($other_type_set)) {
            return false;
        }
        if ($n <= self::MAX_TYPE_SET_SIZE_FOR_LINEAR_SEARCH) {
            foreach ($type_set as $type) {
                if (!\in_array($type, $other_type_set, true)) {
                    return false;
                }
            }
        } else {
            // Use O(n) hash-based lookup instead of O(n^2) in_array for larger type sets
            $other_set_ids = [];
            foreach ($other_type_set as $type) {
                $other_set_ids[\spl_object_id($type)] = true;
            }
            foreach ($type_set as $type) {
                if (!isset($other_set_ids[\spl_object_id($type)])) {
                    return false;
                }
            }
        }
        return !$this->isPossiblyUndefined() && !$union_type->isPossiblyUndefined();
    }

    /**
     * @return bool
     * True iff this union contains the exact set of types
     * represented in the given union type.
     *
     * This checks real types.
     */
    public function isIdenticalTo(UnionType $union_type): bool
    {
        if ($this === $union_type) {
            // true about half the time.
            return true;
        }
        $type_set = $this->type_set;
        $other_type_set = $union_type->type_set;
        $n = \count($type_set);
        if ($n !== \count($other_type_set)) {
            return false;
        }
        if ($n <= self::MAX_TYPE_SET_SIZE_FOR_LINEAR_SEARCH) {
            foreach ($type_set as $type) {
                if (!\in_array($type, $other_type_set, true)) {
                    return false;
                }
            }
        } else {
            // Use O(n) hash-based lookup instead of O(n^2) in_array for larger type sets
            $other_set_ids = [];
            foreach ($other_type_set as $type) {
                $other_set_ids[\spl_object_id($type)] = true;
            }
            foreach ($type_set as $type) {
                if (!isset($other_set_ids[\spl_object_id($type)])) {
                    return false;
                }
            }
        }
        $real_type_set = $this->real_type_set;
        $other_real_type_set = $union_type->real_type_set;
        $n = \count($real_type_set);
        if ($n !== \count($other_real_type_set)) {
            return false;
        }
        if ($n <= self::MAX_TYPE_SET_SIZE_FOR_LINEAR_SEARCH) {
            foreach ($real_type_set as $type) {
                if (!\in_array($type, $other_real_type_set, true)) {
                    return false;
                }
            }
        } else {
            // Also optimize the real type set comparison
            $other_real_set_ids = [];
            foreach ($other_real_type_set as $type) {
                $other_real_set_ids[\spl_object_id($type)] = true;
            }
            foreach ($real_type_set as $type) {
                if (!isset($other_real_set_ids[\spl_object_id($type)])) {
                    return false;
                }
            }
        }
        return !$this->isPossiblyUndefined() && !$union_type->isPossiblyUndefined();
    }

    /**
     * @return bool
     * True iff this union contains a type that's also in
     * the other union type.
     *
     * This does not check real types.
     */
    public function hasCommonType(UnionType $union_type): bool
    {
        $other_type_set = $union_type->type_set;
        if (\count($other_type_set) > 4 && \count($this->type_set) > 4) {
            return $this->hasCommonTypeSetCheck($other_type_set);
        }
        foreach ($this->type_set as $type) {
            if (\in_array($type, $other_type_set, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if $this->type_set and $other_type_list have any types in common.
     * For two union types with 10 types, this takes at most 20 operations instead of 100 operations.
     *
     * @param list<Type> $other_type_list
     */
    private function hasCommonTypeSetCheck(array $other_type_list): bool
    {
        $type_set = [];
        // Avoid worst-case quadratic runtime
        foreach ($this->type_set as $type) {
            $type_set[\spl_object_id($type)] = true;
        }
        foreach ($other_type_list as $type) {
            if (\array_key_exists(\spl_object_id($type), $type_set)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return UnionType this union type without the subclasses/sub-types of $object_type
     */
    public function withoutSubclassesOf(CodeBase $code_base, Type $object_type): UnionType
    {
        return UnionType::of(
            self::typesWithoutSubclassesOf($code_base, $this->type_set, $object_type),
            self::typesWithoutSubclassesOf($code_base, $this->real_type_set, $object_type)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> the subset of types in $type_set excluding the subclasses/sub-types of $object_type
     */
    public static function typesWithoutSubclassesOf(CodeBase $code_base, array $type_set, Type $object_type): array
    {
        $is_nullable = false;
        $new_type_set = [];

        foreach ($type_set as $type) {
            if ($type->isNullableLabeled()) {
                $is_nullable = true;
            }
            if ($type->withIsNullable(false)->isSubclassOf($object_type, $code_base)) {
                continue;
            }
            $new_type_set[] = $type;
        }
        if (!$is_nullable) {
            return $new_type_set;
        }
        if (!$new_type_set) {
            // There was a null somewhere in the old union type.
            return [NullType::instance(false)];
        }
        foreach ($new_type_set as $i => $type) {
            $new_type_set[$i] = $type->withIsNullable(true);
        }
        return $new_type_set;
    }

    /**
     * @return bool - True if not empty and at least one type is NullType or nullable.
     */
    public function containsNullable(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool - True if a type other than null, void and mixed is marked with `?` (`?string`, but not `string|null`)
     */
    public function hasTypeMarkedNullable(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullableLabeled() && !($type instanceof NullType || $type instanceof VoidType || $type instanceof MixedType)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool - True if not empty and at least one type is NullType or VoidType or marked with `?`
     * (same as containsNullable but excludes mixed)
     */
    public function containsNullableLabeled(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullableLabeled()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool - True if not empty and at least one type is NullType or nullable.
     *
     * To reduce false positives for unknown array element types (etc.),
     * this distinguishes between the phpdoc types ?mixed and mixed,
     * even though both can contain false.
     */
    public function containsNonMixedNullable(): bool
    {
        return $this->containsNullableLabeled();
    }

    /**
     * @return bool - True if empty or at least one type is NullType or nullable.
     * e.g. true for `?int`, `int|null`, or ``
     */
    public function containsNullableOrIsEmpty(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullable()) {
                return true;
            }
        }
        return \count($this->type_set) === 0;
    }

    /**
     * @return bool - True if not empty and at least one type is NullType or mixed.
     * TODO deprecate and remove
     */
    public function containsNullableOrMixed(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool - True if not empty, not possibly undefined, and at least one type is NullType or nullable.
     */
    public function containsNullableOrUndefined(): bool
    {
        return $this->containsNullable();
    }

    /**
     * Returns true if is_null(expr) is unconditionally true for this type
     */
    public function isNull(): bool
    {
        foreach ($this->type_set as $type) {
            if (!($type instanceof NullType) && !($type instanceof VoidType)) {
                return false;
            }
        }
        return \count($this->type_set) !== 0;
    }

    /**
     * Returns true if !isset(expr) is unconditionally true for the real types
     */
    public function isRealTypeNullOrUndefined(): bool
    {
        foreach ($this->real_type_set as $type) {
            if (!($type instanceof NullType) && !($type instanceof VoidType)) {
                return false;
            }
        }
        return \count($this->type_set) !== 0;
    }

    /**
     * @return UnionType a clone of this that does not include null,
     *                   and has the non-null equivalents of any nullable types in this UnionType
     */
    public function nonNullableClone(): UnionType
    {
        return self::of(
            self::toNonNullableTypeList($this->type_set),
            self::toNonNullableTypeList($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_list
     * @return list<Type> a list of non-nullable types that may contain duplicates.
     */
    private static function toNonNullableTypeList(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            if (!$type->isNullable()) {
                $result[] = $type;
                continue;
            }
            if ($type instanceof NullType || $type instanceof VoidType) {
                continue;
            }

            $result[] = $type->withIsNullable(false);
        }
        return $result ?: UnionType::typeSetFromString('non-null-mixed');
    }


    /**
     * @return UnionType a clone of this that has the nullable equivalents of any types in this UnionType
     * (e.g. returns '?T|?false' for 'T|false')
     */
    public function nullableClone(): UnionType
    {
        return self::of(
            self::toNullableTypeList($this->type_set),
            self::toNullableTypeList($this->real_type_set)
        );
    }

    /**
     * This can be used to handle the fact that the real types might be nullable to avoid false positives in redundant condition detection (e.g. accessing an array offset)
     */
    public function withNullableRealTypes(): UnionType
    {
        if (!$this->real_type_set) {
            return $this;
        }
        $real_type_set = self::toNullableTypeList($this->real_type_set);
        if ($real_type_set === $this->real_type_set) {
            return $this;
        }
        return self::of($this->type_set, $real_type_set);
    }

    /**
     * @param Type[] $type_list
     * @return list<Type> a list of nullable types that may contain duplicates.
     */
    private static function toNullableTypeList(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            if ($type->isNullableLabeled()) {
                $result[] = $type;
            } else {
                $result[] = $type->withIsNullable(true);
            }
        }
        return $result;
    }

    /**
     * Analogous to Type->withIsNullable()
     * @suppress PhanUnreferencedPublicMethod
     * @see self::nullableClone()
     * @see self::nonNullableClone()
     */
    public function withIsNullable(bool $is_nullable): UnionType
    {
        return $is_nullable ? $this->nullableClone() : $this->nonNullableClone();
    }

    /**
     * @return bool - True if type set is not empty and at least one type is NullType or nullable or FalseType or BoolType.
     * (I.e. the type is always falsey, or both sometimes falsey with a non-falsey type it can be narrowed down to)
     */
    public function containsFalsey(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isPossiblyFalsey()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return UnionType a clone of this with any falsey types (null, false, falsey int/string literals, etc.) removed.
     */
    public function nonFalseyClone(): UnionType
    {
        return UnionType::of(
            self::toNonFalseyTypeSet($this->type_set),
            self::toNonFalseyTypeSet($this->real_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> which may contain duplicates
     */
    private static function toNonFalseyTypeSet(array $type_set): array
    {
        $result = [];
        foreach ($type_set as $type) {
            if (!$type->isPossiblyFalsey()) {
                $result[] = $type;
                continue;
            }
            if ($type->isAlwaysFalsey()) {
                // don't add null/false to the resulting type
                continue;
            }

            // add non-nullable equivalents, and replace BoolType with non-nullable TrueType
            $result[] = $type->asNonFalseyType();
        }
        // TODO: Preserve real types
        if ($result) {
            return $result;
        }
        static $non_empty_mixed = null;
        return $non_empty_mixed ?? ($non_empty_mixed = UnionType::typeSetFromString('non-empty-mixed'));
    }

    /**
     * @return bool - True if type set is not empty and at least one type is possibly truthy.
     */
    public function containsTruthy(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isPossiblyTruthy()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if this contains at least one IntType or LiteralIntType
     */
    public function hasIntType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof IntType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if this contains at least one non-null IntType or LiteralIntType
     */
    public function hasNonNullIntType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof IntType && !$type->isNullable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if this type's real type set is exclusively non-null float types and is non-empty
     */
    public function isExclusivelyRealFloatTypes(): bool
    {
        foreach ($this->real_type_set as $type) {
            if (!($type instanceof FloatType) || $type->isNullable()) {
                return false;
            }
        }
        return \count($this->real_type_set) > 0;
    }

    /**
     * Returns true if this is exclusively non-null IntType or LiteralIntType
     */
    public function isNonNullIntType(): bool
    {
        if (\count($this->type_set) === 0) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!($type instanceof IntType) || $type->isNullable()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if this is exclusively IntType or LiteralIntType or NullType
     */
    public function isIntTypeOrNull(): bool
    {
        if (\count($this->type_set) === 0) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!($type instanceof IntType) && !($type instanceof NullType)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if this is exclusively non-null IntType or LiteralIntType or FloatType or LiteralFloatType
     */
    public function isNonNullIntOrFloatType(): bool
    {
        if (\count($this->type_set) === 0) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!($type instanceof IntType || $type instanceof FloatType) || $type->isNullable()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if this is exclusively non-null IntType or FloatType or subclasses
     */
    public function isNonNullNumberType(): bool
    {
        // TODO: This duplicates isNonNullIntOrFloatType
        if (\count($this->type_set) === 0) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!($type instanceof IntType || $type instanceof FloatType) || $type->isNullable()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if this contains at least one StringType or LiteralStringType
     */
    public function hasStringType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof StringType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if this contains at least one non-null StringType or LiteralStringType
     */
    public function hasNonNullStringType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof StringType && !$type->isNullable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if this is exclusively non-null StringType or LiteralStringType
     */
    public function isNonNullStringType(): bool
    {
        if (\count($this->type_set) === 0) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!($type instanceof StringType) || $type->isNullable()) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return bool if this contains at least one literal int/float/string type (e.g. `'myString'|false`)
     */
    public function hasLiterals(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof LiteralTypeInterface) {
                $value = $type->getValue();
                if (!\is_null($value) && !\is_bool($value)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return UnionType result of converting literal int/string types to the non-literal equivalents
     * (e.g. converts `'myString'|false` to `string|false`)
     */
    public function asNonLiteralType(): UnionType
    {
        if (!$this->hasLiterals()) {
            return $this;
        }
        // Could use asMappedUnionType but this may be frequently called
        $new_types = [];
        foreach ($this->type_set as $type) {
            $new_types[] = $type->asNonLiteralType();
        }
        $new_real_types = [];
        foreach ($this->real_type_set as $type) {
            $new_real_types[] = $type->asNonLiteralType();
        }
        return UnionType::of($new_types, $new_real_types);
    }

    /**
     * @return UnionType result of removing truthy types from this value
     * (e.g. converts `0|1|bool|\stdClass` to `0|false`)
     * (e.g. converts `?\stdClass` to `null`)
     */
    public function nonTruthyClone(): UnionType
    {
        return UnionType::of(
            self::toNonTruthyTypeSet($this->type_set),
            self::toNonTruthyTypeSet($this->real_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function toNonTruthyTypeSet(array $type_set): array
    {
        $result = [];
        $has_mixed = false;
        foreach ($type_set as $type) {
            if (!$type->isPossiblyTruthy()) {
                $result[] = $type;
                continue;
            }
            if ($type->isAlwaysTruthy()) {
                // don't add null/false to the resulting type
                continue;
            }

            // Special handling for MixedType - it could be any falsey value
            if ($type instanceof Type\MixedType && !($type instanceof Type\NonEmptyMixedType || $type instanceof Type\NonNullMixedType)) {
                // For mixed type, we can't narrow it down to a single falsey type
                // We need to preserve that it could be any falsey value
                // Don't return a mixed type, return all possible falsey types
                if (!$has_mixed) {
                    $has_mixed = true;
                    // Build the falsey types manually to avoid static initialization issues
                    // that can cause problems with PHPUnit's global state isolation
                    $result[] = NullType::instance(false);
                    $result[] = FalseType::instance(false);
                    $result[] = LiteralIntType::instanceForValue(0, false);
                    $result[] = LiteralStringType::instanceForValue('', false);
                    $result[] = LiteralStringType::instanceForValue('0', false);
                    $result[] = LiteralFloatType::instanceForValue(0.0, false);
                    $result[] = ArrayShapeType::empty(false);
                }
                continue;
            }

            // add non-nullable equivalents, and replace BoolType with non-nullable TrueType
            $result[] = $type->asNonTruthyType();
        }
        return $result;
    }

    /**
     * @return bool - True if type set is not empty and at least one type is BoolType or FalseType
     */
    public function containsFalse(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isPossiblyFalse()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool - True if type set is not empty and at least one type is BoolType or TrueType
     */
    public function containsTrue(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isPossiblyTrue()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return UnionType result of removing false from this value
     * (e.g. converts `0|1|bool|\stdClass` to `0|1|true|\stdClass`)
     */
    public function nonFalseClone(): UnionType
    {
        $builder = new UnionTypeBuilder();
        $did_change = false;
        foreach ($this->type_set as $type) {
            if (!$type->isPossiblyFalse()) {
                $builder->addType($type);
                continue;
            }
            $did_change = true;
            if ($type->isAlwaysFalse()) {
                // don't add null/false to the resulting type
                continue;
            }

            // add non-nullable equivalents, and replace BoolType with non-nullable TrueType
            $builder->addType($type->asNonFalseType());
        }
        return $did_change ? $builder->getPHPDocUnionType() : $this;
    }

    /**
     * @return UnionType result of removing true from this value
     * (e.g. converts `0|1|bool|\stdClass` to `0|1|false|\stdClass`)
     */
    public function nonTrueClone(): UnionType
    {
        $builder = new UnionTypeBuilder();
        $did_change = false;
        foreach ($this->type_set as $type) {
            if (!$type->isPossiblyTrue()) {
                $builder->addType($type);
                continue;
            }
            $did_change = true;
            if ($type->isAlwaysTrue()) {
                // don't add null/false to the resulting type
                continue;
            }

            // add non-nullable equivalents, and replace BoolType with non-nullable TrueType
            $builder->addType($type->asNonTrueType());
        }
        return $did_change ? $builder->getPHPDocUnionType() : $this;
    }

    /**
     * @param UnionType $union_type
     * A union type to compare against
     *
     * @param Context $context
     * The context in which this type exists.
     *
     * @param CodeBase $code_base
     * The code base in which both this and the given union
     * types exist.
     *
     * @return bool
     * True if each type within this union type can cast
     * to the given union type.
     */
    // Currently unused and buggy, commenting this out.
    /**
    public function isExclusivelyNarrowedFormOrEquivalentTo(
        UnionType $union_type,
        Context $context,
        CodeBase $code_base
    ) : bool {

        // Special rule: anything can cast to nothing
        // and nothing can cast to anything
        if ($union_type->isEmpty() || $this->isEmpty()) {
            return true;
        }

        // Check to see if the types are equivalent
        if ($this->isEqualTo($union_type)) {
            return true;
        }
        // TODO: Allow casting MyClass<TemplateType> to MyClass (Without the template?)

        // Resolve 'static' for the given context to
        // determine what's actually being referred
        // to in concrete terms.
        $other_resolved_type =
            $union_type->withStaticResolvedInContext($context);
        $other_resolved_type_set = $other_resolved_type->type_set;

        // Convert this type to a set of resolved types to iterate over.
        $this_resolved_type_set =
            $this->withStaticResolvedInContext($context)->type_set;

        // Convert this type to an array of resolved
        // types.
        $type_set =
            $this->withStaticResolvedInContext($context)
            ->getTypeSet();
        // TODO: Need to resolve expanded union types (parents, interfaces) of classes *before* this is called.

        // Test to see if every single type in this union
        // type can cast to the given union type.
        foreach ($this_resolved_type_set as $type) {
            // First check if this contains the type as an optimization.
            if ($other_resolved_type_set->offsetExists($type)) {
                continue;
            }
            $expanded_types = $type->asExpandedTypes($code_base);
            if ($other_resolved_type->canCastToUnionType(
                $expanded_types
            )) {
                continue;
            }
        }
        return true;
    }
     */

    // TODO: Callers should call withStaticResolvedInContext?
    public function isExclusivelyNarrowedFormOf(CodeBase $code_base, UnionType $other): bool
    {
        if ($other->isEmpty()) {
            return true;
        }
        if ($this->isEmpty() || $this->hasMixedTypeStrict()) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!$type->asPHPDocUnionType()->canStrictCastToUnionType($code_base, $other)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param Type[] $type_list
     * A list of types
     *
     * @return bool
     * True if this union type contains any of the given
     * named types
     */
    public function hasAnyType(array $type_list): bool
    {
        $type_set = $this->type_set;
        if (\count($type_set) === 0) {
            return false;
        }
        foreach ($type_list as $type) {
            if (\in_array($type, $type_set, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if this type has any subtype of the `iterable` type (e.g. `Traversable`, `Array`).
     */
    public function hasIterable(CodeBase $code_base): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type) use ($code_base): bool {
            return $type->isIterable($code_base);
        });
    }

    /**
     * Returns this union type after asserting is_iterable($x).
     *
     * @return UnionType
     * A UnionType with known iterable types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function iterableTypesStrictCast(CodeBase $code_base): UnionType
    {
        return UnionType::of(
            self::castToIterableTypesStrict($code_base, $this->type_set, false),
            self::castToIterableTypesStrict($code_base, $this->real_type_set, false)
        );
    }

    /**
     * Similar to iterableTypesStrictCast, but also
     * casts callable-object and object to Traversable.
     * TODO: Could check if classes are final.
     */
    public function iterableTypesStrictCastAssumeTraversable(CodeBase $code_base): UnionType
    {
        return UnionType::of(
            self::castToIterableTypesStrict($code_base, $this->type_set, true),
            self::castToIterableTypesStrict($code_base, $this->real_type_set, true)
        );
    }

    /**
     * Casts the type list to non-null iterables and sub-types of iterable.
     * Preserve classes implementing Traversable.
     * @param Type[] $type_list
     * @return list<Type>
     */
    private static function castToIterableTypesStrict(CodeBase $code_base, array $type_list, bool $object_to_traversable): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $new_type = $type->asIterable($code_base);
            if ($new_type) {
                $result[] = $new_type;
            } elseif ($type instanceof MixedType) {
                // mixed (or non-null-mixed) can be any iterable, e.g. `array{}|non-null-mixed` is `array{}|iterable`
                $result[] = IterableType::instance(false);
            } elseif ($object_to_traversable && $type->isPossiblyObject()) {
                $result[] = Type::traversableInstance();
            }
        }
        return $result ?: [IterableType::instance(false)];
    }

    /**
     * @return int
     * The number of types in this union type
     */
    public function typeCount(): int
    {
        return \count($this->type_set);
    }

    /**
     * @return bool
     * True if this Union has no types
     */
    public function isEmpty(): bool
    {
        return \count($this->type_set) === 0;
    }

    /**
     * @return bool
     * True if this Union has no types or is the mixed type
     */
    public function isEmptyOrMixed(): bool
    {
        foreach ($this->type_set as $type) {
            if (!$type instanceof MixedType) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param UnionType $target
     * The type we'd like to see if this type can cast
     * to
     *
     * @param CodeBase $code_base
     * The code base used to expand types
     *
     * @return bool
     * Test to see if this type can be cast to the
     * given type after expanding both union types
     * to include all ancestor types
     *
     * TODO: ensure that this is only called after the parse phase is over.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function canCastToExpandedUnionType(
        UnionType $target,
        CodeBase $code_base
    ): bool {

        $target_expanded = $target->asExpandedTypes($code_base);

        return $this->canCastToUnionType($target_expanded, $code_base);
    }

    /**
     * Check if a class with templates can be cast to another class with templates
     * At least one of the source or target is expected to have templates when this is called.
     *
     * This allows casting Some<\MyClass> to cast to Option<\MyClass>, but not Option<\UnrelatedClass>
     */
    public function canCastToUnionType(
        UnionType $target,
        CodeBase $code_base
    ): bool {
        // Fast-track most common cases first
        $type_set = $this->type_set;
        // If either type is unknown, we can't call it
        // a success
        if (\count($type_set) === 0) {
            return true;
        }
        $target_type_set = $target->type_set;
        if (\count($target_type_set) === 0) {
            return true;
        }
        $target = $target->asNormalizedTypes();

        // T overlaps with T, a future call to Type->canCastToType will pass.
        if ($this->hasCommonType($target)) {
            return true;
        }
        static $float_type;
        static $int_type;
        static $mixed_type;
        static $null_type;
        if ($null_type === null) {
            $int_type   = IntType::instance(false);
            $float_type = FloatType::instance(false);
            $mixed_type = MixedType::instance(false);
            $null_type  = NullType::instance(false);
        }

        if (Config::get_null_casts_as_any_type()) {
            // null <-> null
            if ($this->isType($null_type)
                || $target->isType($null_type)
            ) {
                return true;
            }
        } else {
            // If null_casts_as_any_type isn't set, then try the other two fallbacks.
            if (Config::get_null_casts_as_array() && $this->isType($null_type) && $target->hasArrayLike($code_base)) {
                return true;
            } elseif (Config::get_array_casts_as_null() && $target->isType($null_type) && $this->hasArrayLike($code_base)) {
                return true;
            }
        }

        // mixed <-> mixed
        if (\in_array($mixed_type, $type_set, true)
            || \in_array($mixed_type, $target_type_set, true)
        ) {
            return true;
        }

        // int -> float
        if (\in_array($int_type, $type_set, true)
            && \in_array($float_type, $target_type_set, true)
        ) {
            return true;
        }

        // Check conversion on the cross product of all
        // type combinations and see if any can cast to
        // any.
        foreach ($type_set as $source_type) {
            if ($source_type->canCastToAnyTypeInSet($target_type_set, $code_base)) {
                return true;
            }
        }

        // Allow casting ?T to T|null for any type T. Check if null is part of this type first.
        if (\in_array($null_type, $target_type_set, true)) {
            foreach ($type_set as $source_type) {
                // Only redo this check for the nullable types, we already failed the checks for non-nullable types.
                if ($source_type->isNullable()) {
                    // TODO: Add unit tests of nullable templates
                    return $source_type->withIsNullable(false)->canCastToAnyTypeInSet($target_type_set, $code_base);
                }
            }
        }

        // Only if no source types can be cast to any target
        // types do we say that we cannot perform the cast
        return false;
    }

    /**
     * @param UnionType $target
     * A type to check to see if this can cast to it
     *
     * @return bool
     * True if this type is allowed to cast to the given type
     * (intended to ignore any permissive config settings, such as null_casts_as_any_type)
     * i.e. int->float is allowed  while float->int is not.
     */
    public function canCastToUnionTypeWithoutConfig(UnionType $target, CodeBase $code_base): bool
    {
        // Fast-track most common cases first
        $type_set = $this->type_set;
        // If either type is unknown, we can't call it
        // a success
        if (\count($type_set) === 0) {
            return true;
        }
        $target_type_set = $target->type_set;
        if (\count($target_type_set) === 0) {
            return true;
        }

        // T overlaps with T, a future call to Type->canCastToType will pass.
        $target = $target->asNormalizedTypes();
        if ($this->hasCommonType($target)) {
            return true;
        }

        static $float_type;
        static $int_type;
        static $mixed_type;
        static $null_type;
        if ($null_type === null) {
            $int_type   = IntType::instance(false);
            $float_type = FloatType::instance(false);
            $mixed_type = MixedType::instance(false);
            $null_type  = NullType::instance(false);
        }

        // mixed <-> mixed
        if (\in_array($mixed_type, $type_set, true)
            || \in_array($mixed_type, $target_type_set, true)
        ) {
            return true;
        }

        // int -> float
        if (\in_array($int_type, $type_set, true)
            && \in_array($float_type, $target_type_set, true)
        ) {
            return true;
        }

        // Check conversion on the cross product of all
        // type combinations and see if any can cast to
        // any.
        foreach ($type_set as $source_type) {
            if ($source_type->canCastToAnyTypeInSetWithoutConfig($target_type_set, $code_base)) {
                return true;
            }
        }

        // Allow casting ?T to T|null for any type T. Check if null is part of this type first.
        if (\in_array($null_type, $target_type_set, true)) {
            foreach ($type_set as $source_type) {
                // Only redo this check for the nullable types, we already failed the checks for non-nullable types.
                if ($source_type->isNullable()) {
                    if ($source_type->withIsNullable(false)->canCastToAnyTypeInSetWithoutConfig($target_type_set, $code_base)) {
                        return true;
                    }
                }
            }
        }

        // Only if no source types can be cast to any target
        // types do we say that we cannot perform the cast
        return false;
    }

    /**
     * Precondition: $this->canCastToUnionType() is false.
     *
     * This tells us if it would have succeeded if the source type was not nullable.
     *
     * @internal
     */
    public function canCastToUnionTypeIfNonNull(UnionType $target, CodeBase $code_base): bool
    {
        $non_null = $this->nonNullableClone();
        if ($non_null === $this) {
            // This wasn't nullable in the first place
            return false;
        }
        if ($non_null->isEmpty()) {
            // This was exclusively null - It should be a full TypeMismatch
            return false;
        }
        return $non_null->canCastToUnionType($target, $code_base);
    }

    /**
     * Checks if any type in this union type can strictly cast to the other type
     *
     * E.g. allows ?T|Other -> T, null|Other -> ?T, ?T -> ?Other
     * Does not allow ?T -> Other, etc.
     *
     * @param bool $allow_casting
     * If true, allow non-identical types to cast to other types if that would be permitted by casting rules for param/return types
     * (e.g. int -> float)
     */
    public function canAnyTypeStrictCastToUnionType(CodeBase $code_base, UnionType $target, bool $allow_casting = true): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof IntType && !$allow_casting) {
                if (!$target->hasTypeMatchingCallback(static function (Type $type): bool {
                    return $type instanceof IntType || $type instanceof MixedType;
                })
                ) {
                    continue;
                }
            }
            if ($type->asPHPDocUnionType()->canStrictCastToUnionType($code_base, $target)) {
                return true;
            }
        }
        return \count($this->type_set) === 0 || ($this->containsNullable() && $target->containsNullable());
    }

    /**
     * @param UnionType $target
     * A type to check to see if this has subtypes of.
     *
     * @return bool
     * True if this type contains subtypes of the other type
     *
     * i.e. array -> iterable is allowed, but iterable -> array is not
     * i.e. MyClass -> mixed is allowed, but mixed -> MyClass is not
     *
     */
    public function hasSubtypeOf(UnionType $target, CodeBase $code_base): bool
    {
        // Fast-track most common cases first
        $type_set = $this->type_set;
        // If either type is unknown, we can't call it
        // a success
        if (\count($type_set) === 0) {
            return true;
        }
        $target_type_set = $target->type_set;
        if (\count($target_type_set) === 0) {
            return true;
        }

        // T overlaps with T, a future call to Type->canCastToType will pass.
        $target = $target->asNormalizedTypes();
        if ($this->hasCommonType($target)) {
            return true;
        }

        static $float_type;
        static $int_type;
        static $mixed_type;
        static $null_type;
        if ($null_type === null) {
            $int_type   = IntType::instance(false);
            $float_type = FloatType::instance(false);
            $mixed_type = MixedType::instance(false);
            $null_type  = NullType::instance(false);
        }

        // any -> mixed
        if (\in_array($mixed_type, $target_type_set, true)) {
            return true;
        }

        // int -> float
        // TODO: This should go in IntType->isSubtypeOf?
        if (\in_array($int_type, $type_set, true)
            && \in_array($float_type, $target_type_set, true)
        ) {
            return true;
        }

        // Check conversion on the cross product of all
        // type combinations and see if any can cast to
        // any.
        foreach ($type_set as $source_type) {
            if ($source_type->isSubtypeOfAnyTypeInSet($target_type_set, $code_base)) {
                return true;
            }
        }

        // Allow casting ?T to T|null for any type T. Check if null is part of this type first.
        if (\in_array($null_type, $target_type_set, true)) {
            foreach ($type_set as $source_type) {
                // Only redo this check for the nullable types, we already failed the checks for non-nullable types.
                if ($source_type->isNullable()) {
                    if ($source_type->withIsNullable(false)->isSubtypeOfAnyTypeInSet($target_type_set, $code_base)) {
                        return true;
                    }
                }
            }
        }

        // Only if no source types can be cast to any target
        // types do we say that we cannot perform the cast
        return false;
    }

    /**
     * Checks if any type in this union type weakly overlaps with other types
     *
     * E.g. allows `1 <= 2`, `null == false`, ?T -> ?Other, etc.
     * Does not allow ?T -> Other, etc.
     *
     * NOTE: callers should check that
     */
    protected function canAnyTypeWeakOverlapUnionType(UnionType $target, CodeBase $code_base): bool
    {
        foreach ($this->type_set as $type) {
            foreach ($target->type_set as $other_type) {
                if ($type->weaklyOverlaps($other_type, $code_base)) {
                    return true;
                }
            }
        }
        return \count($this->type_set) === 0 || ($this->containsNullable() && $target->containsNullable());
    }

    /**
     * @param UnionType $target
     * A type to check to see if this can cast to it.
     *
     * Every single type in this type must be able to cast to a type in $target (Empty types can cast to empty)
     *
     * @return bool
     * True if every type in this union type is allowed to cast to the given union type.
     * i.e. int->float is allowed while int|object->float is not.
     *
     * @suppress PhanUnreferencedPublicMethod may be used elsewhere in the future
     */
    public function canStrictCastToUnionType(CodeBase $code_base, UnionType $target): bool
    {
        // Fast-track most common cases first
        $type_set = $this->type_set;
        // If either type is unknown, we can't call it
        // a success
        if (\count($type_set) === 0) {
            return true;
        }
        $target_type_set = $target->type_set;
        if (\count($target_type_set) === 0) {
            return true;
        }

        // every single type in T overlaps with T, a future call to Type->canCastToType will pass.
        $matches = true;
        foreach ($type_set as $type) {
            if (!\in_array($type, $target_type_set, true)) {
                $matches = false;
                break;
            }
        }
        if ($matches) {
            return true;
        }
        static $null_type;
        if ($null_type === null) {
            $null_type  = NullType::instance(false);
        }

        // Check conversion on the cross product of all
        // type combinations and see if any can cast to
        // any.
        $matches = true;
        foreach ($type_set as $source_type) {
            if (!$source_type->asPHPDocUnionType()->canCastToUnionTypeWithoutConfig($target, $code_base)) {
                $matches = false;
                break;
            }
        }
        if ($matches) {
            return true;
        }

        // Allow casting ?T to T|null for any type T. Check if null is part of this type first.
        if (\in_array($null_type, $target_type_set, true)) {
            foreach ($type_set as $source_type) {
                // Only redo this check for the nullable types, we already failed the checks for non-nullable types.
                if (!$source_type->withIsNullable(false)->asPHPDocUnionType()->canCastToUnionTypeWithoutConfig($target, $code_base)) {
                    return false;
                }
            }
            return true;
        }

        // Only if no source types can be cast to any target
        // types do we say that we cannot perform the cast
        return false;
    }

    /**
     * @param UnionType $target
     * A type to check to see if this is a strict subtype of this.
     *
     * Every single type in this type must be a strict subtype of a type in $target (Empty types can cast to empty)
     *
     * @return bool
     * True if every single type in this type is a strict subtype of a type in $target (Empty types can cast to empty)
     * i.e. int->float is allowed  while float->int is not.
     *
     * @suppress PhanUnreferencedPublicMethod may be used elsewhere in the future
     */
    public function isStrictSubtypeOf(CodeBase $code_base, UnionType $target): bool
    {
        // Fast-track most common cases first
        $type_set = $this->type_set;
        // If either type is unknown, we can't call it
        // a success
        if (\count($type_set) === 0) {
            return true;
        }
        $target_type_set = $target->asNormalizedTypes()->type_set;
        if (\count($target_type_set) === 0) {
            return true;
        }

        // every single type in this overlaps with the target, so the strict cast will succeed.
        $matches = true;
        foreach ($type_set as $type) {
            if (!\in_array($type, $target_type_set, true)) {
                $matches = false;
                break;
            }
        }
        if ($matches) {
            return true;
        }

        // Check conversion on the cross product of all
        // type combinations and see if any can cast to
        // any.
        $matches = true;
        foreach ($type_set as $source_type) {
            if (!$source_type->isSubtypeOfAnyTypeInSet($target->getTypeSet(), $code_base)) {
                $matches = false;
                break;
            }
        }
        if ($matches) {
            return true;
        }

        // Only if no source types can be cast to any target
        // types do we say that we cannot perform the cast
        return false;
    }

    /**
     * Check if these types have any possible types in common.
     * (e.g. mixed <-> string, etc.)
     *
     * TODO: Make this work for callable <-> string, etc.
     */
    public function hasAnyTypeOverlap(CodeBase $code_base, UnionType $other): bool
    {
        // Note that ?int and non-null-mixed are not permitted to cast to each other,
        // but they do have the type overlap of 'int'.
        // So check if types have null in common, then check if the non-null versions of the types can cast to each other.
        if ($this->containsNullableOrUndefined() || $this->isEmpty()) {
            if ($other->containsNullableOrUndefined() || $other->isEmpty()) {
                return true;
            }
            if ($this->isNull()) {
                return false;
            }
        } elseif ($other->isNull()) {
            return false;
        }
        $this_nonnull = $this->withIsNullable(false);
        $other_nonnull = $other->withIsNullable(false);
        return $this_nonnull->canAnyTypeStrictCastToUnionType($code_base, $other_nonnull, false) ||
            $other_nonnull->canAnyTypeStrictCastToUnionType($code_base, $this_nonnull, false);
    }

    /**
     * Check if these types have any possible similar types for weak type comparisons.
     * (e.g. allows false == null checks)
     *
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasAnyWeakTypeOverlap(UnionType $other, CodeBase $code_base): bool
    {
        return $this->canAnyTypeWeakOverlapUnionType($other, $code_base) || $other->canAnyTypeWeakOverlapUnionType($this, $code_base);
    }

    /**
     * Used for deciding whether to emit PhanTypeMismatchReturnReal.
     * Precondition: The source and target types are non-empty.
     *
     * - Doesn't allow null or void to cast to $other even if with null casting allowed in config,
     *   because that would always throw at runtime
     * - The strictness (e.g. allowing casts from string to bool) depends on the strict_types setting of the Context from which the source type was found.
     */
    public function canCastToDeclaredType(CodeBase $code_base, Context $context, UnionType $other): bool
    {
        if ($this->isNull()) {
            return $other->containsNullableOrMixed();
        }
        $other_type_set = $other->getTypeSet();
        if (!$other_type_set) {
            return true;
        }
        $type_set = $this->type_set;
        if (!$type_set) {
            return true;
        }
        foreach ($type_set as $type) {
            $type = $type->withIsNullable(false);
            foreach ($other_type_set as $other) {
                if ($type->canCastToDeclaredType($code_base, $context, $other)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if all types in this union are definitely scalars
     * @see scalarTypes
     * @see scalarTypesStrict
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isScalar(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type->isScalar();
        });
    }

    /**
     * @return bool
     * True if any types in this union are a printable scalar, or this is the empty union type
     */
    public function hasPrintableScalar(): bool
    {
        if ($this->isEmpty()) {
            return true;
        }

        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type->isPrintableScalar();
        });
    }

    /**
     * @return bool
     * True if any types in this union are a valid operand for a bitwise operator ('|', '&', or '^').
     */
    public function hasValidBitwiseOperand(): bool
    {
        if ($this->isEmpty()) {
            return true;
        }

        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type->isValidBitwiseOperand();
        });
    }

    /**
     * @return bool
     * True if this union has array-like types (is of type array, is
     * a generic array, or implements ArrayAccess).
     */
    public function hasArrayLike(CodeBase $code_base): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type) use ($code_base): bool {
            return $type->isArrayLike($code_base);
        });
    }

    /**
     * @return bool
     * True if this union has array-like types (is of type array,
     * or is a generic array)
     */
    public function hasArray(): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type instanceof ArrayType;
        });
    }

    /**
     * @return bool
     * True if this union has array-like types (is of type array, is
     * a generic array, is an array shape, or implements ArrayAccess).
     */
    public function hasGenericArray(): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type instanceof GenericArrayInterface;
        });
    }

    /**
     * @return bool
     * True if this union contains the ArrayAccess type.
     */
    public function hasArrayAccess(CodeBase $code_base): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type) use ($code_base): bool {
            return $type->isArrayAccess($code_base);
        });
    }

    /**
     * Returns the types of this union type that are arrays or are types implementing ArrayAccess.
     *
     * This is useful for code inferring the types of dimensions of a union type.
     */
    public function asArrayOrArrayAccessSubTypes(CodeBase $code_base): UnionType
    {
        $result = UnionType::empty();
        foreach ($this->type_set as $type) {
            if ($type->isArrayOrArrayAccessSubType($code_base)) {
                $result = $result->withType($type);
            }
        }
        return $result;
    }

    /**
     * @return bool
     * True if this union contains the Traversable type.
     * (Calls asExpandedTypes() to check for subclasses of Traversable)
     * @suppress PhanUnreferencedPublicMethod not used right now.
     */
    public function hasTraversable(CodeBase $code_base): bool
    {
        foreach ($this->getTypeSet() as $type) {
            if ($type->isTraversable($code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if this union type represents types that are
     * array-like, and nothing else (e.g. can't be null).
     * If any of the array-like types are nullable, this returns false.
     */
    public function isExclusivelyArrayLike(CodeBase $code_base): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type) use ($code_base): bool {
            return $type->isArrayLike($code_base) && !$type->isNullable();
        });
    }

    /**
     * @return bool
     * True if this union type represents types that are arrays
     * or generic arrays, but nothing else.
     */
    public function isExclusivelyArray(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type instanceof ArrayType && !$type->isNullable();
        });
    }

    /**
     * @return UnionType
     * Get the subset of types which are not native
     */
    public function nonNativeTypes(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return !$type->isNativeType();
        });
    }

    /**
     * A memory efficient way to create a UnionType from a filter operation.
     * If this the filter preserves everything, returns $this instead
     */
    public function makeFromFilter(Closure $cb): UnionType
    {
        return UnionType::of(
            \array_filter($this->type_set, $cb),
            \array_filter($this->real_type_set, $cb)
        );
    }

    /**
     * Returns a list of class FQSENs representing the non-native types
     * associated with this UnionType.
     *
     * @param Context $context
     * The context in which we're resolving this union
     * type.
     *
     * @return Generator
     * @phan-return Generator<FullyQualifiedClassName>
     *
     * @throws CodeBaseException
     * An exception is thrown if a non-native type does not have
     * an associated class
     *
     * @throws IssueException
     * An exception is thrown if static is used as a type outside of an object
     * context
     *
     * TODO: Add a method to ContextNode to directly get FQSEN instead?
     */
    public function asClassFQSENList(
        Context $context
    ): Generator {
        // Iterate over each viable class type to see if any
        // have the constant we're looking for
        foreach ($this->type_set as $class_type) {
            if ($class_type->isNativeType()) {
                continue;
            }
            // Handle intersection types by iterating over their parts
            $type_parts = $class_type instanceof IntersectionType ? $class_type->getTypeParts() : [$class_type];
            foreach ($type_parts as $part) {
                if ($part->isNativeType()) {
                    continue;
                }
                // Get the class FQSEN
                $class_fqsen = FullyQualifiedClassName::fromType($part);

                if ($part->isStaticType()) {
                    if (!$context->isInClassScope()) {
                        throw new IssueException(
                            Issue::fromType(Issue::ContextNotObject)(
                                $context->getFile(),
                                $context->getLineNumberStart(),
                                [
                                    $part->getName()
                                ]
                            )
                        );
                    }
                    yield $class_fqsen;
                } else {
                    yield $class_fqsen;
                }
            }
        }
    }

    /**
     * @param CodeBase $code_base
     * The code base in which to find classes
     *
     * @param Context $context
     * The context in which we're resolving this union
     * type.
     *
     * @return Generator<Clazz>
     *
     * A list of classes representing the non-native types
     * associated with this UnionType
     *
     * @throws CodeBaseException
     * An exception is thrown if a non-native type does not have
     * an associated class
     *
     * @throws IssueException
     * An exception is thrown if static is used as a type outside of an object
     * context
     */
    public function asClassList(
        CodeBase $code_base,
        Context $context
    ): Generator {
        // Check if this union contains intersection types.
        // For intersection types, we want to analyze known classes even if some are unknown.
        $has_intersection = $this->hasTypeMatchingCallback(static fn(Type $type): bool => $type instanceof IntersectionType);

        // Iterate over each viable class type to see if any
        // have the constant we're looking for
        foreach ($this->getUniqueFlattenedTypeSet() as $class_type) {
            if ($class_type->isNativeType()) {
                continue;
            }
            if ($class_type->isStaticType()) {
                if (!$context->isInClassScope()) {
                    throw new IssueException(
                        Issue::fromType(Issue::ContextNotObject)(
                            $context->getFile(),
                            $context->getLineNumberStart(),
                            [
                                $class_type->getName()
                            ]
                        )
                    );
                }
                yield $context->getClassInScope($code_base);
                continue;
            }

            if ($class_type->isSelfType()) {
                if (!$context->isInClassScope()) {
                    throw new IssueException(
                        Issue::fromType(Issue::ContextNotObject)(
                            $context->getFile(),
                            $context->getLineNumberStart(),
                            [
                                $class_type->getName()
                            ]
                        )
                    );
                }
                yield $context->getClassInScope($code_base);
                continue;
            }

            if (!$class_type->isObjectWithKnownFQSEN()) {
                continue;
            }
            // Get the class FQSEN
            $class_fqsen = FullyQualifiedClassName::fromType($class_type);
            // See if the class exists
            if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
                // For intersection types, skip unknown classes but continue with known ones.
                // This allows method resolution and type checking against known types.
                if ($has_intersection) {
                    continue;
                }
                throw new CodeBaseException(
                    $class_fqsen,
                    "Cannot find class $class_fqsen"
                );
            }
            $class = $code_base->getClassByFQSEN($class_fqsen);
            if (!$class->isPHPInternal() && $code_base->mayHaveAlternatesOfClass($class_fqsen) && $code_base->hasClassWithFQSEN($class_fqsen->withAlternateId(1))) {
                self::emitRedefinedClassReferenceWarning($code_base, $context, $class_fqsen);
            }

            yield $class;
        }
    }

    /**
     * Warn about both "$class_fqsen" and the first alternate existing.
     *
     * TODO: Make callers such as ContextNode->asClassList() check if the reference is 'self' and don't emit this if it is?
     */
    public static function emitRedefinedClassReferenceWarning(
        CodeBase $code_base,
        Context $context,
        FullyQualifiedClassName $class_fqsen
    ): void {
        $class = $code_base->getClassByFQSENWithoutHydrating($class_fqsen);
        if ($class->isPHPInternal() || $class->hasSuppressIssue(Issue::RedefinedClassReference)) {
            // already checked if $class was internal.
            return;
        }

        // Find two declarations of the class that conflict.
        // (`if (!class_exists('C')) { class C {} }` does not conflict with another one: only one of the two is used)
        $canonical_fqsen = $class_fqsen->withAlternateId(0);
        $classes = [];
        for ($alternate_id = 0; $code_base->hasClassWithFQSEN($canonical_fqsen->withAlternateId($alternate_id)); $alternate_id++) {
            $other_class = $code_base->getClassByFQSENWithoutHydrating($canonical_fqsen->withAlternateId($alternate_id));
            if ($other_class->isPHPInternal() || $other_class->hasSuppressIssue(Issue::RedefinedClassReference)) {
                return;
            }
            $classes[] = $other_class;
        }
        $class_count = \count($classes);
        for ($i = 1; $i < $class_count; $i++) {
            for ($j = 0; $j < $i; $j++) {
                if (DuplicateClassAnalyzer::isGuardedPair($classes[$j], $classes[$i])) {
                    continue;
                }
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::RedefinedClassReference,
                    $context->getLineNumberStart(),
                    $canonical_fqsen,
                    $classes[$j]->getContext()->getFile(),
                    $classes[$j]->getContext()->getLineNumberStart(),
                    $classes[$i]->getContext()->getFile(),
                    $classes[$i]->getContext()->getLineNumberStart()
                );
                return;
            }
        }
    }

    /**
     * Takes `a|b[]|c|d[]|e` and returns `a|c|e`
     *
     * @return UnionType
     * A UnionType with generic array types filtered out
     *
     * @suppress PhanUnreferencedPublicMethod
     */
    public function nonGenericArrayTypes(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return !($type instanceof GenericArrayInterface);
        });
    }

    /**
     * Takes `a|b[]|c|d[]|e` and returns `b[]|d[]`
     *
     * @return UnionType
     * A UnionType with generic array types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     */
    public function genericArrayTypes(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return $type instanceof GenericArrayInterface;
        });
    }

    /**
     * Takes `MyClass|int|array|?object` and returns `MyClass|?object`
     *
     * @return UnionType
     * A UnionType with known object types kept, other types filtered out.
     *
     * @see objectTypesStrict
     */
    public function objectTypes(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return $type->isObject();
        });
    }

    /**
     * Takes `MyClass|int|array|?object` and returns `MyClass|object`
     *
     * Takes `` and returns `object`
     *
     * Takes `callable|iterable` and returns `callable-object|Traversable`
     */
    public function objectTypesStrict(): UnionType
    {
        return UnionType::of(
            self::castToObjectTypesStrict($this->type_set) ?: [ObjectType::instance(false)],
            self::castToObjectTypesStrict($this->real_type_set) ?: [ObjectType::instance(false)]
        );
    }

    /**
     * Takes `MyClass|int|array|?object` and returns `MyClass|object`
     *
     * Takes `` and returns ``
     *
     * Takes `callable|iterable` and returns `callable-object|Traversable`
     * @suppress PhanUnreferencedPublicMethod called dynamically
     */
    public function objectTypesStrictAllowEmpty(): UnionType
    {
        return UnionType::of(
            self::castToObjectTypesStrict($this->type_set),
            self::castToObjectTypesStrict($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_list
     * @return list<Type> $type_list
     */
    private static function castToObjectTypesStrict(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $type = $type->asObjectType();
            if ($type) {
                $result[] = $type;
            }
        }
        return $result;
    }

    /**
     * Takes `\MyClass|int|array|?object|\A&\B` and returns `\MyClass|\A&\B`
     *
     * @return UnionType
     * A UnionType with known object types with known FQSENs kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     */
    public function objectTypesWithKnownFQSENs(): UnionType
    {
        return $this->makeFromFilter(static function (Type $type): bool {
            return $type->hasObjectWithKnownFQSEN();
        });
    }

    /**
     * Returns true if objectTypes would be non-empty.
     */
    public function hasObjectTypes(): bool
    {
        return $this->hasTypeMatchingCallback((static function (Type $type): bool {
            return $type->isObject();
        }));
    }

    /**
     * Returns true if at least one type could possibly be an object.
     * E.g. returns true for iterator.
     * NOTE: this returns false for `mixed`
     */
    public function hasPossiblyObjectTypes(): bool
    {
        return $this->hasTypeMatchingCallback((static function (Type $type): bool {
            return $type->isPossiblyObject();
        }));
    }

    /**
     * Returns true if this union type is empty, or if it's possible for any type (or sub-type) of this union type to be able to cast to $class_type
     */
    public function canPossiblyCastToClass(CodeBase $code_base, Type $class_type): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->withIsNullable(false)->canPossiblyCastToClass($code_base, $class_type)) {
                return true;
            }
        }
        return \count($this->type_set) === 0;
    }

    /**
     * Returns true if this union type is non-empty and all types inherit this class/trait/interface.
     */
    public function isExclusivelySubclassesOf(CodeBase $code_base, Type $class_type): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullable() || !$type->isSubclassOf($class_type, $code_base)) {
                return false;
            }
        }
        return \count($this->type_set) > 0;
    }
    /**
     * Returns the types for which is_scalar($x) would be true.
     * This means null/nullable is removed.
     * Takes `MyClass|int|?bool|array|?object` and returns `int|bool`
     * Takes `?MyClass` and returns an empty union type.
     *
     * @return UnionType
     * A UnionType with known scalar types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     */
    public function scalarTypes(): UnionType
    {
        return $this->nonNullableClone()->makeFromFilter(static function (Type $type): bool {
            return $type->isScalar();
        });
    }

    /**
     * A union type after asserting is_scalar($x)
     *
     */
    public function scalarTypesStrict(bool $allow_empty = false): UnionType
    {
        // NOTE: this is referenced dynamically in ConditionVisitor
        if ($allow_empty) {
            return UnionType::of(
                self::typeSetToScalarTypesStrict($this->type_set),
                self::typeSetToScalarTypesStrict($this->real_type_set)
            );
        } else {
            static $default;
            if ($default === null) {
                $default = [StringType::instance(false), IntType::instance(false), FloatType::instance(false), BoolType::instance(false)];
            }
            return UnionType::of(
                self::typeSetToScalarTypesStrict($this->type_set) ?: $default,
                self::typeSetToScalarTypesStrict($this->real_type_set) ?: $default
            );
        }
    }

    /**
     * @param Type[] $type_list
     * @return list<Type>
     */
    private static function typeSetToScalarTypesStrict(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $type = $type->asScalarType();
            if ($type instanceof ScalarRawType) {
                array_push($result, ...$type->asIndividualTypeInstances());
                continue;
            }
            if ($type) {
                $result[] = $type;
            }
        }
        return $result;
    }

    /**
     * Returns the types for which is_callable($x) would be true.
     * TODO: Check for __invoke()?
     * Takes `Closure|false` and returns `Closure`
     * Takes `?MyClass` and returns an empty union type.
     *
     * @return UnionType
     * A UnionType with known callable types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function callableTypes(CodeBase $code_base): UnionType
    {
        return UnionType::of(
            self::castTypeListToCallable($this->type_set, $code_base),
            self::castTypeListToCallable($this->real_type_set, $code_base)
        );
    }

    /**
     * @param Type[] $type_list
     * @return list<Type> possibly containing duplicates
     */
    private static function castTypeListToCallable(array $type_list, CodeBase $code_base): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $type = $type->asCallableType($code_base);
            if ($type) {
                $result[] = $type;
            }
        }
        return $result;
    }

    /**
     * Returns the types for which is_countable($x) would be true.
     * Takes `ArrayObject|false` and returns `ArrayObject`
     * Takes `?(int[])` and returns `int[]`
     * Takes `string` and returns an empty union type.
     *
     * @return UnionType
     * A UnionType with known countable types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function countableTypesStrictCast(CodeBase $code_base, Context $context): UnionType
    {
        static $default_types;
        if (\is_null($default_types)) {
            $default_types = [ArrayType::instance(false), Type::countableInstance()];
        }
        return UnionType::of(
            self::castTypeListToCountable($code_base, $this->type_set, $context) ?: $default_types,
            self::castTypeListToCountable($code_base, $this->real_type_set, $context) ?: $default_types
        );
    }

    /**
     * @param Type[] $type_list
     * @return list<Type> a list of countable subclasses and array types, possibly containing duplicates
     * @internal
     */
    public static function castTypeListToCountable(CodeBase $code_base, array $type_list, Context $context): array
    {
        $result = [];
        $countable = Type::countableInstance();
        foreach ($type_list as $type) {
            if ($type instanceof IterableType) {
                $result[] = $type->asArrayType();
                if ($type->isPossiblyObject()) {
                    $object_type = $type->withIsNullable(false)->asObjectType();
                    if ($object_type) {
                        // TODO: Convert iterable with template types to Traversable with template types
                        $result[] = IntersectionType::createFromTypes([$object_type, $countable], $code_base, $context);
                    } else {
                        $result[] = $countable;
                    }
                }
                continue;
            } elseif ($type->hasObjectWithKnownFQSEN()) {
                $type = $type->withIsNullable(false);
                if ($type->isSubtypeOf($countable, $code_base)) {
                    $result[] = $type;
                    continue;
                }
                if (!$type->canCastToDeclaredType($code_base, $context, $countable)) {
                    continue;
                }
                $result[] = IntersectionType::createFromTypes([$type, $countable], $code_base, $context);
            } else {
                if ($type->isPossiblyObject()) {
                    // e.g. object/mixed/callable-object can also be Countable
                    $result[] = Type::countableInstance();
                }
                if ($type instanceof MixedType) {
                    $result[] = ArrayType::instance(false);
                }
            }
        }
        return $result;
    }

    /**
     * Returns the types for which is_int($x) would be true.
     *
     * @return UnionType
     * A UnionType with known int types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function intTypes(): UnionType
    {
        return UnionType::of(
            self::castTypeListToInt($this->type_set),
            self::castTypeListToInt($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function castTypeListToInt(array $type_set): array
    {
        $result = [];
        foreach ($type_set as $type) {
            if ($type instanceof IntType) {
                $result[] = $type->withIsNullable(false);
            } elseif ($type instanceof MixedType) {
                $result[] = IntType::instance(false);
            }
        }
        return $result;
    }

    /**
     * Returns the types for which is_float($x) would be true.
     *
     * @return UnionType
     * A UnionType with known float types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function floatTypes(): UnionType
    {
        return UnionType::of(
            self::castTypeListToFloat($this->type_set),
            self::castTypeListToFloat($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function castTypeListToFloat(array $type_set): array
    {
        $result = [];
        foreach ($type_set as $type) {
            if ($type instanceof FloatType) {
                $result[] = $type->withIsNullable(false);
            } elseif ($type instanceof MixedType) {
                $result[] = FloatType::instance(false);
            }
        }
        return $result;
    }

    /**
     * Returns the types for which is_string($x) would be true.
     *
     * @return UnionType
     * A UnionType with known string types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function stringTypes(): UnionType
    {
        return UnionType::of(
            self::castTypeListToString($this->type_set),
            self::castTypeListToString($this->real_type_set)
        );
    }

    /**
     * Returns true if this is non-empty and all types in this type set are strings.
     */
    public function isExclusivelyStringTypes(): bool
    {
        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type instanceof StringType;
        });
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function castTypeListToString(array $type_set): array
    {
        $result = [];
        foreach ($type_set as $type) {
            if ($type instanceof StringType) {
                $result[] = $type->withIsNullable(false);
            } elseif ($type instanceof CallableType) {
                $result[] = CallableStringType::instance(false);
            } elseif ($type instanceof MixedType) {
                $result[] = $type instanceof NonEmptyMixedType ? NonFalsyStringType::instance(false) : StringType::instance(false);
            }
        }
        return $result;
    }

    /**
     * Returns the types for which class_exists($x) would be true.
     *
     * @return UnionType
     * A UnionType with known class string types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function classStringTypes(): UnionType
    {
        return UnionType::of(
            self::castTypeListToClassString($this->type_set),
            self::castTypeListToClassString($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function castTypeListToClassString(array $type_set): array
    {
        $result = [];
        $is_possibly_string = false;
        foreach ($type_set as $type) {
            if ($type instanceof ClassStringType) {
                $result[] = $type->withIsNullable(false);
                continue;
            }
            if ($type instanceof LiteralStringType) {
                if (!\preg_match(FullyQualifiedClassName::VALID_CLASS_REGEX, $type->getValue()) && !\preg_match('/^\\\\?oci-(lob|collection)$/iD', $type->getValue())) {
                    continue;
                }
                $result[] = $type->withIsNullable(false);
                continue;
            }
            if ($type instanceof StringType || $type instanceof MixedType) {
                $is_possibly_string = true;
            }
        }
        if ($is_possibly_string) {
            $result[] = ClassStringType::instance(false);
        }
        return $result;
    }

    /**
     * Returns the types for which method_exists($x, ...) could be true.
     *
     * @return UnionType
     * A UnionType with known class string types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function classStringOrObjectTypes(): UnionType
    {
        return UnionType::of(
            self::castTypeListToClassStringOrObject($this->type_set),
            self::castTypeListToClassStringOrObject($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function castTypeListToClassStringOrObject(array $type_set): array
    {
        return \array_merge(self::castTypeListToClassString($type_set), self::castToObjectTypesStrict($type_set));
    }

    /**
     * Returns the types for which is_numeric($x) is possibly true.
     *
     * @return UnionType
     * A UnionType with known numeric types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod
     */
    public function numericTypes(): UnionType
    {
        // TODO: Replace mixed with int|string|float in ConditionVisitor
        return UnionType::of(
            self::toNumericTypes($this->type_set),
            self::toNumericTypes($this->real_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> the types that can be numeric
     */
    private static function toNumericTypes(array $type_set): array
    {
        $result = [];
        foreach ($type_set as $type) {
            if ($type->isPossiblyNumeric()) {
                if ($type instanceof MixedType) {
                    return UnionType::typeSetFromString('int|string|float');
                }
                $result[] = $type->withIsNullable(false);
            }
        }
        return $result;
    }

    /**
     * Returns true if this has one or more callable types
     * TODO: Check for __invoke()?
     * Takes `Closure|false` and returns true
     * Takes `?MyClass` and returns false
     *
     * @return bool
     * A UnionType with known callable types kept, other types filtered out.
     *
     * @see self::callableTypes()
     *
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasCallableType(CodeBase $code_base): bool
    {
        return $this->hasTypeMatchingCallback(static function (Type $type) use ($code_base): bool {
            return $type->isCallable($code_base);
        });
    }

    /**
     * Returns true if every type in this type is callable.
     * TODO: Check for __invoke()?
     *
     * Takes `callable` and returns true
     * Takes `callable|false` and returns false
     *
     * @return bool
     * A UnionType with known callable types kept, other types filtered out.
     *
     * @see nonGenericArrayTypes
     * @suppress PhanUnreferencedPublicMethod not used right now.
     */
    public function isExclusivelyCallable(CodeBase $code_base): bool
    {
        return $this->allTypesMatchCallback(static function (Type $type) use ($code_base): bool {
            return $type->isCallable($code_base);
        });
    }

    /**
     * @return bool is each of the types in this type bool, false, or true?
     * This also returns false if any type is nullable.
     */
    public function isExclusivelyBoolTypes(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if (!$type->isInBoolFamily() || $type->isNullable()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Takes `a|b[]|c|d[]|e|array|ArrayAccess` and returns `a|c|e|ArrayAccess`
     *
     * @return UnionType
     * A UnionType with generic types(as well as the non-generic type `array`)
     * filtered out.
     *
     * @see nonGenericArrayTypes
     */
    public function nonArrayTypes(): UnionType
    {
        return $this->makeFromFilter(
            static function (Type $type): bool {
                return !($type instanceof ArrayType);
            }
        );
    }

    /**
     * Takes `a|b[]|c|d[]|e|f[]|ArrayAccess` and returns `b[]|f[]`
     *
     * @return UnionType
     * A UnionType with non-array types filtered out
     *
     * @see self::nonArrayTypes()
     */
    public function arrayTypes(): UnionType
    {
        return $this->makeFromFilter(
            static function (Type $type): bool {
                return $type instanceof ArrayType;
            }
        );
    }

    /**
     * This is the union type Phan infers from assert(is_array($x))
     * Converts iterable<key,value> to array<key, value>
     * Takes `A[]|ArrayAccess` and returns `A[]`
     * Takes `callable` and returns `callable-array`
     * Takes `` and returns `array`
     */
    public function arrayTypesStrictCast(): UnionType
    {
        return UnionType::of(
            self::castToArrayTypesStrict($this->type_set) ?: [ArrayType::instance(false)],
            self::castToArrayTypesStrict($this->real_type_set) ?: [ArrayType::instance(false)]
        );
    }

    /**
     * This is the union type Phan infers from `assert(is_array($x))`
     * Converts `iterable<key,value>` to `array<key, value>`
     * Takes `A[]|ArrayAccess` and returns `A[]`
     * Takes `callable` and returns `callable-array`
     * Takes `` and returns ``
     * @suppress PhanUnreferencedPublicMethod called dynamically
     */
    public function arrayTypesStrictCastAllowEmpty(): UnionType
    {
        return UnionType::of(
            self::castToArrayTypesStrict($this->type_set),
            self::castToArrayTypesStrict($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_list
     * @return list<Type>
     */
    private static function castToArrayTypesStrict(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $type = $type->asArrayType();
            if ($type) {
                $result[] = $type;
            }
        }
        return $result;
    }

    /**
     * This is the union type Phan infers from `assert(array_is_list($x))`
     * Converts `iterable<key,value>` to `list<value>`
     * Takes `` and returns `list`
     * @suppress PhanUnreferencedPublicMethod called dynamically
     */
    public function listTypesStrictCast(): UnionType
    {
        return UnionType::of(
            self::castToListTypesStrict($this->type_set) ?: UnionType::typeSetFromString('list'),
            self::castToListTypesStrict($this->real_type_set) ?: UnionType::typeSetFromString('list')
        );
    }

    /**
     * This is the union type Phan infers from `assert(array_is_list($x))`
     * Converts `iterable<key,value>` to `list<value>`
     * Takes `A[]|ArrayAccess` and returns `list<A>`
     * Takes `callable` and returns `list<object|string>` (callable arrays permit any key order)
     * Takes `` and returns ``
     * @suppress PhanUnreferencedPublicMethod called dynamically
     */
    public function listTypesStrictCastAllowEmpty(): UnionType
    {
        return UnionType::of(
            self::castToListTypesStrict($this->type_set),
            self::castToListTypesStrict($this->real_type_set)
        );
    }

    /**
     * This is the union type Phan infers from `assert(!array_is_list($x))`
     * Converts `array<key,value>` to `non-empty-associative-array<key,value>`
     * Takes `list<A>` and returns `non-empty-associative-array<mixed>` (impossible, so falls back to the most general type)
     * Takes `array{key:A}` and returns `array{key:A}`
     * Takes `` and returns `non-empty-associative-array<mixed>`
     */
    public function nonEmptyAssociativeArrayTypesStrictCast(): UnionType
    {
        static $fallback = null;
        if ($fallback === null) {
            $fallback = [NonEmptyAssociativeArrayType::fromElementType(MixedType::instance(false), false, GenericArrayType::KEY_MIXED)];
        }
        return UnionType::of(
            self::castToNonEmptyAssociativeArrayTypesStrict($this->type_set) ?: $fallback,
            self::castToNonEmptyAssociativeArrayTypesStrict($this->real_type_set) ?: $fallback
        );
    }

    /**
     * @param Type[] $type_list
     * @return list<Type>
     */
    private static function castToNonEmptyAssociativeArrayTypesStrict(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $type = $type->asArrayType();
            if ($type instanceof ArrayType) {
                foreach ($type->castToNonEmptyAssociativeArrayTypes()->getTypeSet() as $sub_type) {
                    $result[] = $sub_type;
                }
            }
        }
        return $result;
    }

    /**
     * @param Type[] $type_list
     * @return list<Type>
     */
    private static function castToListTypesStrict(array $type_list): array
    {
        $result = [];
        foreach ($type_list as $type) {
            $type = $type->asArrayType();
            if ($type instanceof ArrayType) {
                foreach ($type->castToListTypes()->getTypeSet() as $sub_type) {
                    $result[] = $sub_type;
                }
            }
        }
        return $result;
    }

    /**
     * @return bool
     * True if this is non-empty and exclusively generic array types such as array<int,\stdClass> or array{x:int}
     *
     * @see UnionType::isArray to check for all possible arrays
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isGenericArray(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type instanceof GenericArrayInterface;
        });
    }

    /**
     * @return bool
     * True if this is non-empty and exclusively array types
     */
    public function isArray(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type instanceof ArrayType;
        });
    }

    /**
     * @return bool
     * True if this is non-empty and exclusively object types
     */
    public function isObject(): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        return $this->allTypesMatchCallback(static function (Type $type): bool {
            return $type->isObject();
        });
    }

    /**
     * @return bool
     * True if any of the types in this UnionType made $matcher_callback return true
     */
    public function hasTypeMatchingCallback(Closure $matcher_callback): bool
    {
        foreach ($this->type_set as $type) {
            if ($matcher_callback($type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if any of the types in the real type set of this UnionType made $matcher_callback return true.
     *
     * Callers should check hasRealTypeSet. This returns false if there are no real types.
     */
    public function hasRealTypeMatchingCallback(Closure $matcher_callback): bool
    {
        foreach ($this->real_type_set as $type) {
            if ($matcher_callback($type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Equivalent to hasTypeMatchingCallback || hasRealTypeMatchingCallback
     */
    public function hasPhpdocOrRealTypeMatchingCallback(Closure $matcher_callback): bool
    {
        foreach ($this->type_set as $type) {
            if ($matcher_callback($type)) {
                return true;
            }
        }
        foreach ($this->real_type_set as $type) {
            if ($matcher_callback($type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Closure(Type): bool $matcher_callback
     * @return bool
     * True if each of the types in this UnionType made $matcher_callback return true
     */
    public function allTypesMatchCallback(Closure $matcher_callback): bool
    {
        foreach ($this->type_set as $type) {
            if (!$matcher_callback($type)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return Type|false
     * Returns the first type in this UnionType made $matcher_callback return true
     * @suppress PhanUnreferencedPublicMethod
     */
    public function findTypeMatchingCallback(Closure $matcher_callback)
    {
        foreach ($this->type_set as $type) {
            if ($matcher_callback($type)) {
                return $type;
            }
        }
        return false;
    }

    /**
     * Takes `a|b[]|c|d[]|e|Traversable<f,g>` and returns `int|string|f`
     *
     * Takes `array{field:int,other:stdClass}` and returns `string`
     *
     * @param CodeBase $code_base (for detecting the iterable value types of `class MyIterator extends Iterator`)
     */
    public function iterableKeyUnionType(CodeBase $code_base): UnionType
    {
        // This is frequently called, and has been optimized
        $new_type_builder = new UnionTypeBuilder();
        $has_unknown_keys = false;
        foreach ($this->type_set as $type) {
            $key_union_type = $type->iterableKeyUnionType($code_base);
            if ($key_union_type === null || $key_union_type->isEmpty()) {
                // Does not have iterable values, or is a Traversable (or `iterable`) whose keys are not known:
                // the keys of `array<int,string>|\Traversable` are not known to be `int`.
                if (!($type instanceof ArrayType) && $type->isIterable($code_base)) {
                    $has_unknown_keys = true;
                }
                continue;
            }
            $new_type_builder->addUnionType($key_union_type);
        }
        $new_real_type_builder = new UnionTypeBuilder();
        foreach ($this->real_type_set as $type) {
            if ($type instanceof ScalarType) {
                // skip false, null, etc.
                continue;
            }
            $key_union_type = $type->iterableKeyUnionType($code_base);
            if ($key_union_type === null || (!$key_union_type->hasRealTypeSet() && !($type instanceof ArrayType))) {
                // Not certain of the real type. It could be a subclass of Traversable with unknown keys.
                // (Also for an object whose keys are only known from phpdoc, and for a class that is not final and not a Traversable:
                // the keys are property names unless a subclass is a Traversable)
                $new_real_type_builder->clearTypeSet();
                break;
            }
            // TODO: Instead of coercing string to int here, update the real type when the array is assigned to,
            // if the string is a non-literal.
            //
            // Note that array shapes with 0 elements do not have types. (tests/files/src/0461_array_key_exists.php)
            if ($type instanceof ArrayType && $type->isPossiblyTruthy()) {
                if ($key_union_type->isEmpty()) {
                    $key_union_type = UnionType::fromFullyQualifiedPHPDocString('int|string');
                } else {
                    foreach ($key_union_type->getTypeSet() as $key_type) {
                        if (!($key_type instanceof StringType)) {
                            continue;
                        }
                        if ($key_type instanceof LiteralStringType) {
                            $value = $key_type->getValue();
                            if (!preg_match('/^[-+]?[0-9]+$/D', $value)) {
                                // Strings with decimals or other characters remain strings as array keys.
                                continue;
                            }
                        } elseif (!$key_type->isPossiblyNumeric()) {
                            continue;
                        }
                        // Numeric literals such as `'0'` cast to 0 when inserted as array keys.
                        $new_real_type_builder->addType(IntType::instance(false));
                        break;
                    }
                }
            }
            $new_real_type_builder->addUnionType($key_union_type->getRealUnionType());
        }
        if ($has_unknown_keys && !$new_type_builder->isEmpty()) {
            // (Alone, unknown keys are the empty union type)
            $new_type_builder->addType(MixedType::instance(false));
        }
        $type_set = $new_type_builder->getTypeSet();
        $real_type_set = $new_real_type_builder->getTypeSet();
        if (!$type_set && $real_type_set) {
            $type_set = UnionType::typeSetFromString('mixed');
        }

        $result = UnionType::of($type_set, $real_type_set);
        return $result;
    }

    /**
     * Takes `a|b[]|c|d[]|e|Traversable<f,g>` and returns `b|d|g`
     *
     * Takes `array{field:int,other:string}` and returns `int|string`
     *
     * @param CodeBase $code_base (for detecting the iterable value types of `class MyIterator extends Iterator`)
     */
    public function iterableValueUnionType(CodeBase $code_base): UnionType
    {
        // This is frequently called, and has been optimized
        // TODO: Support real types if the type set is exclusively real iterable types
        $builder = new UnionTypeBuilder();
        $type_set = $this->type_set;
        foreach ($type_set as $type) {
            $element_type = $type->iterableValueUnionType($code_base);
            if ($element_type === null) {
                // Does not have iterable values
                continue;
            }
            $builder->addUnionType($element_type);
        }
        $real_builder = new UnionTypeBuilder();
        foreach ($this->real_type_set as $type) {
            if ($type instanceof ScalarType) {
                // skip false, null, etc.
                continue;
            }
            $element_type = $type->iterableValueUnionType($code_base);
            if ($element_type === null || (!$element_type->hasRealTypeSet() && !($type instanceof ArrayShapeType && $type->isEmptyArrayShape()))) {
                // Not certain of the real type. It could be a subclass of Traversable with unknown values.
                // (Also for values known only from phpdoc, e.g. the iterator class of the phpdoc return type of getIterator(),
                // or a field of an array shape. `array{}` has no values.)
                $real_builder->clearTypeSet();
                break;
            }
            $real_builder->addUnionType($element_type->getRealUnionType());
        }

        static $array_type_nonnull = null;
        static $array_type_nullable = null;
        static $mixed_type = null;
        static $null_type = null;
        if ($array_type_nonnull === null) {
            $array_type_nonnull = ArrayType::instance(false);
            $array_type_nullable = ArrayType::instance(true);
            $mixed_type = MixedType::instance(false);
            $null_type = NullType::instance(false);
        }

        // If array is in there, then it can be any type
        if (\in_array($array_type_nonnull, $type_set, true)) {
            $builder->addType($mixed_type);
        } elseif (\in_array($mixed_type, $type_set, true)
            || \in_array($array_type_nullable, $type_set, true)
        ) {
            // Same for mixed
            $builder->addType($mixed_type);
        }

        return UnionType::of($builder->getTypeSet(), $real_builder->getTypeSet());
    }

    /**
     * Takes `a|b[]|c|d[]|e` and returns `b|d`
     * Takes `array{field:int,other:string}` and returns `int|string`
     *
     * @param bool $add_real_types if true, this adds the real types that would be possible for `$x[$offset]`
     */
    public function genericArrayElementTypes(bool $add_real_types, CodeBase $code_base): UnionType
    {
        // This is frequently called, and has been optimized
        $result = [];
        $type_set = $this->type_set;
        foreach ($type_set as $type) {
            if ($type instanceof GenericArrayInterface) {
                if ($type instanceof GenericArrayType) {
                    $result[] = $type->genericArrayElementType();
                } else {
                    foreach ($type->genericArrayElementUnionType()->getTypeSet() as $inner_type) {
                        $result[] = $inner_type;
                    }
                }
            }
        }

        static $array_type_nonnull = null;
        static $array_type_nullable = null;
        static $mixed_type = null;
        static $null_type = null;
        if ($array_type_nonnull === null) {
            $array_type_nonnull = ArrayType::instance(false);
            $array_type_nullable = ArrayType::instance(true);
            $mixed_type = MixedType::instance(false);
            $null_type = NullType::instance(false);
        }

        if (\in_array($array_type_nullable, $type_set, true)) {
            // TODO: More consistency in what causes this check to infer null
            $result[] = $mixed_type;
            $result[] = $null_type;
        } elseif (\in_array($array_type_nonnull, $type_set, true) ||
            // If array is in there, then it can be any type
            \in_array($mixed_type, $type_set, true)
        ) {
            $result[] = $mixed_type;
        }
        if ($add_real_types && $result && $this->real_type_set) {
            return UnionType::of($result, self::computeRealElementTypesForDimAccess($this->real_type_set, $code_base));
        }

        return UnionType::of($result);
    }

    /**
     * Returns the real types seen for an array dim access expression such as `$x = expr[offset]`
     * @param non-empty-list<Type> $real_type_set the set of types of expr
     * @return list<Type> possibly empty, possibly with duplicates. These types are nullable to indicate that array accesses can fail.
     * @internal
     */
    public static function computeRealElementTypesForDimAccess(array $real_type_set, CodeBase $code_base): array
    {
        $result = [];
        foreach ($real_type_set as $type) {
            if ($type instanceof StringType) {
                // Note that 'var'[9] will still be a string (the empty string) if the offset is invalid.
                // So will 'var'['not an int']
                $result[] = StringType::instance(false);
                continue;
            }
            if ($type->isPossiblyObject()) {
                // e.g. Mixed, \MyClass, iterable, etc.
                // We don't know some of the real types, so return the empty list as the set of real types.
                //
                // TODO: use offsetGet signature?
                return [];
            }
            if (!$type->isArrayLike($code_base)) {
                continue;
            }
            if (!$type instanceof ArrayType) {
                return [];
            }
            $new_types = $type->genericArrayElementUnionType()->getTypeSet();
            if (!$new_types) {
                return [];
            }
            foreach ($new_types as $element_type) {
                if ($element_type instanceof MixedType) {
                    return [];
                }
                $result[] = $element_type->withIsNullable(true);
            }
        }
        return $result;
    }

    /**
     * Returns the real types seen for an array destructuring expression such as `[$x] = expr`
     * @param non-empty-list<Type> $real_type_set the set of types of expr
     * @return list<Type> possibly empty, possibly with duplicates. These types are nullable to indicate that array accesses can fail.
     * @internal
     */
    public static function computeRealElementTypesForDestructuringAccess(array $real_type_set, CodeBase $code_base): array
    {
        $result = [];
        foreach ($real_type_set as $type) {
            if ($type instanceof StringType) {
                // Note that 'var'[9] will still be a string (the empty string) if the offset is invalid.
                // So will 'var'['not an int']
                $result[] = NullType::instance(false);
                continue;
            }
            if ($type->isPossiblyObject()) {
                // e.g. Mixed, \MyClass, iterable, etc.
                // We don't know some of the real types, so return the empty list as the set of real types.
                //
                // TODO: Use iterableValueUnionType?
                return [];
            }
            if (!$type->isArrayLike($code_base)) {
                continue;
            }
            if (!$type instanceof ArrayType) {
                return [];
            }
            $new_types = $type->genericArrayElementUnionType()->getTypeSet();
            if (!$new_types) {
                return [];
            }
            foreach ($new_types as $element_type) {
                if ($element_type instanceof MixedType) {
                    return [];
                }
                $result[] = $element_type->withIsNullable(true);
            }
        }
        return $result;
    }

    /**
     * Takes `b|d[]` and returns `b[]|d[][]`
     *
     * @param int $key_type
     * Corresponds to the type of the array keys. Set this to a GenericArrayType::KEY_* constant.
     *
     * @return UnionType
     * The subset of types in this
     *
     * TODO: Add a variant that will convert mixed to array<int,mixed> instead of array?
     */
    public function elementTypesToGenericArray(int $key_type): UnionType
    {
        $parts = \array_map(static function (Type $type) use ($key_type): ArrayType {
            if ($type instanceof MixedType) {
                return ArrayType::instance(false);
            }
            return GenericArrayType::fromElementType($type, false, $key_type);
        }, $this->type_set);
        if (\count($parts) <= 1) {
            return \count($parts) === 1 ? \reset($parts)->asPHPDocUnionType() : self::$empty_instance;
        }
        return new UnionType($parts, false, []);
    }

    /**
     * @param Closure(Type):Type $closure
     * A closure mapping `Type` to `Type`
     *
     * @return UnionType
     * A new UnionType with each type mapped through the
     * given closure
     */
    public function asMappedUnionType(Closure $closure): UnionType
    {
        $new_type_set = \array_map($closure, $this->type_set);
        $new_real_type_set = \array_map($closure, $this->real_type_set);
        if ($new_type_set === $this->type_set && $new_real_type_set === $this->real_type_set) {
            return $this;
        }
        return UnionType::of(
            $new_type_set,
            $new_real_type_set
        );
    }

    /**
     * @param Closure(Type):(list<Type>) $closure
     * A closure mapping `Type` to a list of types for that type
     *
     * @return UnionType
     * A new UnionType with each type mapped to a list of types
     * through the given closure.
     */
    public function asMappedListUnionType(Closure $closure): UnionType
    {
        $new_type_set = [];
        foreach ($this->type_set as $type) {
            foreach ($closure($type) as $new_type) {
                $new_type_set[] = $new_type;
            }
        }
        $new_real_type_set = [];
        foreach ($this->real_type_set as $type) {
            foreach ($closure($type) as $new_type) {
                $new_real_type_set[] = $new_type;
            }
        }
        if ($new_type_set === $this->type_set && $new_real_type_set === $this->real_type_set) {
            return $this;
        }
        return UnionType::of(
            $new_type_set,
            $new_real_type_set
        );
    }

    /**
     * @param Closure(UnionType):UnionType $closure
     */
    public function withMappedElementTypes(Closure $closure): UnionType
    {
        return $this->asMappedUnionType(static function (Type $type) use ($closure): Type {
            if ($type instanceof ArrayShapeType) {
                $field_types = \array_map($closure, $type->getFieldTypes());
                $result = ArrayShapeType::fromFieldTypes($field_types, $type->isNullable());
                return $result;
            } elseif ($type instanceof GenericArrayType) {
                $element_types = $closure($type->genericArrayElementType()->asPHPDocUnionType());
                if ($element_types->typeCount() !== 1) {
                    $element_type = MixedType::instance(false);
                } else {
                    $element_type = $element_types->getTypeSet()[0];
                }
                return GenericArrayType::fromElementType($element_type, $type->isNullable(), $type->getKeyType());
            }
            return ArrayType::instance(false);
        });
    }

    /**
     * @param int $key_type
     * Corresponds to the type of the array keys. Set this to a GenericArrayType::KEY_* constant.
     *
     * @return UnionType
     * Get a new type for each type in this union which is
     * the generic array version of this type. For instance,
     * 'int|float' will produce 'int[]|float[]'.
     *
     * If $this is an empty UnionType, this method will produce an empty UnionType
     */
    public function asGenericArrayTypes(int $key_type): UnionType
    {
        return $this->asMappedUnionType(
            static function (Type $type) use ($key_type): Type {
                return $type->asGenericArrayType($key_type);
            }
        );
    }

    /**
     * Get a new type for each type in this union which is
     * the generic array version of this type. For instance,
     * 'int|float' will produce 'list<int>|list<float>'.
     *
     * If $this is an empty UnionType, this method will produce an empty UnionType
     */
    public function asListTypes(): UnionType
    {
        return $this->asMappedUnionType(
            // TODO: Fix https://github.com/phan/phan/issues/3755 and change return type to GenericArrayType
            static function (Type $type): Type {
                return ListType::fromElementType($type, false);
            }
        );
    }

    /**
     * @return UnionType
     * Get a new type for each type in this union which is
     * the generic array version of this type. For instance,
     * 'int|float' will produce 'int[]|float[]'.
     *
     * If $this is an empty UnionType, this method will produce 'array'
     */
    public function asNonEmptyGenericArrayTypes(int $key_type): UnionType
    {
        static $cache = [];
        $type = ($cache[$key_type] ?? ($cache[$key_type] = MixedType::instance(false)->asGenericArrayType($key_type)));
        if (\count($this->type_set) === 0) {
            return $type->asRealUnionType();
        }
        $result = $this->asMappedUnionType(
            static function (Type $type) use ($key_type): Type {
                return $type->asGenericArrayType($key_type);
            }
        );
        if (!$result->hasRealTypeSet()) {
            return $result->withRealType($type);
        }
        return $result;
    }

    /**
     * @return UnionType
     * Get a new type for each type in this union which is
     * the associative array version of this type. For instance,
     * 'int|float' will produce 'associative-array<int>|associative-array<float>'.
     *
     * If $this is an empty UnionType, this method will produce 'associative-array<mixed>'
     */
    public function asNonEmptyAssociativeArrayTypes(int $key_type): UnionType
    {
        static $cache = [];
        $type = ($cache[$key_type] ?? ($cache[$key_type] = AssociativeArrayType::fromElementType(MixedType::instance(false), false, $key_type)));
        if (\count($this->type_set) === 0) {
            return $type->asRealUnionType();
        }
        $result = $this->asMappedUnionType(
            static function (Type $type) use ($key_type): Type {
                return NonEmptyAssociativeArrayType::fromElementType($type, false, $key_type);
            }
        );
        if (!$result->hasRealTypeSet()) {
            return $result->withRealType($type);
        }
        return $result;
    }

    /**
     * @return UnionType
     * Get a new type for each type in this union which is
     * the generic array version of this type. For instance,
     * 'int|float' will produce 'list<int>|list<float>'.
     *
     * If $this is an empty UnionType, this method will produce 'list<mixed>'
     */
    public function asNonEmptyListTypes(): UnionType
    {
        static $list_of_mixed_type = null;
        if ($list_of_mixed_type === null) {
            $list_of_mixed_type = ListType::fromElementType(MixedType::instance(false), false);
        }
        if (\count($this->type_set) === 0) {
            return $list_of_mixed_type->asRealUnionType();
        }
        $result = $this->asMappedUnionType(
            static function (Type $element_type): Type {
                return ListType::fromElementType($element_type, false);
            }
        );
        if (!$result->hasRealTypeSet()) {
            return $result->withRealType($list_of_mixed_type);
        }
        return $result;
    }

    /**
     * Expands class types to all inherited classes, returning a superset of this type.
     * This method is usually used when deciding whether a type can cast to another type.
     * See Type::asExpandedTypes() for details.
     */
    public function asExpandedTypes(
        CodeBase $code_base,
        int $recursion_depth = 0,
        bool $preserving_template = false
    ): UnionType {
        // TODO: Preserve the original real types without expanding them?
        if ($recursion_depth >= 24) {
            throw new RecursionDepthException("Recursion has gotten out of hand: " . Frame::getExpandedTypesDetails());
        }

        $type_set = $this->type_set;
        if (\count($type_set) === 0) {
            return self::$empty_instance;
        } elseif (\count($type_set) === 1) {
            foreach ($type_set as $type) {
                return $type->asExpandedTypes(
                    $code_base,
                    $recursion_depth + 1,
                    $preserving_template
                )->withRealTypeSet($this->real_type_set);
            }
        }
        // 2 or more union types to merge

        $builder = new UnionTypeBuilder();
        foreach ($type_set as $type) {
            $builder->addUnionType(
                $type->asExpandedTypes(
                    $code_base,
                    $recursion_depth + 1,
                    $preserving_template
                )
            );
        }
        return UnionType::of($builder->getTypeSet(), $this->real_type_set);
    }

    /**
     * See `asExpandedTypes(..., preserving_template: true)`.
     */
    public function asExpandedTypesPreservingTemplate(
        CodeBase $code_base,
        int $recursion_depth = 0
    ): UnionType {
        return $this->asExpandedTypes($code_base, $recursion_depth, true);
    }

    /**
     * Check if at least one type in this union type has the same FQSEN as $other
     * Returns false if $other is not an object type.
     */
    public function hasTypeWithFQSEN(Type $other): bool
    {
        if (!$other->isObjectWithKnownFQSEN()) {
            return false;
        }
        foreach ($this->type_set as $type) {
            if ($type->hasSameNamespaceAndName($other) && $type->isObjectWithKnownFQSEN()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Filters the types with the same FQSEN as $other
     * @suppress PhanUnreferencedPublicMethod
     */
    public function getTypesWithFQSEN(Type $other): UnionType
    {
        if (!$other->isObjectWithKnownFQSEN()) {
            return UnionType::empty();
        }
        $result = $this;
        foreach ($this->type_set as $type) {
            if ($type->hasSameNamespaceAndName($other) && $type->isObjectWithKnownFQSEN()) {
                $result = $result->withoutType($type);
            }
        }
        return $result;
    }

    /**
     * As per the Serializable interface
     *
     * @return string
     * A serialized representation of this type
     *
     * @see \Serializable
     */
    public function serialize(): string
    {
        if ($this->real_type_set) {
            return (string)$this . "\x00" . \implode('|', $this->real_type_set);
        }
        return (string)$this;
    }

    /**
     * As per the Serializable interface
     *
     * @param string $serialized
     * A serialized UnionType
     *
     * @see \Serializable
     * @suppress PhanAccessReadOnlyProperty this unserializes
     */
    public function unserialize($serialized): void
    {
        $i = \strpos($serialized, "\x00");
        if ($i !== false) {
            $result = UnionType::fromFullyQualifiedPHPDocAndRealString(
                substr($serialized, 0, $i),
                substr($serialized, $i + 1)
            );
            $this->type_set = $result->getTypeSet();
            $this->real_type_set = $result->getRealTypeSet();
            return;
        }
        $this->type_set = UnionType::fromFullyQualifiedPHPDocString($serialized)->getTypeSet();
    }

    /**
     * @return array{0: string, 1?: string}
     */
    public function __serialize(): array
    {
        if ($this->real_type_set) {
            return [(string)$this, \implode('|', $this->real_type_set)];
        }
        return [(string)$this];
    }

    /**
     * @param array{0: string, 1?: string} $data
     */
    public function __unserialize(array $data): void
    {
        if (isset($data[1])) {
            $result = UnionType::fromFullyQualifiedPHPDocAndRealString(
                $data[0],
                $data[1]
            );
            $this->type_set = $result->getTypeSet();
            $this->real_type_set = $result->getRealTypeSet();
            return;
        }
        $this->type_set = UnionType::fromFullyQualifiedPHPDocString($data[0])->getTypeSet();
    }

    /**
     * @return string
     * A human-readable string representation of this union
     * type
     */
    public function __toString(): string
    {
        $types = $this->type_set;
        if (\count($types) <= 1) {
            // A single type is never wrapped in parentheses
            foreach ($types as $type) {
                return $type->__toString();
            }
            return '';
        }
        // Create a new array containing the string
        // representations of each type
        $type_name_list = [];
        foreach ($types as $type) {
            if ($type instanceof IntersectionType) {
                // Avoid ambiguity such as (Closure():A&B)
                $type_name_list[] = '(' . $type->__toString() . ')';
            } else {
                $type_name_list[] = $type->__toString();
            }
        }

        // Sort the types so that we get a stable
        // representation.
        // (SORT_REGULAR is deliberate: it orders numeric literal types such as `9|10` by value)
        \asort($type_name_list);

        // Join them with a pipe
        return \implode('|', $type_name_list);
    }

    /**
     * Returns a string representation suitable for error messages.
     * For most types this is identical to __toString(), but literal types
     * use their base type names (e.g., "int" instead of "0").
     */
    public function toErrorMessageString(): string
    {
        $types = $this->type_set;
        if (\count($types) <= 1) {
            foreach ($types as $type) {
                return $type->toErrorMessageString();
            }
            return '';
        }
        $type_name_list = [];
        foreach ($types as $type) {
            if ($type instanceof IntersectionType) {
                $type_name_list[] = '(' . $type->toErrorMessageString() . ')';
            } else {
                $type_name_list[] = $type->toErrorMessageString();
            }
        }

        // Several literal types can have the same name here (e.g. `'a'|'b'` is `string`)
        $type_name_list = \array_unique($type_name_list);
        \asort($type_name_list);
        return \implode('|', $type_name_list);
    }

    /**
     * @return array<string,array<int|string,string>>
     * A map from builtin function name to type information
     *
     * @see \Phan\Language\Internal\FunctionSignatureMap
     */
    public static function internalFunctionSignatureMap(int $target_php_version): array
    {
        // PHP 8.1+ is the minimum supported version - base map already includes PHP 8.1 features
        static $php81_map = [];
        if (!$php81_map) {
            $php81_map = self::computeLatestFunctionSignatureMap(); // This is now PHP 8.1 base
        }
        if ($target_php_version < 80200) {
            return $php81_map;
        }

        static $php82_map = [];
        if (!$php82_map) {
            $php82_map = self::computePHP82FunctionSignatureMap($php81_map);
        }
        if ($target_php_version < 80300) {
            return $php82_map;
        }

        static $php83_map = [];
        if (!$php83_map) {
            $php83_map = self::computePHP83FunctionSignatureMap($php82_map);
        }
        if ($target_php_version < 80400) {
            return $php83_map;
        }

        static $php84_map = [];
        if (!$php84_map) {
            $php84_map = self::computePHP84FunctionSignatureMap($php83_map);
        }
        if ($target_php_version < 80500) {
            return $php84_map;
        }

        static $php85_map = [];
        if (!$php85_map) {
            $php85_map = self::computePHP85FunctionSignatureMap($php84_map);
        }
        if ($target_php_version < 80600) {
            return $php85_map;
        }

        static $php86_map = [];
        if (!$php86_map) {
            $php86_map = self::computePHP86FunctionSignatureMap($php85_map);
        }
        return $php86_map;
    }

    /**
     * @return array<string,string[]>
     */
    private static function computeLatestFunctionSignatureMap(): array
    {
        // Load the base PHP 8.1 map
        $map = [];
        $map_raw = require(__DIR__ . '/Internal/FunctionSignatureMap.php');
        foreach ($map_raw as $key => $value) {
            $map[\strtolower($key)] = $value;
        }

        // Base map is now PHP 8.1, so no delta application needed for the latest version
        \ksort($map);
        return $map;
    }

    /**
     * @return array<string,string> maps the lowercase function name to the return type
     * @internal the data format will change
     */
    public static function getLatestRealFunctionSignatureMap(int $target_php_version): array
    {
        // PHP 8.1+ is the minimum supported version
        if ($target_php_version >= 80500) {
            static $map_85;
            return $map_85 ?? ($map_85 = self::computeLatestRealFunctionSignatureMap(''));
        }
        if ($target_php_version >= 80400) {
            static $map_84;
            return $map_84 ?? ($map_84 = self::computeLatestRealFunctionSignatureMap(''));
        }
        if ($target_php_version >= 80300) {
            static $map_83;
            return $map_83 ?? ($map_83 = self::computeLatestRealFunctionSignatureMap('_php83'));
        }
        if ($target_php_version >= 80200) {
            static $map_82;
            return $map_82 ?? ($map_82 = self::computeLatestRealFunctionSignatureMap('_php82'));
        }
        // For PHP 8.1 and below, default to PHP 8.1 since we require PHP 8.1+
        static $map_81;
        return $map_81 ?? ($map_81 = self::computeLatestRealFunctionSignatureMap('_php81'));
    }

    /**
     * @return array<string,string>
     */
    private static function computeLatestRealFunctionSignatureMap(string $version): array
    {
        $map = [];
        $map_raw = require(__DIR__ . "/Internal/FunctionSignatureMapReal{$version}.php");
        foreach ($map_raw as $key => $value) {
            $map[\strtolower($key)] = $value;
        }
        \ksort($map);
        return $map;
    }

    /**
     * @param array<string,associative-array<int|string,string>> $php85_map
     * @return array<string,associative-array<int|string,string>>
     */
    private static function computePHP86FunctionSignatureMap(array $php85_map): array
    {
        $delta_raw = require(__DIR__ . '/Internal/FunctionSignatureMap_php86_delta.php');
        return self::applyDeltaToGetNewerSignatures($php85_map, $delta_raw);
    }

    /**
     * @param array<string,associative-array<int|string,string>> $php84_map
     * @return array<string,associative-array<int|string,string>>
     */
    private static function computePHP85FunctionSignatureMap(array $php84_map): array
    {
        $delta_raw = require(__DIR__ . '/Internal/FunctionSignatureMap_php85_delta.php');
        return self::applyDeltaToGetNewerSignatures($php84_map, $delta_raw);
    }

    /**
     * @param array<string,associative-array<int|string,string>> $php83_map
     * @return array<string,associative-array<int|string,string>>
     */
    private static function computePHP84FunctionSignatureMap(array $php83_map): array
    {
        $delta_raw = require(__DIR__ . '/Internal/FunctionSignatureMap_php84_delta.php');
        return self::applyDeltaToGetNewerSignatures($php83_map, $delta_raw);
    }

    /**
     * @param array<string,associative-array<int|string,string>> $php82_map
     * @return array<string,associative-array<int|string,string>>
     */
    private static function computePHP83FunctionSignatureMap(array $php82_map): array
    {
        $delta_raw = require(__DIR__ . '/Internal/FunctionSignatureMap_php83_delta.php');
        return self::applyDeltaToGetNewerSignatures($php82_map, $delta_raw);
    }

    /**
     * @param array<string,associative-array<int|string,string>> $php81_map
     * @return array<string,associative-array<int|string,string>>
     */
    private static function computePHP82FunctionSignatureMap(array $php81_map): array
    {
        $delta_raw = require(__DIR__ . '/Internal/FunctionSignatureMap_php82_delta.php');
        return self::applyDeltaToGetNewerSignatures($php81_map, $delta_raw);
    }

    /**
     * @param array<string,associative-array<int|string,string>> $older_map
     * @param array{added:array<string,associative-array<int|string,string>>,removed:array<string,associative-array<int|string,string>>,changed:array<string,array{old:associative-array<int|string,string>,new:associative-array<int|string,string>}>} $delta
     * @return array<string,associative-array<int|string,string>>
     *
     * @see applyDeltaToGetOlderSignatures - This is doing the exact same thing in reverse.
     * @suppress PhanUnreferencedPrivateMethod this will be used again when Phan supports the next PHP minor release
     */
    private static function applyDeltaToGetNewerSignatures(array $older_map, array $delta): array
    {
        foreach ($delta['removed'] as $key => $unused_signature) {
            // Would also unset alternates, but that step isn't necessary yet.
            unset($older_map[\strtolower($key)]);
        }
        foreach ($delta['added'] as $key => $signature) {
            // Would also unset alternates, but that step isn't necessary yet.
            $older_map[\strtolower($key)] = $signature;
        }
        foreach ($delta['changed'] as $key => ['new' => $signature]) {
            // Would also unset alternates, but that step isn't necessary yet.
            $older_map[\strtolower($key)] = $signature;
        }
        \ksort($older_map);
        return $older_map;
    }

    /**
     * @param array<string,associative-array<int|string,string>> $newer_map
     * @param array{added:array<string,associative-array<int|string,string>>,removed:array<string,associative-array<int|string,string>>,changed:array<string,array{old:associative-array<int|string,string>,new:associative-array<int|string,string>}>} $delta
     * @return array<string,associative-array<int|string,string>>
     * @suppress PhanUnreferencedPrivateMethod May be used in future
     */
    private static function applyDeltaToGetOlderSignatures(array $newer_map, array $delta): array
    {
        foreach ($delta['added'] as $key => $unused_signature) {
            // Would also unset alternates, but that step isn't necessary yet.
            unset($newer_map[\strtolower($key)]);
        }
        foreach ($delta['removed'] as $key => $signature) {
            // Would also unset alternates, but that step isn't necessary yet.
            $newer_map[\strtolower($key)] = $signature;
        }
        foreach ($delta['changed'] as $key => ['old' => $signature]) {
            // Would also unset alternates, but that step isn't necessary yet.
            $newer_map[\strtolower($key)] = $signature;
        }

        // Return the newer map after modifying it to become the older map.
        \ksort($newer_map);
        return $newer_map;
    }

    /**
     * @var ?UnionType|?bool this type as the normalized version
     */
    private $as_normalized = null;

    /**
     * @return UnionType - A normalized version of this union type (May or may not be the same object, if no modifications were made)
     *
     * The following normalization rules apply
     *
     * 1. If one of the types is null or nullable, convert all types to nullable and remove "null" from the union type
     * 2. If both "true" and "false" (possibly nullable) coexist, or either coexists with "bool" (possibly nullable),
     *    then remove "true" and "false"
     *    @suppress PhanAccessReadOnlyProperty
     */
    public function asNormalizedTypes(): UnionType
    {
        if (\count($this->type_set) <= 1 && \count($this->real_type_set) <= 1) {
            // Optimization: can't simplify if there's only one type
            return $this;
        }
        $normalized = $this->as_normalized;
        if (\is_null($normalized)) {
            $this->as_normalized = $normalized = $this->asNormalizedTypesInner();
        }
        return \is_object($normalized) ? $normalized : $this;
    }

    private function asNormalizedTypesInner(): UnionType
    {
        $type_set = $this->type_set;
        $real_type_set = $this->real_type_set;
        $new_type_set = self::asNormalizedTypeSetInner($type_set);
        $new_real_type_set = self::asNormalizedTypeSetInner($real_type_set);
        if ($type_set === $new_type_set && $real_type_set === $new_real_type_set) {
            return $this;
        }
        return UnionType::of($new_type_set, $new_real_type_set);
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function asNormalizedTypeSetInner(array $type_set): array
    {
        if (\count($type_set) <= 1) {
            return $type_set;
        }
        $flags = 0;
        foreach ($type_set as $type) {
            $flags |= $type->getNormalizationFlags();
        }
        if ($flags === 0) {
            // Optimization: nothing to do if no types are null/nullable or booleans
            return $type_set;
        }
        $nullable = ($flags & Type::_bit_nullable) !== 0;
        $has_mixed = false;
        $nullable_bools = false;
        if ($nullable) {
            if (\count($type_set) >= 7) {
                $mixed_type_set = self::asMixedIfFalseyAndNonEmptyMixed($type_set);
                if ($mixed_type_set) {
                    return $mixed_type_set;
                }
            }
            // mixed and non-null-mixed|null already include null: null is not added to the other types of the union.
            // (e.g. after merging the branches of isset() on mixed, the type is mixed, not ?mixed)
            foreach ($type_set as $type) {
                if ($type instanceof NonNullMixedType || (\get_class($type) === MixedType::class && !$type->isNullableLabeled())) {
                    $has_mixed = true;
                    break;
                }
            }
            // A boolean type that is already nullable (e.g. ?true from an earlier merge with an assigned null) keeps the booleans nullable.
            $nullable_bools = !$has_mixed;
            if ($has_mixed && ($flags & Type::_bit_bool_combination) !== 0) {
                foreach ($type_set as $type) {
                    if ($type->isInBoolFamily() && $type->isNullable()) {
                        $nullable_bools = true;
                        break;
                    }
                }
            }
            $new_types = [];
            foreach ($type_set as $type) {
                if ($type instanceof NullType || $type instanceof VoidType) {
                    continue;
                }
                if ($type instanceof NonNullMixedType) {
                    $new_types[] = MixedType::instance(false);
                } elseif ($type->isNullable() || ($has_mixed && !($nullable_bools && $type->isInBoolFamily()))) {
                    $new_types[] = $type;
                } else {
                    $new_types[] = $type->withIsNullable(true);
                }
            }
            $new_types = self::getUniqueTypes($new_types);
            if ($has_mixed) {
                // The types next to mixed are not made nullable, so drop `T` next to `?T` here (`?T|T|mixed` is `?T|mixed`)
                $new_types = self::typeSetWithoutNonNullableDuplicates($new_types);
            }
            $builder = new UnionTypeBuilder($new_types);
        } else {
            $builder = new UnionTypeBuilder($type_set);
        }

        // If this contains both true and false types, filter out both and add "bool" (or "?bool" for nullable)
        if (($flags & Type::_bit_bool_combination) === Type::_bit_bool_combination) {
            if ($nullable_bools) {
                self::convertToTypeSetWithNormalizedNullableBools($builder);
            } else {
                self::convertToTypeSetWithNormalizedNonNullableBools($builder);
            }
        }
        $result_type_set = $builder->getTypeSet();
        if ($result_type_set === $type_set) {
            // Reuse the first array if possible, to keep memory usage down.
            return $type_set;
        }
        return $result_type_set;
    }

    /**
     * If the type set contains `non-empty-mixed` (or `mixed`) and every falsey value (`null`, `false`, `0`, `0.0`, `''`, `'0'`, `array{}` or a shape with only optional fields),
     * as it does after the branches of a falsey check on `mixed` are merged (see toNonTruthyTypeSet()),
     * returns the type set with those types replaced by `mixed`. Otherwise returns null.
     *
     * The other types are made non-nullable: in a normalized type set, null is spread over the types as their nullability
     * (`?''|?'0'|...|?array`), so the nullability of another type cannot be told from the null of the falsey values.
     *
     * @param list<Type> $type_set
     * @param bool $keep_nullability_next_to_null if true and null is a type of its own in the type set,
     * the other types keep their nullability (for a type set that is not normalized, see withFalseyAndNonEmptyMixedAsMixed())
     * @return ?non-empty-list<Type>
     */
    private static function asMixedIfFalseyAndNonEmptyMixed(array $type_set, bool $keep_nullability_next_to_null = false): ?array
    {
        $seen = 0;
        $has_null_type = false;
        $other_types = [];
        foreach ($type_set as $type) {
            if ($type->isNullable()) {
                $seen |= 1;
            }
            if ($type instanceof NullType || $type instanceof VoidType) {
                $has_null_type = true;
                continue;
            } elseif ($type instanceof NonEmptyMixedType || ($type instanceof MixedType && !$type->isNullableLabeled())) {
                // non-empty-mixed from the truthy branch, or mixed from a branch that did not narrow the value (e.g. `$m ?: $default`).
                // Not `?mixed`: the phpdoc says the value may be null, and that must stay visible (e.g. for PhanTypeArraySuspiciousNullable).
                $seen |= 2;
            } elseif ($type instanceof FalseType) {
                $seen |= 4;
            } elseif ($type instanceof LiteralIntType && $type->getValue() === 0) {
                $seen |= 8;
            } elseif ($type instanceof LiteralFloatType && $type->getValue() === 0.0) {
                $seen |= 16;
            } elseif ($type instanceof LiteralStringType && $type->getValue() === '') {
                $seen |= 32;
            } elseif ($type instanceof LiteralStringType && $type->getValue() === '0') {
                $seen |= 64;
            } elseif ($type instanceof ArrayShapeType && !$type->isDefinitelyNonEmptyArray()) {
                // array{} or a shape with only optional fields such as array{k?:T} (after dim checks on mixed): both include the empty array
                $seen |= 128;
            } else {
                $other_types[] = $type;
            }
        }
        if ($seen !== 255) {
            return null;
        }
        if (!$keep_nullability_next_to_null || !$has_null_type) {
            foreach ($other_types as $i => $type) {
                $other_types[$i] = $type->withIsNullable(false);
            }
        }
        return self::getUniqueTypes(\array_merge([MixedType::instance(false)], $other_types));
    }

    /**
     * Returns this union type without each type whose nullable form is also in it, in the phpdoc and the real type set:
     * `?T|T` becomes `?T`. The strict type checks report the `T` next to `?T` as a partial mismatch,
     * where `?T` alone is reported as a nullable mismatch.
     *
     * Unlike asNormalizedTypes(), this leaves `T|null` as it is (the strict type checks report that as possibly null),
     * and a type next to the nullable form of another type, such as `?Base|Child`.
     */
    public function withoutNonNullableDuplicates(): UnionType
    {
        $type_set = self::typeSetWithoutNonNullableDuplicates($this->type_set);
        $real_type_set = self::typeSetWithoutNonNullableDuplicates($this->real_type_set);
        if ($type_set === $this->type_set && $real_type_set === $this->real_type_set) {
            return $this;
        }
        return UnionType::ofUnique($type_set, $real_type_set);
    }

    /**
     * Returns this union type with `non-empty-mixed` and every falsey value replaced by `mixed`, in the phpdoc and the real type set,
     * as asNormalizedTypes() does for the merged type of a variable (see asMixedIfFalseyAndNonEmptyMixed()).
     * Unlike asNormalizedTypes(), this changes nothing else.
     *
     * For the type of a property that is combined from its types on the branches of a falsey check on `mixed`
     * (`if (!$this->prop) { ... }`, `empty($this->prop)`, `if ($this->prop ?? null)`).
     *
     * That type set is not normalized: null is a type of its own, and `?T` is nullable because the value may be a null T
     * on one of the branches. With null as a type of its own, the other types keep their nullability (`?array|mixed`, the type
     * of a variable after the same branches). With null only as the nullability of the types, they are made non-nullable, as for a variable.
     */
    public function withFalseyAndNonEmptyMixedAsMixed(): UnionType
    {
        $type_set = $this->type_set;
        $real_type_set = $this->real_type_set;
        // (non-empty-mixed and the 7 falsey values, null possibly as the nullability of the others)
        $new_type_set = \count($type_set) >= 7 ? (self::asMixedIfFalseyAndNonEmptyMixed($type_set, true) ?? $type_set) : $type_set;
        $new_real_type_set = \count($real_type_set) >= 7 ? (self::asMixedIfFalseyAndNonEmptyMixed($real_type_set, true) ?? $real_type_set) : $real_type_set;
        if ($new_type_set === $type_set && $new_real_type_set === $real_type_set) {
            return $this;
        }
        return UnionType::ofUnique($new_type_set, $new_real_type_set);
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> $type_set without each type whose nullable form is also in $type_set
     */
    private static function typeSetWithoutNonNullableDuplicates(array $type_set): array
    {
        if (\count($type_set) < 2) {
            return $type_set;
        }
        $result = $type_set;
        foreach ($type_set as $type) {
            if (!$type->isNullableLabeled()) {
                continue;
            }
            $non_nullable_type = $type->withIsNullable(false);
            // (null and void are their own non-nullable form)
            if ($non_nullable_type !== $type) {
                $i = \array_search($non_nullable_type, $result, true);
                if ($i !== false) {
                    unset($result[$i]);
                }
                foreach (self::getKeysOfEqualTypes($result, $non_nullable_type) as $i) {
                    unset($result[$i]);
                }
            }
        }
        return \count($result) === \count($type_set) ? $type_set : \array_values($result);
    }

    /**
     * Not every type is the same object as an equal type: withIsNullable() returns a new object
     * for `Closure(int):void`, `callable(int):void` and `class-string<T>`, and a type set can hold several of them.
     * (Other types are compared by identity only: array shapes that are written the same way can differ in the real types of their fields.)
     *
     * @param array<int,Type> $type_set
     * @return list<int> the keys of the non-nullable types that are equal to $type, which is one of the types above
     */
    private static function getKeysOfEqualTypes(array $type_set, Type $type): array
    {
        $is_function_like = $type instanceof FunctionLikeDeclarationType;
        if (!$is_function_like && !($type instanceof ClassStringType)) {
            return [];
        }
        $class = \get_class($type);
        $string = $type->__toString();
        $keys = [];
        foreach ($type_set as $i => $other_type) {
            if (\get_class($other_type) !== $class || $other_type->isNullableLabeled() || $other_type->__toString() !== $string) {
                continue;
            }
            // (The string of a signature does not say whether it returns a reference)
            if ($is_function_like && $other_type instanceof FunctionLikeDeclarationType && $other_type->returnsRef() !== $type->returnsRef()) {
                continue;
            }
            $keys[] = $i;
        }
        return $keys;
    }

    /**
     * Returns the corresponding union type that would be used in a signature.
     * Callers are responsible for making sure that this representation can be used in the given
     * minimum target PHP version.
     */
    public function asSignatureUnionType(): self
    {
        $nonreal_type = $this->eraseRealTypeSet();

        static $mixed_union_type = null;
        if ($nonreal_type->hasMixedOrNonEmptyMixedType()) {
            // `mixed` can only be used as a standalone type (not even nullable).
            $mixed_union_type ??= MixedType::instance(false)->asPHPDocUnionType();
            return $mixed_union_type;
        }
        if ($nonreal_type->containsNullableLabeled() && $nonreal_type->typeCount() > 1) {
            // Use X|Y|null instead of ?X|?Y
            $nonreal_type = $nonreal_type->nonNullableClone()->withType(NullType::instance(false));
        }
        return $nonreal_type->asMappedUnionType(static function (Type $type): Type {
            return $type->asSignatureType();
        });
    }

    /**
     * @param UnionType[] $union_types
     * @return UnionType union of these UnionTypes
     * @suppress PhanPartialTypeMismatchArgument false positive seen when no real types are known.
     */
    public static function merge(array $union_types, bool $normalize_array_shapes = true): UnionType
    {
        $n = \count($union_types);
        if ($n < 2) {
            foreach ($union_types as $union_type) {
                return $union_type;
            }
            return UnionType::$empty_instance;
        }
        $new_type_set = [];
        $array_shape_types = [];
        foreach ($union_types as $union_type) {
            $type_set = $union_type->type_set;
            if (\count($type_set) === 0) {
                continue;
            }
            if (\count($new_type_set) === 0) {
                // Take advantage of copy-on-write when possible (this avoids creating a new array if nothing else gets added)
                $new_type_set = $type_set;
                foreach ($type_set as $type) {
                    if ($type instanceof ArrayShapeType && $normalize_array_shapes) {
                        $array_shape_types[] = $type;
                    }
                }
                continue;
            }
            foreach ($type_set as $type) {
                $new_type_set[] = $type;
                if ($type instanceof ArrayShapeType && $normalize_array_shapes) {
                    $array_shape_types[] = $type;
                }
            }
        }
        if (\count($new_type_set) > 1) {
            $new_type_set = self::getUniqueTypes($new_type_set);
            $array_shape_types = self::getUniqueTypes($array_shape_types);
        }
        if ($array_shape_types) {
            $new_type_set = self::normalizeArrayShapes($new_type_set, $array_shape_types, $union_types, false);
        }
        $new_real_type_set = [];
        $array_shape_types = [];
        foreach ($union_types as $union_type) {
            $type_set = $union_type->real_type_set;
            if (\count($type_set) === 0) {
                $new_real_type_set = [];
                $array_shape_types = [];
                break;
            }
            if (\count($new_real_type_set) === 0) {
                $new_real_type_set = $type_set;
                foreach ($type_set as $type) {
                    if ($type instanceof ArrayShapeType && $normalize_array_shapes) {
                        $array_shape_types[] = $type;
                    }
                }
                continue;
            }
            foreach ($type_set as $type) {
                $new_real_type_set[] = $type;
                if ($type instanceof ArrayShapeType && $normalize_array_shapes) {
                    $array_shape_types[] = $type;
                    continue;
                }
            }
        }
        if (\count($new_real_type_set) > 1) {
            $new_real_type_set = self::getUniqueTypes($new_real_type_set);
            $array_shape_types = self::getUniqueTypes($array_shape_types);
        }
        if ($array_shape_types) {
            $new_real_type_set = self::normalizeArrayShapes($new_real_type_set, $array_shape_types, $union_types, true);
        }
        // \Phan\Debug::debugLog("Before: " . \implode(' or ', \array_map(function (UnionType $type) : string { return $type->getDebugRepresentation(); }, $union_types)) . " array_shape_types=" . \implode(' or ', $array_shape_types) . "\n");
        return UnionType::of($new_type_set, $new_real_type_set);
        // \Phan\Debug::debugLog("After: " . $result->getDebugRepresentation() . "\n");
        // return $result;
    }

    /**
     * @param non-empty-list<Type> $type_set the elements of the type_set (both array shapes and non array shapes)
     * @param non-empty-list<ArrayShapeType> $array_shape_types the elements of the type_set that were ArrayShapeType instances
     * @param non-empty-list<UnionType> $union_types a list of two or more union types, at least one of which has array shapes
     * @param bool $from_real_type_set
     * @return non-empty-list<Type> $type_set a type set with all array shape types normalized
     */
    private static function normalizeArrayShapes(array $type_set, array $array_shape_types, array $union_types, bool $from_real_type_set): array
    {
        // If one of the union types had no array shape types, merge the array shape types of other types with the empty type
        $add_mixed = false;
        foreach ($union_types as $union_type) {
            foreach ($from_real_type_set ? $union_type->real_type_set : $union_type->type_set as $type) {
                if ($type instanceof ArrayShapeType) {
                    continue 2;
                }
            }
            $add_mixed = true;
            break;
        }
        if (!$add_mixed && \count($array_shape_types) === 1) {
            return $type_set;
        }
        // Replace the prior array shape types with the new array shape types.
        $array_shape_type = self::combineArrayShapeTypes($array_shape_types, $add_mixed);
        $array_shape_type = self::withElementTypesOfOtherArrays($array_shape_type, $union_types, $from_real_type_set);
        $new_type_set = [$array_shape_type];
        foreach ($type_set as $type) {
            if (!$type instanceof ArrayShapeType) {
                $new_type_set[] = $type;
            }
        }
        return $new_type_set;
    }

    /**
     * A field that the array shapes of one of the merged union types don't have may still be set in the arrays of that union type:
     * $x['year'] of array{before:array}|array<string,mixed> is mixed.
     * After merging array{year:'x'}|array<string,int> with array<string,int>, the field is `year?:'x'|int`, not `year:'x'`.
     * If the elements of the other arrays can be anything, the field is `year?:mixed`.
     *
     * @param ArrayShapeType $array_shape_type the combination of the array shapes of $union_types
     * @param non-empty-list<UnionType> $union_types
     */
    private static function withElementTypesOfOtherArrays(ArrayShapeType $array_shape_type, array $union_types, bool $from_real_type_set): ArrayShapeType
    {
        $field_types = $array_shape_type->getFieldTypes();
        if (!$field_types) {
            return $array_shape_type;
        }
        $new_field_types = $field_types;
        static $mixed_phpdoc = null;
        static $mixed_real = null;
        if ($mixed_phpdoc === null) {
            $mixed_phpdoc = MixedType::instance(false)->asPHPDocUnionType()->withIsPossiblyUndefined(true);
            $mixed_real = MixedType::instance(false)->asRealUnionType()->withIsPossiblyUndefined(true);
        }
        $ignore_key_type = null;
        foreach ($union_types as $union_type) {
            $type_set = $from_real_type_set ? $union_type->real_type_set : $union_type->type_set;
            $has_other_array = false;
            foreach ($type_set as $type) {
                if ($type instanceof ArrayType && !($type instanceof ArrayShapeType)) {
                    $has_other_array = true;
                    break;
                }
            }
            if (!$has_other_array) {
                continue;
            }
            $ignore_key_type ??= (bool)Config::getValue('scalar_array_key_cast');
            // The types of the elements that an int key and a string key can have in the other arrays:
            // array<int,T> has no element for 'year', and list<T> none for -1.
            $int_element_types = self::$empty_instance;
            $string_element_types = self::$empty_instance;
            $has_list = false;
            $shape_field_types = [];
            foreach ($type_set as $type) {
                if ($type instanceof ArrayShapeType) {
                    $shape_field_types += $type->getFieldTypes();
                } elseif ($type instanceof GenericArrayInterface) {
                    $key_type = $ignore_key_type ? GenericArrayType::KEY_MIXED : ($type->getKeyType() ?: GenericArrayType::KEY_MIXED);
                    if ($type instanceof ListType) {
                        $has_list = true;
                    }
                    if ($key_type & GenericArrayType::KEY_INT) {
                        $int_element_types = $int_element_types->withUnionType($type->genericArrayElementUnionType());
                    }
                    if ($key_type & GenericArrayType::KEY_STRING) {
                        $string_element_types = $string_element_types->withUnionType($type->genericArrayElementUnionType());
                    }
                } elseif ($type instanceof ArrayType) {
                    $int_element_types = $int_element_types->withType(MixedType::instance(false));
                    $string_element_types = $string_element_types->withType(MixedType::instance(false));
                }
            }
            if (\count($shape_field_types) === \count($new_field_types)) {
                // (The fields of the array shapes of a union type are a subset of the fields of the combination)
                continue;
            }
            $mixed = $from_real_type_set ? $mixed_real : $mixed_phpdoc;
            foreach ([$int_element_types, $string_element_types] as $is_string => $element_types) {
                if ($element_types->hasMixedOrNonEmptyMixedType()) {
                    // The field can be anything. (Not `'x'|mixed`: that says the same with a larger type)
                    $element_types = $mixed;
                } elseif ($from_real_type_set) {
                    $element_types = $element_types->asRealUnionType();
                } else {
                    $element_types = $element_types->eraseRealTypeSetRecursively();
                }
                foreach ($new_field_types as $key => $field_type) {
                    if (\is_string($key) !== (bool)$is_string || isset($shape_field_types[$key])) {
                        continue;
                    }
                    if ($element_types === $mixed) {
                        $new_field_types[$key] = $mixed;
                    } elseif ($has_list && $key < 0 && !$ignore_key_type) {
                        // Not worth computing the types without the lists
                        $new_field_types[$key] = $mixed;
                    } else {
                        // No array of this union type has the key if $element_types is empty: the field is possibly undefined
                        $new_field_types[$key] = $field_type->withUnionType($element_types)->withoutNonNullableDuplicates()->withIsPossiblyUndefined(true);
                    }
                }
            }
        }
        if ($new_field_types === $field_types) {
            return $array_shape_type;
        }
        return ArrayShapeType::fromFieldTypes($new_field_types, $array_shape_type->isNullable());
    }

    /**
     * @param non-empty-list<ArrayShapeType> $types
     */
    private static function combineArrayShapeTypes(array $types, bool $add_mixed): ArrayShapeType
    {
        $is_nullable = false;
        $field_types_list = [];
        $common_field_types = [];
        foreach ($types as $type) {
            $is_nullable = $is_nullable || $type->isNullable();
            $field_types = $type->getFieldTypes();
            $common_field_types += $field_types;
            $field_types_list[] = $field_types;
        }
        foreach ($common_field_types as $key => $_) {
            $is_possibly_undefined = false;
            $new_element_union_types = [];
            foreach ($field_types_list as $field_types) {
                $element_union_type = $field_types[$key] ?? null;
                if (!$element_union_type) {
                    $is_possibly_undefined = true;
                    continue;
                }
                if ($add_mixed) {
                    $element_union_type = $element_union_type->eraseRealTypeSetRecursively();
                }
                $new_element_union_types[] = $element_union_type;
                $is_possibly_undefined = $is_possibly_undefined || $element_union_type->isPossiblyUndefined();
            }
            $new_element_union_type = UnionType::merge($new_element_union_types);
            if ($is_possibly_undefined) {
                $new_element_union_type = $new_element_union_type->withIsPossiblyUndefined(true);
            }
            $common_field_types[$key] = $new_element_union_type;
        }
        return ArrayShapeType::fromFieldTypes($common_field_types, $is_nullable);
    }

    /**
     * Must be called after converting nullable to non-nullable.
     * Removes false|true types and adds bool
     *
     * @param UnionTypeBuilder $builder (Containing only non-nullable values)
     */
    private static function convertToTypeSetWithNormalizedNonNullableBools(UnionTypeBuilder $builder): void
    {
        static $true_type = null;
        static $false_type = null;
        static $bool_type = null;
        if ($bool_type === null) {
            $true_type = TrueType::instance(false);
            $false_type = FalseType::instance(false);
            $bool_type = BoolType::instance(false);
        }
        if (!$builder->isEmpty()) {
            $builder->removeType($true_type);
            $builder->removeType($false_type);
        }

        $builder->addType($bool_type);
    }

    /**
     * Must be called after converting all types to null.
     * Removes ?false|?true types and adds ?bool
     *
     * @param UnionTypeBuilder $builder (Containing only non-nullable values)
     */
    private static function convertToTypeSetWithNormalizedNullableBools(UnionTypeBuilder $builder): void
    {
        static $true_type = null;
        static $false_type = null;
        static $bool_type = null;
        if ($bool_type === null) {
            $true_type = TrueType::instance(true);
            $false_type = FalseType::instance(true);
            $bool_type = BoolType::instance(true);
        }
        if (!$builder->isEmpty()) {
            $builder->removeType($true_type);
            $builder->removeType($false_type);
        }

        $builder->addType($bool_type);
    }

    /**
     * Generates a variable length string identifier that uniquely identifies the Type instances in this UnionType. (both phpdoc and real)
     * `int|string` will generate the same id as `string|int`.
     */
    public function generateUniqueId(): string
    {
        return \phan_unique_union_id(
            \array_values($this->type_set),
            \array_values($this->real_type_set)
        );
    }

    /**
     * Returns true if at least one of the types in this type set is a generic array shape
     * E.g. returns true for `array{}|false`, but not for `iterable<int,array{}>|false`
     */
    public function hasTopLevelArrayShapeTypeInstances(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof ArrayShapeType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if at least one of the types in this type set is not a generic array shape
     * E.g. returns true for `array{}|false`, and false for `array{}`
     */
    public function hasTopLevelNonArrayShapeTypeInstances(): bool
    {
        foreach ($this->type_set as $type) {
            if (!($type instanceof ArrayShapeType)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if at least one of the types in this type set contains an array shape.
     * TODO: Implement for all types that can contain other types.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasArrayShapeTypeInstances(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->hasArrayShapeTypeInstances()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if at least one of the types in this type set contains an array shape or a literal type.
     * TODO: Implement for all types that can contain other types.
     *
     * e.g. returns true for `array<string,2>`, `2`, `array{key:int}`, etc.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasArrayShapeOrLiteralTypeInstances(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->hasArrayShapeOrLiteralTypeInstances()) {
                return true;
            }
        }
        return false;
    }

    /**
     * When count($x) == $expected_count is asserted, narrow array shapes
     * by making optional fields required based on the count.
     *
     * This only narrows "closed" array shapes where the real type is also
     * an ArrayShapeType. PHPDoc array shapes with a generic real type
     * (like `array`) are "open" and may have additional keys not declared
     * in the shape, so count assertions cannot prove which specific keys
     * are present.
     *
     * For list-like shapes (sequential integer keys from 0), if the expected
     * count is less than the total field count, the first N fields are made
     * required since lists must have contiguous keys.
     *
     * @param int $expected_count The count value being asserted
     * @return UnionType The narrowed type
     */
    public function withArrayShapeFieldsRequiredForCount(int $expected_count): UnionType
    {
        if ($expected_count < 0) {
            return $this;
        }

        // Check if real types confirm the shape is "closed"
        // Only narrow if ALL real types are ArrayShapeTypes
        $real_type_set = $this->getRealTypeSet();
        if (\count($real_type_set) === 0) {
            // No real type info - be conservative and don't narrow
            return $this;
        }

        $all_lists = true;
        foreach ($real_type_set as $real_type) {
            if (!($real_type instanceof ArrayShapeType)) {
                // Real type is generic array - shape is "open", don't narrow
                return $this;
            }
            if (!$real_type->canCastToList()) {
                $all_lists = false;
            }
        }

        // Real types confirm closed shape - safe to narrow PHPDoc types
        // Build new type sets, filtering out shapes that can't have the expected count
        // Apply the same logic to both PHPDoc types and real types
        /**
         * @param list<Type> $type_set
         * @return list<Type>
         */
        $filter_and_narrow = static function (array $type_set, bool $all_lists, int $expected_count): array {
            $new_type_set = [];
            foreach ($type_set as $type) {
                if (!($type instanceof ArrayShapeType)) {
                    $new_type_set[] = $type;
                    continue;
                }

                $field_count = \count($type->getFieldTypes());
                $optional_count = $type->getOptionalFieldCount();
                $required_count = $field_count - $optional_count;

                // Check if this shape can possibly have the expected count
                // Possible count range is [required_count, field_count]
                if ($expected_count < $required_count || $expected_count > $field_count) {
                    // This shape cannot have the expected count - filter it out
                    continue;
                }

                // Case 1: Exact match with total fields - make all optional fields required
                if ($field_count === $expected_count && $optional_count > 0) {
                    $new_type_set[] = $type->withAllFieldsRequired();
                    continue;
                }

                // Case 2: List with more fields than expected count
                // Make the first N fields required (lists have contiguous keys from 0)
                if ($all_lists && $field_count > $expected_count && $type->canCastToList()) {
                    $new_type_set[] = $type->withFirstNFieldsRequired($expected_count);
                    continue;
                }

                $new_type_set[] = $type;
            }
            return $new_type_set;
        };

        $new_type_set = $filter_and_narrow($this->type_set, $all_lists, $expected_count);
        $new_real_type_set = $filter_and_narrow($this->real_type_set, $all_lists, $expected_count);

        if ($new_type_set === $this->type_set && $new_real_type_set === $this->real_type_set) {
            return $this;
        }

        // If all real types were filtered out, the count assertion is impossible
        // according to the concrete types - return empty union.
        // Real types are authoritative for what's actually possible at runtime.
        if (\count($new_real_type_set) === 0) {
            return self::empty();
        }

        // If PHPDoc types are empty but real types exist, UnionType::of will
        // use the real types appropriately
        return UnionType::of($new_type_set, $new_real_type_set);
    }

    /**
     * @return bool true if at least one of the types in this type set is `mixed` or `?mixed`
     *              Returns true for `non-null-mixed` and `non-empty-mixed` as well.
     * @deprecated this function was added before `non-null-mixed`
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasMixedType(): bool
    {
        return $this->hasMixedOrNonEmptyMixedType();
    }

    /**
     * @return bool true if at least one of the types in this type set is `mixed` or `?mixed`
     *              Returns false for `non-null-mixed` and `non-empty-mixed` because those exclude some types.
     */
    public function hasMixedTypeStrict(): bool
    {
        foreach ($this->type_set as $type) {
            if (\get_class($type) === MixedType::class) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool true if at least one of the types in this type set is `mixed` or `?mixed`
     *              Returns true for `non-null-mixed` and `non-empty-mixed` as well.
     */
    public function hasMixedOrNonEmptyMixedType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof MixedType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Flatten literals in keys and values of top-level array shapes into non-literal types (but not standalone literals)
     * E.g. convert array{2:array{key:'value'}} to array<int,array{key:'value'}>
     */
    public function withFlattenedTopLevelArrayShapeTypeInstances(): UnionType
    {
        if (!$this->hasArrayShapeTypeInstances()) {
            return $this;
        }
        return UnionType::of(
            self::withFlattenedTopLevelArrayShapeTypeInstancesForSet($this->type_set),
            self::withFlattenedTopLevelArrayShapeTypeInstancesForSet($this->real_type_set)
        );
    }

    /**
     * Convert non-empty-array, etc. to array.
     *
     * This reflects a change that removes elements from an array.
     * @see withFlattenedTopLevelArrayShapeTypeInstances
     */
    public function withPossiblyEmptyArrays(): UnionType
    {
         return $this->asMappedUnionType(static function (Type $type): Type {
            if ($type instanceof NonEmptyArrayInterface) {
                return $type->asPossiblyEmptyArrayType();
            }
             return $type;
         });
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function withFlattenedTopLevelArrayShapeTypeInstancesForSet(array $type_set): array
    {
        $result = [];
        $has_other_array_type = false;
        $empty_array_shape_type = null;
        foreach ($type_set as $type) {
            if ($type instanceof ArrayShapeType) {
                if (\count($type->getFieldTypes()) === 0) {
                    $empty_array_shape_type = $type;
                    continue;
                }
                $has_other_array_type = true;
                foreach ($type->withFlattenedTopLevelArrayShapeTypeInstances() as $type_part) {
                    $result[] = $type_part;
                }
            } else {
                $result[] = $type;
                if ($type instanceof ArrayType) {
                    $has_other_array_type = true;
                }
            }
        }
        if ($empty_array_shape_type) {
            $is_nullable = $empty_array_shape_type->isNullable();
            if (!$has_other_array_type) {
                $result[] = ArrayType::instance($is_nullable);
            } else {
                foreach ($result as $i => $type) {
                    if ($type instanceof NonEmptyListType) {
                        $type = $type->asPossiblyEmptyArrayType();
                        $result[$i] = $type;
                    }
                    if ($is_nullable) {
                        $result[$i] = $type->withIsNullable(true);
                    }
                }
            }
        }
        return \array_values($result);
    }

    /**
     * Flatten literals in keys and values into non-literal types (but not standalone literals)
     * E.g. convert array{2:3} to array<int,string>
     */
    public function withFlattenedArrayShapeTypeInstances(): UnionType
    {
        if (!$this->hasArrayShapeTypeInstances()) {
            return $this;
        }
        return UnionType::of(
            self::withFlattenedArrayShapeTypeInstancesForSet($this->type_set),
            self::withFlattenedArrayShapeTypeInstancesForSet($this->real_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function withFlattenedArrayShapeTypeInstancesForSet(array $type_set): array
    {
        $result = [];
        $has_other_array_type = false;
        $empty_array_shape_type = null;
        foreach ($type_set as $type) {
            if ($type->hasArrayShapeTypeInstances()) {
                if ($type instanceof ArrayShapeType) {
                    if (\count($type->getFieldTypes()) === 0) {
                        $empty_array_shape_type = $type;
                        continue;
                    }
                }
                $has_other_array_type = true;
                foreach ($type->withFlattenedArrayShapeOrLiteralTypeInstances() as $type_part) {
                    $result[] = $type_part;
                }
            } else {
                $result[] = $type;
                if ($type instanceof ArrayType) {
                    $has_other_array_type = true;
                }
            }
        }
        if ($empty_array_shape_type && !$has_other_array_type) {
            $result[] = ArrayType::instance($empty_array_shape_type->isNullable());
        }
        return \array_values($result);
    }

    /**
     * Flatten literals in keys and values into non-literal types (as well as standalone literals)
     * E.g. convert array{2:3} to array<int,string>, 'somestring' to string, etc.
     */
    public function withFlattenedArrayShapeOrLiteralTypeInstances(): UnionType
    {
        if (!$this->hasArrayShapeOrLiteralTypeInstances()) {
            return $this;
        }

        return UnionType::of(
            self::withFlattenedArrayShapeOrLiteralTypeInstancesForSet($this->type_set),
            self::withFlattenedArrayShapeOrLiteralTypeInstancesForSet($this->real_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type>
     */
    private static function withFlattenedArrayShapeOrLiteralTypeInstancesForSet(array $type_set): array
    {
        $result = [];
        $has_other_array_type = false;
        $empty_array_shape_type = null;
        foreach ($type_set as $type) {
            if ($type->hasArrayShapeOrLiteralTypeInstances()) {
                if ($type instanceof ArrayShapeType) {
                    if (\count($type->getFieldTypes()) === 0) {
                        $empty_array_shape_type = $type;
                        continue;
                    }
                }
                foreach ($type->withFlattenedArrayShapeOrLiteralTypeInstances() as $type_part) {
                    $result[] = $type_part;
                }
            } else {
                $result[] = $type;
            }
            if ($type instanceof ArrayType) {
                $has_other_array_type = true;
            }
        }
        if ($empty_array_shape_type && !$has_other_array_type) {
            $result[] = ArrayType::instance($empty_array_shape_type->isNullable());
        }
        // Issue #4533: If we have both array{} and non-empty-array types, convert non-empty-array to array
        // to avoid false positives in MoreSpecificElementTypePlugin.
        // array{} | non-empty-array<K,V> is semantically equivalent to array<K,V>
        if ($empty_array_shape_type && $has_other_array_type) {
            foreach ($result as $i => $type) {
                if ($type instanceof NonEmptyArrayInterface) {
                    $result[$i] = $type->asPossiblyEmptyArrayType();
                }
            }
        }
        return \array_values($result);
    }

    /**
     * Returns this union type after an operation that converts arrays to associative arrays is applied.
     */
    public function withAssociativeArrays(bool $can_reduce_size): UnionType
    {
        return UnionType::of(
            self::withAssociativeArraysForSet($this->type_set, $can_reduce_size),
            self::withAssociativeArraysForSet($this->real_type_set, $can_reduce_size)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> with all array types as associative arrays or array shapes
     */
    private static function withAssociativeArraysForSet(array $type_set, bool $can_reduce_size): array
    {
        foreach ($type_set as $i => $type) {
            if (!$type instanceof ArrayType) {
                continue;
            }
            if ($type instanceof ArrayShapeType) {
                continue;
            }
            $type_set[$i] = $type->asAssociativeArrayType($can_reduce_size);
        }
        return $type_set;
    }

    /**
     * Returns this union type after an operation that converts arrays with integer keys to lists is applied.
     * (e.g. array_unshift, array_merge)
     */
    public function withIntegerKeyArraysAsLists(): UnionType
    {
        return UnionType::of(
            self::withIntegerKeyArraysAsListsForSet($this->type_set),
            self::withIntegerKeyArraysAsListsForSet($this->real_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> with all array types as lists, or as arrays with mixed or string keys
     */
    private static function withIntegerKeyArraysAsListsForSet(array $type_set): array
    {
        foreach ($type_set as $i => $type) {
            if (!$type instanceof ArrayType) {
                continue;
            }
            $type_set[$i] = $type->convertIntegerKeyArrayToList();
        }
        return $type_set;
    }

    /**
     * Used to check if any type in this param type should be replaced
     * by more specific types of arguments, in non-quick mode
     */
    public function shouldBeReplacedBySpecificTypes(): bool
    {
        if ($this->isEmpty()) {
            // We don't know anything about this type, this should be replaced by more specific argument types.
            return true;
        }
        return $this->hasTypeMatchingCallback(static function (Type $type): bool {
            return $type->shouldBeReplacedBySpecificTypes();
        });
    }

    /**
     * Removes $field_key from the fields of top-level array shapes of this union type.
     *
     * @param int|string|float|bool $field_key
     */
    public function withoutArrayShapeField($field_key): UnionType
    {
        return $this->asMappedUnionType(static function (Type $type) use ($field_key): Type {
            if ($type instanceof ArrayShapeType) {
                return $type->withoutField($field_key);
            }
            return $type;
        });
    }

    /**
     * Mark this union type as being possibly undefined.
     * This is used for union types of variables and for values of array shapes.
     *
     * @suppress PhanAccessReadOnlyProperty this is the only way to set is_possibly_undefined
     */
    public function withIsPossiblyUndefined(bool $is_possibly_undefined): UnionType
    {
        if (!$is_possibly_undefined) {
            return $this;
        }
        // TODO: Would using [NullType] make more sense here?
        $result = new AnnotatedUnionType($this->type_set, true, $this->real_type_set);
        $result->is_possibly_undefined = $is_possibly_undefined;
        return $result;
    }

    /**
     * Mark this union type as being possibly definitely undefined.
     * This is used for properties (of $this) and is planned for local variables.
     *
     * Base implementation. Overridden by AnnotatedUnionType.
     * @suppress PhanAccessReadOnlyProperty this is the only way to set is_possibly_undefined
     */
    public function withIsDefinitelyUndefined(): UnionType
    {
        $result = new AnnotatedUnionType($this->type_set, true, $this->real_type_set);
        $result->is_possibly_undefined = AnnotatedUnionType::DEFINITELY_UNDEFINED;
        return $result;
    }

    /**
     * Base implementation. Overridden by AnnotatedUnionType.
     * Used for fields of array shapes.
     *
     * This is distinct from null - The array shape offset potentially doesn't exist at all, which is different from existing and being null.
     */
    public function isPossiblyUndefined(): bool
    {
        return false;
    }

    /**
     * Base implementation. Overridden by AnnotatedUnionType.
     *
     * Used for properties(tracking unset of $this) and planned for variables.
     */
    public function isDefinitelyUndefined(): bool
    {
        return false;
    }

    /**
     * Returns true if at least one of the types in this union type is a class-like defining the method __toString()
     *
     * Callers should convert union types to the expanded union types first.
     * TODO: is that necessary?
     */
    public function hasClassWithToStringMethod(CodeBase $code_base, Context $context): bool
    {
        try {
            foreach ($this->asClassList($code_base, $context) as $clazz) {
                // NOTE: It's possible for an internal class to cast to string without implementing __toString.
                // (PHP implements that in more places)
                // The $is_direct to hasMethodWithName currently doesn't matter one way or another for that.
                if ($clazz->hasMethodWithName($code_base, "__toString", false)) {
                    return true;
                }
            }
        } catch (CodeBaseException) {
            // Swallow "Cannot find class", go on to emit issue
        }
        return false;
    }

    /**
     * Returns true if the union type is exclusively generators
     */
    public function isExclusivelyGenerators(): bool
    {
        foreach ($this->type_set as $type) {
            if (!$type->isGenerator()) {
                return false;
            }
        }
        return \count($this->type_set) > 0;
    }

    /**
     * Gets the type of this converted to a generator.
     * E.g. converts the type of an iterable/array/Generator `$x`
     * to the type of a generator with the implementation `yield from $x`
     */
    public function asGeneratorTemplateType(): Type
    {
        $fallback_values = UnionType::empty();
        $fallback_keys = UnionType::empty();

        foreach ($this->type_set as $type) {
            if ($type->isGenerator()) {
                if ($type->hasTemplateParameterTypes()) {
                    return $type;
                }
            }
            // TODO: support Iterator<T> or Traversable<T> or iterable<T>
            if ($type instanceof GenericArrayType) {
                $fallback_values = $fallback_values->withType($type->genericArrayElementType());
                $key_type = $type->getKeyType();
                if ($key_type === GenericArrayType::KEY_INT) {
                    $fallback_keys = $fallback_keys->withType(IntType::instance(false));
                } elseif ($key_type === GenericArrayType::KEY_STRING) {
                    $fallback_keys = $fallback_keys->withType(StringType::instance(false));
                }
            } elseif ($type instanceof ArrayShapeType && $type->isNotEmptyArrayShape()) {
                $fallback_values = $fallback_values->withUnionType($type->genericArrayElementUnionType());
                $fallback_keys = $fallback_keys->withUnionType(GenericArrayType::unionTypeForKeyType($type->getKeyType()));
            }
        }

        // @phan-suppress-next-line PhanThrowTypeAbsentForCall
        $result = Type::fromFullyQualifiedString('\Generator');
        if ($fallback_keys->typeCount() > 0 || $fallback_values->typeCount() > 0) {
            $template_types = $fallback_keys->typeCount() > 0 ? [$fallback_keys, $fallback_values] : [$fallback_values];
            $result = $result->fromType($result, $template_types);
        }
        return $result;
    }

    /**
     * @return Generator<Type,Type> ($outer_type => $inner_type)
     *
     * This includes classes, StaticType (and "self"), and TemplateType.
     * This includes duplicate definitions
     * TODO: Warn about Closure Declarations with invalid parameters...
     *
     * TODO: Use different helper for GoToDefinitionRequest
     */
    public function getReferencedClasses(): Generator
    {
        foreach ($this->withFlattenedArrayShapeOrLiteralTypeInstances()->getTypeSet() as $outer_type) {
            foreach ($outer_type->getReferencedClasses() as $type) {
                yield $outer_type => $type;
            }
        }
    }

    /**
     * @return UnionType the union type of applying the minus operator to an expression with this union type
     */
    public function applyUnaryMinusOperator(): UnionType
    {
        return $this->applyNumericOperation(static function (float|int $value): ScalarType {
            $result = -$value;
            if (\is_int($result)) {
                return LiteralIntType::instanceForValue($result, false);
            }
            // -INT_MIN is a float.
            return LiteralFloatType::instanceForValue($result, false);
        }, static function (IntType $type): IntType {
            // e.g. -positive-int is negative-int
            return IntType::computeNegatedType($type);
        });
    }

    /**
     * @return UnionType the union type of applying the unary bitwise not operator to an expression with this union type
     */
    public function applyUnaryBitwiseNotOperator(): UnionType
    {
        return UnionType::of(
            self::applyUnaryBitwiseNotOperatorToList($this->type_set, false),
            self::applyUnaryBitwiseNotOperatorToList($this->real_type_set, true)
        );
    }

    /**
     * @param list<Type> $type_set
     * @return list<IntType|StringType>
     */
    private static function applyUnaryBitwiseNotOperatorToList(array $type_set, bool $is_real): array
    {
        if (!$type_set) {
            // Can be int|string
            // TODO: Add a plugin to infer the result of typeSetFromString on union types of literals
            // @phan-suppress-next-line PhanTypeMismatchReturn
            return UnionType::typeSetFromString($is_real ? 'int|string' : 'int');
        }
        $result = [];
        foreach ($type_set as $type) {
            // ~null is an error, don't check isNullable()
            if ($type instanceof LiteralTypeInterface) {
                try {
                    $value = $type->getValue();
                    if (\is_float($value)) {
                        $value = (int)$value;
                    }
                    // throws error for bool/null
                    $value = ~$value;
                } catch (\Error) {
                    continue;
                }

                if (is_int($value)) {
                    $result[] = LiteralIntType::instanceForValue($value, false);
                } else {
                    $result[] = LiteralStringType::instanceForValue($value, false);
                }
                continue;
            }
            if ($type instanceof IntType || $type instanceof FloatType) {
                $result[] = IntType::instance(false);
            } elseif ($type instanceof StringType || $type instanceof CallableType) {
                $result[] = StringType::instance(false);
            } elseif ($type instanceof MixedType) {
                $result[] = StringType::instance(false);
                $result[] = IntType::instance(false);
            }
            // Not going to bother with objects for now
        }
        return $result ?: self::intOrStringTypeSet();
    }

    /**
     * Returns the boolean negation of this type.
     */
    public function applyUnaryNotOperator(): UnionType
    {
        return UnionType::of(
            self::applyUnaryNotOperatorToList($this->type_set),
            self::applyUnaryNotOperatorToList($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function applyUnaryNotOperatorToList(array $type_set): array
    {
        $contains_falsey = false;
        $contains_truthy = false;
        foreach ($type_set as $type) {
            if ($type->isPossiblyFalsey()) {
                $contains_falsey = true;
            }
            if ($type->isPossiblyTruthy()) {
                $contains_truthy = true;
            }
            if ($contains_falsey && $contains_truthy) {
                return UnionType::typeSetFromString('bool');
            }
        }
        if ($contains_truthy) {
            return UnionType::typeSetFromString('false');
        } elseif ($contains_falsey) {
            return UnionType::typeSetFromString('true');
        }
        return UnionType::typeSetFromString('bool');
    }

    /**
     * Returns the boolean cast of this type
     */
    public function applyBoolCast(): UnionType
    {
        return UnionType::of(
            self::applyBoolCastToList($this->type_set),
            self::applyBoolCastToList($this->real_type_set)
        );
    }

    /**
     * @param Type[] $type_set
     * @return list<Type>
     */
    private static function applyBoolCastToList(array $type_set): array
    {
        $contains_falsey = false;
        $contains_truthy = false;
        foreach ($type_set as $type) {
            if ($type->isPossiblyFalsey()) {
                $contains_falsey = true;
            }
            if ($type->isPossiblyTruthy()) {
                $contains_truthy = true;
            }
            if ($contains_falsey && $contains_truthy) {
                return UnionType::typeSetFromString('bool');
            }
        }
        if ($contains_truthy) {
            return UnionType::typeSetFromString('true');
        } elseif ($contains_falsey) {
            return UnionType::typeSetFromString('false');
        }
        return UnionType::typeSetFromString('bool');
    }

    /**
     * @return list<IntType|StringType>
     * @suppress PhanPartialTypeMismatchReturn not able to infer subclass from typeSetFromString
     */
    private static function intOrStringTypeSet(): array
    {
        static $types;
        return $types ?? ($types = UnionType::typeSetFromString('int|string'));
    }

    /**
     * @return UnionType the union type of applying the unary plus operator to an expression with this union type
     */
    public function applyUnaryPlusOperator(): UnionType
    {
        /** @param int|float $value */
        return $this->applyNumericOperation(static function (float|int $value): ScalarType {
            $result = +$value;
            if (\is_int($result)) {
                return LiteralIntType::instanceForValue($result, false);
            }
            return LiteralFloatType::instanceForValue($result, false);
        });
    }

    /**
     * @param Closure(int|float): ScalarType $operation
     */
    private function applyNumericOperation(Closure $operation, ?Closure $int_type_operation = null): UnionType
    {
        return UnionType::of(
            self::applyNumericOperationToList($this->type_set, $operation, $int_type_operation),
            self::applyNumericOperationToList($this->real_type_set, $operation, $int_type_operation)
        );
    }

    /**
     * @param List<Type> $type_set
     * @param Closure(int|float): ScalarType $operation
     * @param ?Closure(IntType): IntType $int_type_operation the result for non-literal int types (e.g. positive-int), if known
     * @return list<ScalarType>
     */
    private static function applyNumericOperationToList(array $type_set, Closure $operation, ?Closure $int_type_operation = null): array
    {
        $result = [];
        $needs_int_fallback = false;
        $needs_float_fallback = false;
        foreach ($type_set as $type) {
            if ($type->isNullable()) {
                $result[] = LiteralIntType::instanceForValue(0, false);
            }
            if ($type instanceof LiteralIntType || $type instanceof LiteralFloatType) {
                $result[] = $operation($type->getValue());
            } else {
                if ($type instanceof LiteralStringType) {
                    if (\is_numeric($type->getValue())) {
                        $result[] = $operation(+$type->getValue());
                    } else {
                        // TODO: Could warn about non-numeric operand instead
                        $result[] = LiteralIntType::instanceForValue(0, false);
                    }
                    continue;
                }
                if ($type instanceof IntType) {
                    if ($int_type_operation !== null) {
                        $result[] = $int_type_operation($type);
                    } else {
                        $needs_int_fallback = true;
                    }
                    continue;
                }
                if ($type instanceof FloatType) {
                    $needs_float_fallback = true;
                    continue;
                }
                $needs_float_fallback = true;
                $needs_int_fallback = true;
            }
        }
        if ($needs_float_fallback) {
            $result[] = FloatType::instance(false);
        }
        if ($needs_int_fallback) {
            $result[] = IntType::instance(false);
        }
        if (!$result) {
            // @phan-suppress-next-line PhanTypeMismatchReturn
            return UnionType::typeSetFromString('int|float');
        }
        return $result;
    }

    /**
     * @return ?string|?float|?int|bool|null
     * If this union type can be represented by a single scalar value,
     * then this returns that scalar value.
     *
     * Otherwise, this returns null.
     */
    public function asSingleScalarValueOrNull()
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return null;
        }
        $type = \reset($type_set);
        switch (\get_class($type)) {
            case LiteralIntType::class:
                return $type->isNullable() ? null : $type->getValue();
            case LiteralFloatType::class:
                return $type->isNullable() ? null : $type->getValue();
            case LiteralStringType::class:
                return $type->isNullable() ? null : $type->getValue();
            case FalseType::class:
                return false;
            case TrueType::class:
                return true;
            // case NullType::class:
            // case VoidType::class:
            default:
                return null;
        }
    }

    /**
     * @return ?string|?float|?int|bool|null|?UnionType
     * If this union type can be represented by a single scalar value or null,
     * then this returns that scalar value.
     *
     * Otherwise, this returns $this.
     */
    public function asSingleScalarValueOrNullOrSelf()
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return $this;
        }
        $type = \reset($type_set);
        if ($type->isNullable()) {
            return ($type instanceof NullType || $type instanceof VoidType) ? null : $this;
        }
        switch (\get_class($type)) {
            case LiteralIntType::class:
            case LiteralStringType::class:
                return $type->getValue();
            case FalseType::class:
                return false;
            case TrueType::class:
                return true;
            default:
                return $this;
        }
    }

    /**
     * If this union type can be represented by a single scalar value or null,
     * then this returns true.
     */
    public function isSingleScalarValue(): bool
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return false;
        }
        $type = \reset($type_set);
        if ($type->isNullable()) {
            return $type instanceof NullType || $type instanceof VoidType;
        }
        return $type instanceof LiteralTypeInterface;
    }

    /**
     * @return ?array|?string|?float|?int|bool|null|?UnionType
     * If this union type can be represented by a PHP value or null,
     * then this returns that PHP value.
     *
     * Otherwise, this returns $this.
     */
    public function asValueOrNullOrSelf()
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return $this;
        }
        $type = \reset($type_set);
        if ($type->isNullable()) {
            return ($type instanceof NullType || $type instanceof VoidType) ? null : $this;
        }
        switch (\get_class($type)) {
            case ArrayShapeType::class:
                return $type->asArrayLiteralOrNull() ?? $this;
            case LiteralIntType::class:
                return $type->getValue();
            case LiteralStringType::class:
                return $type->getValue();
            case FalseType::class:
                return false;
            case TrueType::class:
                return true;
            case NullType::class:
                return null;
            default:
                return $this;
        }
    }

    /**
     * @return list<string>
     * Returns a list of known strings for LiteralStringType instances in this union type.
     * E.g. for `?'foo'|?'bar'|?false|?T`, returns `['foo', 'bar']`
     * @suppress PhanUnreferencedPublicMethod provided for plugins
     */
    public function asStringScalarValues(): array
    {
        $result = [];
        foreach ($this->type_set as $type) {
            if ($type instanceof LiteralStringType) {
                $result[] = $type->getValue();
            }
        }
        return $result;
    }

    /**
     * @return list<int>
     * Returns a list of known integers for LiteralIntType instances in this union type.
     * E.g. for `?11|?2|?false|?T`, returns `[11, 2]`
     * @suppress PhanUnreferencedPublicMethod provided for plugins
     */
    public function asIntScalarValues(): array
    {
        $result = [];
        foreach ($this->type_set as $type) {
            if ($type instanceof LiteralIntType) {
                $result[] = $type->getValue();
            }
        }
        return $result;
    }

    /**
     * @return ?list<?int|?bool|?string|?float>
     * Returns a list of known scalars that this union type could be.
     * E.g. for `?11|?2|?false|?'str'|?T`, returns `[11, 2, false, 'str', null]`
     *
     * If $strict is true, this will return null if there are non-scalar types.
     * @suppress PhanUnreferencedPublicMethod provided for plugins
     */
    public function asScalarValues(bool $strict = false): ?array
    {
        $result = [];
        $has_null = false;
        $has_false = false;
        $has_true = false;
        foreach ($this->type_set as $type) {
            if ($type->isNullable()) {
                $has_null = true;
            }
            switch (\get_class($type)) {
                case LiteralIntType::class:
                case LiteralFloatType::class:
                case LiteralStringType::class:
                    $result[] = $type->getValue();
                    break;
                case FalseType::class:
                    $has_false = true;
                    break;
                case TrueType::class:
                    $has_true = true;
                    break;
                case BoolType::class:
                    $has_true = true;
                    $has_false = true;
                    break;
                case NullType::class:
                case VoidType::class:
                    // already set $has_null = true;
                    break;
                default:
                    if ($strict) {
                        return null;
                    }
                    break;
            }
        }
        if ($has_null) {
            $result[] = null;
        }
        if ($has_false) {
            $result[] = false;
        }
        if ($has_true) {
            $result[] = true;
        }
        return $result;
    }

    /**
     * Returns true if this contains a type that is definitely nullable or a non-object.
     * e.g. returns true for ?T, T|false, T|array
     *      returns false for T|callable, object, T|iterable, etc.
     */
    public function containsDefiniteNonObjectType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullableLabeled() || $type->isDefiniteNonObjectType()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if this contains a type that is definitely nullable or a non-object/non-string.
     * e.g. returns true for ?T, T|false, T|array
     *      returns false for T|callable, object, T|iterable, etc.
     */
    public function containsDefiniteNonObjectAndNonClassType(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullableLabeled() || ($type->isDefiniteNonObjectType() && !$type instanceof StringType)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if at least one type in this union type definitely can't be cast to `callable`
     */
    public function containsDefiniteNonCallableType(CodeBase $code_base): bool
    {
        foreach ($this->type_set as $type) {
            if ($type->isNullableLabeled() || $type->isDefiniteNonCallableType($code_base)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if either (1) this is the empty type, or (2) at least one type in this union type can't be ruled out as being callable.
     */
    public function hasPossiblyCallableType(CodeBase $code_base): bool
    {
        foreach ($this->type_set as $type) {
            if (!$type->isDefiniteNonCallableType($code_base)) {
                return true;
            }
        }
        return \count($this->type_set) === 0;
    }

    /**
     * Returns the union type resulting from applying the `++`/`--` operator to an expression with union type.
     * TODO: Compute the real type set
     */
    public function getTypeAfterIncOrDec(): UnionType
    {
        $result = UnionType::empty();
        foreach ($this->type_set as $type) {
            $result = $result->withUnionType($type->getTypeAfterIncOrDec());
        }
        return $result;
    }

    /**
     * @param TemplateType $template_type the template type that this union type is being searched for
     * @param ?UnionType $declared_union_type the type of the parameter as it was declared in phpdoc, if this type is that type with
     * the types of the default value of the parameter added (`T|array` for `(at)param T $x = []`): only the types in the declared type
     * other than the template type are not candidates for it (see withArgumentTypesOfOtherTypesExcluded())
     *
     * @return ?Closure(UnionType, Context):UnionType a closure to map types to the template type wherever it was in the original union type
     */
    public function getTemplateTypeExtractorClosure(CodeBase $code_base, TemplateType $template_type, ?UnionType $declared_union_type = null): ?Closure
    {
        $closure = null;
        $accepts_any_string = null;
        foreach ($this->type_set as $type) {
            if ($type instanceof ClassStringType) {
                // For `class-string<T>|string`, a string literal that is not a declared class is only a string, not T.
                $accepts_any_string ??= $this->hasTypeAcceptingAnyString();
                $type_closure = $type->getTemplateTypeExtractorClosureForClassNames($code_base, $template_type, $accepts_any_string);
            } else {
                $type_closure = $type->getTemplateTypeExtractorClosure($code_base, $template_type);
                if ($type_closure && $type instanceof TemplateType) {
                    $function_like_arm = $this->functionLikeTypeKindUsingTemplateType($template_type);
                    if ($function_like_arm !== null) {
                        // For `Closure(): T|T`, a closure argument is the closure, and not T: T is the return type of the closure.
                        // For `callable(): T|T`, the same is true for any callable type (`callable(): int`, `Closure`).
                        // (For `Closure(): T|T`, a callable that is not a Closure, such as an array callable, may be a T)
                        $only_closures = $function_like_arm === ClosureDeclarationType::class;
                        $type_closure = static function (UnionType $union_type, Context $context) use ($type_closure, $only_closures): UnionType {
                            $removed_nullable = false;
                            $filtered = $union_type->makeFromFilter(static function (Type $type) use ($only_closures, &$removed_nullable): bool {
                                if ($only_closures) {
                                    $keep = !($type instanceof ClosureType || $type instanceof ClosureDeclarationType);
                                } else {
                                    $keep = !($type instanceof ClosureType || $type instanceof FunctionLikeDeclarationType);
                                }
                                if (!$keep && $type->isNullable()) {
                                    $removed_nullable = true;
                                }
                                return $keep;
                            });
                            if ($removed_nullable && !$filtered->containsNullable()) {
                                // `?Closure(): int` is `Closure(): int|null`: the null is not a closure, and may be a T.
                                $filtered = $filtered->withType(NullType::instance(false));
                            }
                            return $type_closure($filtered, $context);
                        };
                    }
                }
            }
            $closure = TemplateType::combineParameterClosures($closure, $type_closure);
        }
        return $closure ? ($declared_union_type ?? $this)->withArgumentTypesOfOtherTypesExcluded($code_base, $template_type, $closure) : null;
    }

    /**
     * For a union type such as `T|null`, `TCollection|Entity|null` or `T|array|class-string<T>`, the types of an argument that
     * the types of this union type without the template type accept (`null`, `Entity`, `array`) are not candidates for the template type:
     * $closure (which extracts the template type) is called with the other types of the argument.
     * If nothing is left (e.g. `null` for `T|null`), the template type is not inferred from the argument.
     * (An argument type that the types with the template type nested in them also accept, such as a class name for `class-string<T>|string`,
     * is kept)
     *
     * Likewise, for a union type such as `T|class-string<T>`, `T|list<T>` or `(callable(T): bool)|T`, an argument type that a type
     * with the template type nested in it accepts (`'Foo'`, `list<Foo>`, a Closure) is not a candidate for `T` itself:
     * the template type is inferred from that type (`Foo`).
     *
     * @param Closure(UnionType, Context):UnionType $closure the closure extracting the template type from an argument for this union type
     * @return Closure(UnionType, Context):UnionType
     */
    private function withArgumentTypesOfOtherTypesExcluded(CodeBase $code_base, TemplateType $template_type, Closure $closure): Closure
    {
        if (\count($this->type_set) < 2) {
            return $closure;
        }
        $template_type = $template_type->withIsNullable(false);
        $bare_template_type = null;
        $other_types = [];
        $template_types = [];
        // The other template types in this union type (`TReason` in `TReason|TPromise`)
        $sibling_template_types = [];
        foreach ($this->type_set as $type) {
            if ($type instanceof TemplateType) {
                if ($type->withIsNullable(false) === $template_type) {
                    $bare_template_type = $type;
                } else {
                    $sibling_template_types[] = $type;
                }
                continue;
            }
            if ($type->asPHPDocUnionType()->usesTemplateType($template_type)) {
                $template_types[] = $type;
            } else {
                $other_types[] = $type;
            }
        }
        $template_union_type = null;
        if ($template_types) {
            // e.g. `class-string` for `class-string<T>`, `iterable<mixed,mixed>` for `iterable<TKey,TValue>`
            $template_union_type = UnionType::of($template_types);
            $mixed_type_map = [];
            foreach ($template_union_type->getTypesRecursively() as $type) {
                if ($type instanceof TemplateType) {
                    // (The bound of a template type, so that `class-string<UserCondition>` is wholly accepted by `class-string<T>`
                    // for `(at)template T of Condition`)
                    $bound = $type->getBoundUnionType();
                    $mixed_type_map[$type->getName()] = $bound && !$bound->isEmpty() && !$bound->hasTemplateTypeRecursive() ? $bound : MixedType::instance(false)->asPHPDocUnionType();
                }
            }
            $template_union_type = $template_union_type->withTemplateParameterTypeMap($mixed_type_map);
            if ($bare_template_type) {
                $bare_closure = $bare_template_type->getTemplateTypeExtractorClosure($code_base, $template_type);
                // (As in getTemplateTypeExtractorClosure(), with whether this whole union type accepts any string:
                // for `T|class-string<T>|string`, a string that is not a declared class is only a string)
                $nested_closure = null;
                $accepts_any_string = $this->hasTypeAcceptingAnyString();
                foreach ($template_types as $type) {
                    $nested_closure = TemplateType::combineParameterClosures(
                        $nested_closure,
                        $type instanceof ClassStringType
                            ? $type->getTemplateTypeExtractorClosureForClassNames($code_base, $template_type, $accepts_any_string)
                            : $type->getTemplateTypeExtractorClosure($code_base, $template_type)
                    );
                }
                if ($bare_closure && $nested_closure) {
                    $closure = static function (UnionType $argument_type, Context $context) use ($code_base, $bare_closure, $nested_closure, $template_union_type): UnionType {
                        $bare_argument_type = self::withoutArgumentTypesAcceptedBy($code_base, $argument_type, $template_union_type, null);
                        $result = $nested_closure($argument_type, $context);
                        if ($bare_argument_type && $bare_argument_type->isEmpty()) {
                            return $result;
                        }
                        return $bare_closure($bare_argument_type ?? $argument_type, $context)->withUnionType($result);
                    };
                }
            }
        }
        $bound = $template_type->getBoundUnionType();
        if ($bare_template_type && $sibling_template_types && $bound && !$bound->isEmpty()) {
            $closure = self::withArgumentTypesOfSiblingTemplateTypesExcluded($code_base, $closure, $bound, $sibling_template_types);
        }
        if (!$other_types) {
            return $closure;
        }
        $other_union_type = UnionType::of($other_types);
        return static function (UnionType $argument_type, Context $context) use ($code_base, $closure, $other_union_type, $template_union_type): UnionType {
            $remaining_type = self::withoutArgumentTypesAcceptedBy($code_base, $argument_type, $other_union_type, $template_union_type);
            if (!$remaining_type) {
                return $closure($argument_type, $context);
            }
            if ($remaining_type->isEmpty()) {
                return $remaining_type;
            }
            return $closure($remaining_type, $context);
        };
    }

    /**
     * For a template type with a bound in a union type with other template types (`(at)template TPromise of PromiseInterface`
     * in `TReason|TPromise`), the types of an argument that do not satisfy the bound are not candidates for it
     * if another of those template types accepts them (it has no bound, or they satisfy its bound).
     * If nothing is left, the template type is not inferred from the argument.
     *
     * @param Closure(UnionType, Context):UnionType $closure
     * @param list<TemplateType> $sibling_template_types
     * @return Closure(UnionType, Context):UnionType
     */
    private static function withArgumentTypesOfSiblingTemplateTypesExcluded(CodeBase $code_base, Closure $closure, UnionType $bound, array $sibling_template_types): Closure
    {
        return static function (UnionType $argument_type, Context $context) use ($code_base, $closure, $bound, $sibling_template_types): UnionType {
            $kept_types = [];
            $changed = false;
            foreach ($argument_type->getTypeSet() as $type) {
                if ($type instanceof MixedType || $type instanceof TemplateType) {
                    $kept_types[] = $type;
                    continue;
                }
                if ($type->isNullable() && !($type instanceof NullType)) {
                    // `?stdClass` is `stdClass|null`: each part goes to the template type that takes it
                    $non_null_type = $type->withIsNullable(false);
                    if (TemplateType::unionTypeSatisfiesBound($code_base, $non_null_type->asPHPDocUnionType(), $bound) &&
                        !TemplateType::unionTypeSatisfiesBound($code_base, NullType::instance(false)->asPHPDocUnionType(), $bound) &&
                        self::siblingTemplateTypeAccepts($code_base, NullType::instance(false)->asPHPDocUnionType(), $sibling_template_types)) {
                        $kept_types[] = $non_null_type;
                        $changed = true;
                        continue;
                    }
                }
                $type_as_union_type = $type->asPHPDocUnionType();
                if (!TemplateType::unionTypeSatisfiesBound($code_base, $type_as_union_type, $bound) &&
                    self::siblingTemplateTypeAccepts($code_base, $type_as_union_type, $sibling_template_types)) {
                    // e.g. an exception for `TReason|TPromise`
                    $changed = true;
                    continue;
                }
                $kept_types[] = $type;
            }
            if (!$changed) {
                return $closure($argument_type, $context);
            }
            if (!$kept_types) {
                return UnionType::empty();
            }
            return $closure(UnionType::of($kept_types), $context);
        };
    }

    /**
     * @param list<TemplateType> $sibling_template_types
     * @return bool true if one of $sibling_template_types has no bound, or $type satisfies its bound
     */
    private static function siblingTemplateTypeAccepts(CodeBase $code_base, UnionType $type, array $sibling_template_types): bool
    {
        foreach ($sibling_template_types as $sibling_template_type) {
            $sibling_bound = $sibling_template_type->getBoundUnionType();
            if (!$sibling_bound || $sibling_bound->isEmpty() || TemplateType::unionTypeSatisfiesBound($code_base, $type, $sibling_bound)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns true if every value of the argument type $type is accepted by one of the types of $accepting_type,
     * so that the argument belongs to that type of a parameter and not to a template type next to it
     * (`array{value:int}` takes `array{value:int}`, not `array{value:int|string}`).
     * Being able to cast is not enough: an array or a string can be cast to `callable`, a string to `class-string`,
     * and types that only overlap can be cast to each other. When this is not known, this returns false,
     * and the argument stays a candidate for the template type.
     */
    private static function isArgumentTypeWhollyAcceptedBy(CodeBase $code_base, Type $type, UnionType $accepting_type): bool
    {
        if ($type instanceof MixedType || $type instanceof TemplateType) {
            return false;
        }
        if ($type instanceof VoidType) {
            // The result of a void call is null. (VoidType stays nullable after withIsNullable(false), so the split below would not end.)
            $type = NullType::instance(false);
        }
        if ($type->isNullable() && !($type instanceof NullType)) {
            // `?Entity` is `Entity|null`: both parts must be accepted
            return self::isArgumentTypeWhollyAcceptedBy($code_base, $type->withIsNullable(false), $accepting_type) &&
                self::isArgumentTypeWhollyAcceptedBy($code_base, NullType::instance(false), $accepting_type);
        }
        foreach ($accepting_type->getTypeSet() as $accepting) {
            if (self::isArgumentTypeWhollyAcceptedByType($code_base, $type, $accepting)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Type $type a type that is not nullable (or null), mixed or a template type
     */
    private static function isArgumentTypeWhollyAcceptedByType(CodeBase $code_base, Type $type, Type $accepting): bool
    {
        if ($accepting instanceof MixedType) {
            if ($accepting instanceof NonNullMixedType) {
                // (`null` stays a candidate for the template type)
                return !($type instanceof NullType);
            }
            if ($accepting instanceof NonEmptyMixedType) {
                return $type instanceof NullType ? $accepting->isNullable() : !$type->isPossiblyFalsey();
            }
            return true;
        }
        if ($type instanceof NullType) {
            return $accepting instanceof NullType || $accepting->isNullable();
        }
        if ($accepting instanceof TemplateType) {
            return false;
        }
        if ($accepting instanceof CallableInterface || $accepting instanceof ClosureType || $accepting instanceof FunctionLikeDeclarationType) {
            if (!self::isCallableArgumentType($code_base, $type) ||
                !$type->asPHPDocUnionType()->canCastToUnionTypeWithoutConfig($accepting->withIsNullable(false)->asPHPDocUnionType(), $code_base)) {
                return false;
            }
            // A callable with another representation is not wholly a narrower kind of callable:
            // `callable(): int` may be an array or a string, so it is not wholly a `Closure`.
            if (($accepting instanceof ClosureType || $accepting instanceof ClosureDeclarationType) &&
                !($type instanceof ClosureType || $type instanceof ClosureDeclarationType)) {
                return false;
            }
            if ($accepting instanceof CallableStringType && !($type instanceof StringType)) {
                return false;
            }
            if ($accepting instanceof CallableArrayType && !($type instanceof ArrayType)) {
                return false;
            }
            if ($accepting instanceof CallableObjectType && !($type instanceof ClosureType || $type instanceof ClosureDeclarationType || $type->isObjectWithKnownFQSEN())) {
                return false;
            }
            if ($accepting instanceof FunctionLikeDeclarationType) {
                // `callable(): int` only takes a callable that is known to return an int
                // (`Closure(): T` is read as `Closure(): mixed` or `Closure(): bound` here, see withArgumentTypesOfOtherTypesExcluded())
                $accepting_return_type = $accepting->getUnionType();
                if (!$accepting_return_type->isEmpty() && !$accepting_return_type->hasMixedOrNonEmptyMixedType()) {
                    $return_type = self::getReturnTypeOfCallableArgumentType($code_base, $type);
                    return $return_type !== null && self::isArgumentUnionTypeWhollyAcceptedBy($code_base, $return_type, $accepting_return_type);
                }
            }
            return true;
        }
        if ($accepting instanceof ClassStringType) {
            return self::isClassStringWhollyAcceptedBy($code_base, $type, $accepting);
        }
        if ($accepting instanceof ArrayType) {
            return self::isArrayWhollyAcceptedBy($code_base, $type, $accepting);
        }
        if ($accepting instanceof ScalarType || $accepting instanceof ScalarRawType) {
            return self::isScalarWhollyAcceptedBy($type, $accepting);
        }
        if ($accepting instanceof ObjectType) {
            // `object`
            return \get_class($accepting) === ObjectType::class && ($type->isObjectWithKnownFQSEN() || $type instanceof ObjectType || $type instanceof ClosureType);
        }
        if ($accepting->isObjectWithKnownFQSEN() && $type->isObjectWithKnownFQSEN() && !($accepting instanceof StaticOrSelfType) && !($type instanceof StaticOrSelfType)) {
            return self::isObjectWhollyAcceptedBy($code_base, $type, $accepting);
        }
        // e.g. iterable, intersection types, int ranges: not known
        return false;
    }

    /**
     * `Entity` for `Entity`, `ProductCollection` for `EntityCollection`, `Box<Dog>` for `Box<Animal>`
     */
    private static function isObjectWhollyAcceptedBy(CodeBase $code_base, Type $type, Type $accepting): bool
    {
        $accepting_fqsen = FullyQualifiedClassName::fromType($accepting);
        $fqsen = FullyQualifiedClassName::fromType($type);
        if ($fqsen !== $accepting_fqsen) {
            if (!$code_base->hasClassWithFQSEN($fqsen) ||
                !$fqsen->asType()->asExpandedTypes($code_base)->hasType($accepting_fqsen->asType())) {
                return false;
            }
        }
        $accepting_parameters = $accepting->getTemplateParameterTypeList();
        if (!$accepting_parameters) {
            return true;
        }
        if ($fqsen !== $accepting_fqsen) {
            // The template parameter types of an ancestor are not checked: not known
            return false;
        }
        $parameters = $type->getTemplateParameterTypeList();
        foreach ($accepting_parameters as $i => $accepting_parameter) {
            if ($accepting_parameter->isEmpty() || $accepting_parameter->hasMixedOrNonEmptyMixedType()) {
                continue;
            }
            $parameter = $parameters[$i] ?? null;
            // The same template parameter types (template types are not assumed to be covariant: `Box<Dog>` is not wholly a `Box<Animal>`)
            if (!$parameter || !self::isArgumentUnionTypeWhollyAcceptedBy($code_base, $parameter, $accepting_parameter) ||
                !self::isArgumentUnionTypeWhollyAcceptedBy($code_base, $accepting_parameter, $parameter)) {
                return false;
            }
        }
        return true;
    }

    /**
     * `'x'` and `non-empty-string` for `string`, `1` for `int`, `'x'` for `'x'`, `true` for `bool`
     */
    private static function isScalarWhollyAcceptedBy(Type $type, Type $accepting): bool
    {
        if ($accepting instanceof LiteralTypeInterface) {
            if (\get_class($type) !== \get_class($accepting)) {
                return false;
            }
            // `true`, `false`, or the same literal int, float or string
            return !($accepting instanceof LiteralStringType || $accepting instanceof LiteralIntType || $accepting instanceof LiteralFloatType) ||
                // @phan-suppress-next-line PhanUndeclaredMethod the same class
                $type->getValue() === $accepting->getValue();
        }
        $accepting_class = \get_class($accepting);
        if ($accepting_class === BoolType::class) {
            return $type instanceof BoolType || $type instanceof TrueType || $type instanceof FalseType;
        }
        if (\in_array($accepting_class, [StringType::class, IntType::class, FloatType::class], true)) {
            // (Any string, also a literal or a class-string, is a string)
            return $type instanceof $accepting_class;
        }
        if ($accepting_class === ScalarRawType::class) {
            return $type instanceof ScalarType && !($type instanceof NullType);
        }
        if ($accepting instanceof IntRangeType) {
            // `int<2,3>` or `3` for `int<1,5>`
            [$min, $max] = $accepting->getIntBounds();
            if ($type instanceof LiteralIntType) {
                return $accepting->containsValue($type->getValue());
            }
            if (!($type instanceof IntRangeType)) {
                return false;
            }
            [$type_min, $type_max] = $type->getIntBounds();
            return ($min === null || ($type_min !== null && $type_min >= $min)) && ($max === null || ($type_max !== null && $type_max <= $max));
        }
        // e.g. non-empty-string, numeric-string: the same type only (the same object, for a type with parameters)
        return $type === $accepting->withIsNullable(false) || ($type instanceof $accepting_class && \get_class($type) === $accepting_class && !$type->getTemplateParameterTypeList() && !$accepting->getTemplateParameterTypeList() && !($type instanceof LiteralTypeInterface));
    }

    /**
     * A class-string whose class satisfies the type argument of `class-string<X>`, or the name of a declared class that does
     */
    private static function isClassStringWhollyAcceptedBy(CodeBase $code_base, Type $type, ClassStringType $accepting): bool
    {
        $accepting_class_type = $accepting->getTemplateParameterTypeList()[0] ?? null;
        if ($type instanceof LiteralStringType) {
            $name = $type->getValue();
            if (!self::isDeclaredClassName($code_base, $name)) {
                return false;
            }
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall checked above
            $class_type = FullyQualifiedClassName::fromFullyQualifiedString($name)->asType();
        } elseif ($type instanceof ClassStringType) {
            $class_union_type = $type->getTemplateParameterTypeList()[0] ?? null;
            if (!$class_union_type || $class_union_type->isEmpty()) {
                return !$accepting_class_type || $accepting_class_type->isEmpty() || $accepting_class_type->hasMixedOrNonEmptyMixedType();
            }
            if (!$accepting_class_type || $accepting_class_type->isEmpty() || $accepting_class_type->hasMixedOrNonEmptyMixedType()) {
                return true;
            }
            return self::isArgumentUnionTypeWhollyAcceptedBy($code_base, $class_union_type, $accepting_class_type);
        } else {
            return false;
        }
        if (!$accepting_class_type || $accepting_class_type->isEmpty() || $accepting_class_type->hasMixedOrNonEmptyMixedType()) {
            return true;
        }
        return self::isArgumentTypeWhollyAcceptedBy($code_base, $class_type, $accepting_class_type);
    }

    /**
     * `array{a:int}` for `array<string,int>`, `[1, 2]` and `list<int>` for `list<int>`, any array for `array`.
     * The keys must be keys of the accepting type, a list for a list, and non-empty for a non-empty array.
     */
    private static function isArrayWhollyAcceptedBy(CodeBase $code_base, Type $type, ArrayType $accepting): bool
    {
        if (!($type instanceof ArrayType)) {
            return false;
        }
        if (!($accepting instanceof GenericArrayInterface)) {
            // `array`
            return \get_class($accepting) === ArrayType::class;
        }
        if ($accepting instanceof ArrayShapeType) {
            return $type instanceof ArrayShapeType && self::isArrayShapeWhollyAcceptedBy($code_base, $type, $accepting);
        }
        if ($accepting instanceof AssociativeArrayType || !($type instanceof GenericArrayInterface)) {
            // `associative-array<...>`, or an array without known keys and elements
            return false;
        }
        if ($accepting instanceof NonEmptyArrayInterface && !self::isNonEmptyArgumentArray($type)) {
            return false;
        }
        if ($accepting instanceof ListType && !self::isListArgumentArray($type)) {
            return false;
        }
        $accepting_key_type = $accepting instanceof GenericArrayType ? $accepting->getKeyType() : GenericArrayType::KEY_MIXED;
        $key_type = $type instanceof GenericArrayType || $type instanceof ArrayShapeType ? $type->getKeyType() : GenericArrayType::KEY_MIXED;
        if (($key_type & $accepting_key_type) !== $key_type) {
            return false;
        }
        if ($type instanceof ArrayShapeType && !$type->getFieldTypes()) {
            // `array{}` has no elements
            return true;
        }
        return self::isArgumentUnionTypeWhollyAcceptedBy($code_base, $type->genericArrayElementUnionType(), $accepting->genericArrayElementUnionType());
    }

    private static function isNonEmptyArgumentArray(Type $type): bool
    {
        if ($type instanceof NonEmptyArrayInterface) {
            return true;
        }
        if ($type instanceof ArrayShapeType) {
            foreach ($type->getFieldTypes() as $field_type) {
                if (!$field_type->isPossiblyUndefined()) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function isListArgumentArray(Type $type): bool
    {
        if ($type instanceof ListType) {
            return true;
        }
        if ($type instanceof ArrayShapeType) {
            $expected_key = 0;
            foreach ($type->getFieldTypes() as $key => $field_type) {
                if ($key !== $expected_key++ || $field_type->isPossiblyUndefined()) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Returns true if every type of $argument_type is wholly accepted by $accepting_type (see isArgumentTypeWhollyAcceptedBy())
     */
    private static function isArgumentUnionTypeWhollyAcceptedBy(CodeBase $code_base, UnionType $argument_type, UnionType $accepting_type): bool
    {
        if ($accepting_type->isEmpty()) {
            return true;
        }
        if ($argument_type->isEmpty()) {
            return false;
        }
        foreach ($argument_type->getTypeSet() as $type) {
            if (!self::isArgumentTypeWhollyAcceptedBy($code_base, $type, $accepting_type)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if the array shape $type has only fields of $accepting, with types that the types of those fields wholly accept,
     * and has the fields that $accepting requires (a field that may be missing is not a required field)
     */
    private static function isArrayShapeWhollyAcceptedBy(CodeBase $code_base, ArrayShapeType $type, ArrayShapeType $accepting): bool
    {
        $accepting_fields = $accepting->getFieldTypes();
        $fields = $type->getFieldTypes();
        foreach ($fields as $key => $field_type) {
            $accepting_field_type = $accepting_fields[$key] ?? null;
            if (!$accepting_field_type) {
                return false;
            }
            if ($field_type->isPossiblyUndefined() && !$accepting_field_type->isPossiblyUndefined()) {
                // `array{x?:int}` for `array{x:int}`
                return false;
            }
            if (!self::isArgumentUnionTypeWhollyAcceptedBy($code_base, $field_type->withIsPossiblyUndefined(false), $accepting_field_type->withIsPossiblyUndefined(false))) {
                return false;
            }
        }
        foreach ($accepting_fields as $key => $accepting_field_type) {
            if (!isset($fields[$key]) && !$accepting_field_type->isPossiblyUndefined()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true if $type is a value that is meant as a callable: a closure, a callable type, an array of two elements,
     * an object with `__invoke()`, or the name of a known function or of a static method.
     */
    private static function isCallableArgumentType(CodeBase $code_base, Type $type): bool
    {
        if ($type instanceof ClosureType || $type instanceof FunctionLikeDeclarationType || $type instanceof CallableInterface) {
            return true;
        }
        if ($type instanceof ArrayShapeType) {
            // `[ClassName::class, 'method']` or `[$object, 'method']` with a method that exists
            $field_types = $type->getFieldTypes();
            if (\count($field_types) !== 2 || !isset($field_types[0], $field_types[1])) {
                return false;
            }
            $method_name = $field_types[1]->asSingleScalarValueOrNull();
            if (!\is_string($method_name)) {
                return false;
            }
            $class_part = $field_types[0];
            $class_name = $class_part->asSingleScalarValueOrNull();
            if (\is_string($class_name)) {
                return self::isDeclaredMethod($code_base, $class_name, $method_name, true);
            }
            foreach ($class_part->getTypeSet() as $class_type) {
                if (!$class_type->isObjectWithKnownFQSEN() || !self::isDeclaredMethod($code_base, FullyQualifiedClassName::fromType($class_type)->__toString(), $method_name)) {
                    return false;
                }
            }
            return $class_part->typeCount() > 0;
        }
        if ($type instanceof LiteralStringType) {
            $name = $type->getValue();
            if (\str_contains($name, '::')) {
                [$class_name, $method_name] = \explode('::', $name, 2);
                return self::isDeclaredMethod($code_base, $class_name, $method_name, true);
            }
            try {
                return $code_base->hasFunctionWithFQSEN(FullyQualifiedFunctionName::fromFullyQualifiedString($name));
            } catch (\Exception) {
                return false;
            }
        }
        // An object with `__invoke()`
        return $type->isObjectWithKnownFQSEN() && self::isDeclaredMethod($code_base, FullyQualifiedClassName::fromType($type)->__toString(), '__invoke');
    }

    /**
     * @return ?UnionType the return type of a closure or callable type with a signature, or null if it is not known
     */
    private static function getReturnTypeOfCallableArgumentType(CodeBase $code_base, Type $type): ?UnionType
    {
        if ($type instanceof FunctionLikeDeclarationType) {
            return $type->getUnionType();
        }
        if ($type instanceof ClosureType) {
            $function = $type->asFunctionInterfaceOrNull($code_base, new Context());
            return $function ? $function->getUnionType() : null;
        }
        return null;
    }

    /**
     * @param bool $must_be_static true for a class name (`[Example::class, 'run']`, `'Example::run'`): an instance method is not callable through it
     */
    private static function isDeclaredMethod(CodeBase $code_base, string $class_name, string $method_name, bool $must_be_static = false): bool
    {
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class_name);
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                return false;
            }
            $class = $code_base->getClassByFQSEN($fqsen);
            if (!$class->hasMethodWithName($code_base, $method_name, true)) {
                return false;
            }
            $method = $class->getMethodByName($code_base, $method_name);
            // (A method that is not public is only callable from inside its class: not known here)
            return $method->isPublic() && (!$must_be_static || $method->isStatic());
        } catch (\Exception) {
            return false;
        }
    }

    private static function isDeclaredClassName(CodeBase $code_base, string $name): bool
    {
        try {
            return $code_base->hasClassWithFQSEN(FullyQualifiedClassName::fromFullyQualifiedString($name));
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Returns true if a value of $type may belong to $accepting_type: it can be cast to it,
     * except that a string literal that is not the name of a declared class is not a `class-string`
     */
    private static function mayArgumentTypeBeAcceptedBy(CodeBase $code_base, Type $type, UnionType $accepting_type): bool
    {
        if ($type instanceof LiteralStringType && !self::isDeclaredClassName($code_base, $type->getValue())) {
            $accepting_type = $accepting_type->makeFromFilter(static fn(Type $t): bool => !($t instanceof ClassStringType));
            if ($accepting_type->isEmpty()) {
                return false;
            }
        }
        return $type->asPHPDocUnionType()->canCastToUnionTypeWithoutConfig($accepting_type, $code_base);
    }

    /**
     * @return ?UnionType $argument_type without the types that $accepting_type wholly accepts (unless $kept_type may also accept them),
     * or null if no types were removed
     */
    private static function withoutArgumentTypesAcceptedBy(CodeBase $code_base, UnionType $argument_type, UnionType $accepting_type, ?UnionType $kept_type): ?UnionType
    {
        if ($argument_type->isEmpty()) {
            return null;
        }
        $accepts_null = $accepting_type->containsNullable();
        $remaining_types = [];
        $changed = false;
        foreach ($argument_type->getTypeSet() as $type) {
            if ($type instanceof MixedType || $type instanceof TemplateType) {
                $remaining_types[] = $type;
                continue;
            }
            if ($type->isNullable() && $accepts_null && !($type instanceof NullType)) {
                // `?Entity` for `T|null`: null is accepted by `null`
                $type = $type->withIsNullable(false);
                $changed = true;
            }
            if ($type->isNullable() && !$accepts_null && !($type instanceof NullType)) {
                // `?Closure(): int` for `T|(Closure(): T)`: the closure is accepted by `Closure(): T`, and the null remains (it may be a T)
                $non_null_type = $type->withIsNullable(false);
                if (self::isArgumentTypeWhollyAcceptedBy($code_base, $non_null_type, $accepting_type) &&
                    !($kept_type && self::mayArgumentTypeBeAcceptedBy($code_base, $non_null_type, $kept_type))) {
                    $remaining_types[] = NullType::instance(false);
                    $changed = true;
                    continue;
                }
            }
            if (self::isArgumentTypeWhollyAcceptedBy($code_base, $type, $accepting_type) &&
                !($kept_type && self::mayArgumentTypeBeAcceptedBy($code_base, $type, $kept_type))) {
                $changed = true;
                continue;
            }
            $remaining_types[] = $type;
        }
        if (!$changed) {
            return null;
        }
        return $remaining_types ? UnionType::of($remaining_types) : UnionType::empty();
    }

    /**
     * The kind of the closure or callable types of this union type with the template type in their parameters or return types
     * (`Closure(TParams): TValue`): CallableDeclarationType::class if one is `callable(...)`, ClosureDeclarationType::class if they are
     * all `Closure(...)`, or null if there are none.
     *
     * @return ?class-string<FunctionLikeDeclarationType>
     */
    private function functionLikeTypeKindUsingTemplateType(TemplateType $template_type): ?string
    {
        $kind = null;
        foreach ($this->type_set as $type) {
            if ($type instanceof FunctionLikeDeclarationType && $type->asPHPDocUnionType()->usesTemplateType($template_type)) {
                if ($type instanceof CallableDeclarationType) {
                    return CallableDeclarationType::class;
                }
                $kind = ClosureDeclarationType::class;
            }
        }
        return $kind;
    }

    /**
     * Whether this union type has a type that accepts any string, such as `string` or `non-empty-string`,
     * or a template type bounded by such a type (`(at)template T of string|null`).
     */
    private function hasTypeAcceptingAnyString(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof TemplateType) {
                $bound = $type->getBoundUnionType();
                if ($bound && $bound->hasTypeMatchingCallback(self::typeAcceptsAnyString(...))) {
                    return true;
                }
            } elseif (self::typeAcceptsAnyString($type)) {
                return true;
            }
        }
        return false;
    }

    private static function typeAcceptsAnyString(Type $type): bool
    {
        return $type instanceof StringType &&
            !($type instanceof ClassStringType || $type instanceof CallableStringType || $type instanceof LiteralStringType);
    }

    /**
     * Returns true if this references $template_type in any way
     */
    public function usesTemplateType(TemplateType $template_type): bool
    {
        // Template types are identical if they have the same name and nullability (see TemplateType::instanceForId),
        // so compare the non-nullable forms to also find `?T`.
        $template_type = $template_type->withIsNullable(false);
        foreach ($this->getTypesRecursively() as $type) {
            if ($type instanceof TemplateType && $type->withIsNullable(false) === $template_type) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if this is the void type
     */
    public function isVoidType(): bool
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return false;
        }
        foreach ($type_set as $type) {
            return $type instanceof VoidType;
        }
        return false;
    }

    /**
     * @return bool
     * True if this is the never type
     */
    public function isNeverType(): bool
    {
        $type_set = $this->type_set;
        if (\count($type_set) !== 1) {
            return false;
        }
        foreach ($type_set as $type) {
            return $type instanceof NeverType;
        }
        return false;
    }

    /**
     * Shorter version of `UnionType::of($this->getTypeSet(), [$type])`
     * @suppress PhanAccessReadOnlyProperty
     */
    public function withRealType(Type $type): UnionType
    {
        $real_type_set = [$type];
        if ($this->real_type_set === $real_type_set) {
            return $this;
        }
        if (!$this->type_set) {
            return $type->asRealUnionType();
        }
        $new_type = clone($this);
        $new_type->real_type_set = $real_type_set;
        $new_type->clampLargeTypeSets();
        return $new_type;
    }

    /**
     * Shorter version of `UnionType::of($this->type_set, $real_type_set)`
     * @param ?list<Type> $real_type_set
     * @suppress PhanAccessReadOnlyProperty
     */
    public function withRealTypeSet(?array $real_type_set): UnionType
    {
        if ($this->real_type_set === $real_type_set) {
            return $this;
        }
        if (!$real_type_set) {
            return $this->eraseRealTypeSetRecursively();
        }
        if (!$this->type_set) {
            return UnionType::of($real_type_set, $real_type_set);
        }
        $new_type = clone($this);
        $new_type->real_type_set = $real_type_set;
        $new_type->clampLargeTypeSets();
        return $new_type;
    }

    /**
     * Converts the real part of the union type to a standalone union type
     */
    public function getRealUnionType(): UnionType
    {
        $real_type_set = $this->real_type_set;
        if ($this->type_set === $real_type_set) {
            return $this;
        }
        if (!$real_type_set) {
            return UnionType::empty();
        } elseif (\count($real_type_set) === 1) {
            foreach ($real_type_set as $type) {
                return $type->asRealUnionType();
            }
        }
        return new UnionType($real_type_set, true, $real_type_set);
    }

    /**
     * Converts a phpdoc type into the real union type equivalent.
     * @see UnionType::getRealUnionType() instead to create a union type from the real type set.
     */
    public function asRealUnionType(): UnionType
    {
        return UnionType::ofUnique($this->type_set, $this->type_set);
    }

    /**
     * Check if this is exclusively real types.
     * TODO: Could check if real types are in a different order
     */
    public function isExclusivelyRealTypes(): bool
    {
        return \count($this->real_type_set) > 0 && $this->type_set === $this->real_type_set;
    }

    /**
     * Returns a detailed representation of this union type that can be used to debug issues when developing.
     * The representation may change - this should not be used for issue messages, etc.
     *
     * @suppress PhanUnreferencedPublicMethod
     */
    public function getDebugRepresentation(): string
    {
        $representation = $this->__toString();
        if ($this->real_type_set) {
            $representation .= "(real=" . $this->getRealUnionType()->__toString() . ")";
        }
        if ($representation === '') {
            return '(empty union type)';
        }
        return $representation;
    }

    /**
     * Returns true if this type has types for which `+expr` isn't an integer.
     */
    public function hasTypesCoercingToNonInt(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof FloatType || $type instanceof StringType) {
                // TODO Could check for LiteralStringType
                return true;
            }
        }
        return \count($this->type_set) === 0;
    }

    /**
     * Returns true if this is the empty array shape (or the nullable version of it)
     */
    public function isEmptyArrayShape(): bool
    {
        foreach ($this->type_set as $type) {
            if (!($type instanceof ArrayShapeType) || $type->isNotEmptyArrayShape()) {
                return false;
            }
        }
        return \count($this->type_set) !== 0;
    }

    /**
     * Overridden in AnnotatedUnionType, which can be possibly nullable
     * @suppress PhanUnreferencedPublicMethod possibly useful for future code.
     */
    public function convertUndefinedToNullable(): UnionType
    {
        return $this;
    }

    /**
     * Returns a generator that yields all types and subtypes in the phpdoc type set.
     *
     * For example, for the union type `MyClass[]|false`, 3 types will be generated: `MyClass[]`, `MyClass`, and `false`.
     * This does not deduplicate types.
     *
     * @return Generator<Type>
     */
    public function getTypesRecursively(): Generator
    {
        foreach ($this->type_set as $type) {
            yield from $type->getTypesRecursively();
        }
    }

    /**
     * Emit an issue and return true if this intersection type contains an impossible combination
     */
    public function checkImpossibleCombination(CodeBase $code_base, Context $context): bool
    {
        $result = false;
        foreach ($this->type_set as $type) {
            if ($type->checkImpossibleCombination($code_base, $context)) {
                $result = true;
            }
        }
        return $result;
    }

    /**
     * Check if this union type contains any intersection types
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasIntersectionTypes(): bool
    {
        foreach ($this->type_set as $type) {
            if ($type instanceof IntersectionType) {
                return true;
            }
        }
        return false;
    }
}

UnionType::init();
