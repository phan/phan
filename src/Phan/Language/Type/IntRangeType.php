<?php

declare(strict_types=1);

namespace Phan\Language\Type;

use Phan\Language\Type;
use Phan\Language\UnionType;

/**
 * Represents the utility type `int-range<min,max>`.
 */
final class IntRangeType extends IntType
{
    public const NAME = 'int-range';

    /**
     * @var ?int
     */
    private $lower_bound;

    /**
     * @var ?int
     */
    private $upper_bound;

    protected function __construct(
        string $namespace,
        string $name,
        array $template_parameter_type_list,
        bool $is_nullable
    ) {
        parent::__construct($namespace, $name, $template_parameter_type_list, $is_nullable);
        [$this->lower_bound, $this->upper_bound] = self::extractBounds($template_parameter_type_list);
    }

    /**
     * Creates an `int-range` type from phpdoc template parameters.
     *
     * @param list<UnionType> $template_parameter_type_list
     */
    public static function fromTemplateParameterTypeList(
        array $template_parameter_type_list,
        bool $is_nullable,
        int $source
    ): Type {
        $normalized_list = self::normalizeTemplateParameterTypeList($template_parameter_type_list);
        if ($normalized_list === null) {
            return IntType::instance($is_nullable);
        }
        return self::make('\\', self::NAME, $normalized_list, $is_nullable, $source);
    }

    /**
     * Creates the type of `int<min, max>` of PHPStan and Psalm from its type arguments.
     * The bounds are literal ints, or `min` and `max` for a range without a lower or upper bound.
     * A range without one of its bounds is read as the type that Phan has for it, or a wider one:
     * `int<1, max>` is `positive-int`, `int<0, max>` is `0|positive-int`, `int<min, -1>` is `negative-int`,
     * `int<5, max>` is `positive-int`, and `int<-5, max>` is `int`.
     *
     * @param list<UnionType> $template_parameter_type_list
     */
    public static function fromIntTemplateParameterTypeList(
        array $template_parameter_type_list,
        bool $is_nullable,
        int $source
    ): Type {
        if (\count($template_parameter_type_list) !== 2) {
            return IntType::instance($is_nullable);
        }
        [$lower_type, $upper_type] = $template_parameter_type_list;
        $lower = self::literalIntFromUnion($lower_type);
        $upper = self::literalIntFromUnion($upper_type);
        if ($lower !== null && $upper !== null) {
            return self::fromTemplateParameterTypeList($template_parameter_type_list, $is_nullable, $source);
        }
        $is_min = $lower === null && self::isBoundName($lower_type, 'min');
        $is_max = $upper === null && self::isBoundName($upper_type, 'max');
        if ($is_max && $lower !== null) {
            if ($lower > 0) {
                return PositiveIntType::instance($is_nullable);
            }
            if ($lower === 0) {
                return self::unionOf([LiteralIntType::instanceForValue(0, false), PositiveIntType::instance(false)], $is_nullable);
            }
        } elseif ($is_min && $upper !== null) {
            if ($upper < 0) {
                return NegativeIntType::instance($is_nullable);
            }
            if ($upper === 0) {
                return self::unionOf([LiteralIntType::instanceForValue(0, false), NegativeIntType::instance(false)], $is_nullable);
            }
        }
        return IntType::instance($is_nullable);
    }

    /**
     * @param list<Type> $types
     */
    private static function unionOf(array $types, bool $is_nullable): Type
    {
        if ($is_nullable) {
            $types[] = NullType::instance(false);
        }
        return GenericMultiType::fromTypeSet($types);
    }

    /**
     * Whether this type argument is the word `min` or `max` (which is read as the name of a class while the type arguments are parsed)
     */
    private static function isBoundName(UnionType $union_type, string $name): bool
    {
        $type_set = $union_type->getTypeSet();
        if (\count($type_set) !== 1) {
            return false;
        }
        $type = \reset($type_set);
        return \strcasecmp($type->getName(), $name) === 0 && !$type->hasTemplateParameterTypes();
    }

    /**
     * Returns the inclusive lower bound for this range if available.
     */
    public function getLowerBound(): ?int
    {
        return $this->lower_bound;
    }

    /**
     * Returns the inclusive upper bound for this range if available.
     */
    public function getUpperBound(): ?int
    {
        return $this->upper_bound;
    }

    /** @override */
    public function getIntBounds(): array
    {
        return [$this->lower_bound, $this->upper_bound, $this->lower_bound > 0 || $this->upper_bound < 0];
    }

    /**
     * Checks whether a literal value is within this range.
     */
    public function containsValue(int $value): bool
    {
        if ($this->lower_bound !== null && $value < $this->lower_bound) {
            return false;
        }
        if ($this->upper_bound !== null && $value > $this->upper_bound) {
            return false;
        }
        return true;
    }

    protected function canCastToNonNullableType(Type $type, \Phan\CodeBase $code_base): bool
    {
        // (Any other type: as for `int`, also with the casts of `scalar_implicit_partial` for `int`)
        return $this->canCastToIntType($type) ?? IntType::instance(false)->canCastToNonNullableType($type, $code_base);
    }

    protected function canCastToNonNullableTypeWithoutConfig(Type $type, \Phan\CodeBase $code_base): bool
    {
        return $this->canCastToIntType($type) ?? IntType::instance(false)->canCastToNonNullableTypeWithoutConfig($type, $code_base);
    }

    protected function isSubtypeOfNonNullableType(Type $type, \Phan\CodeBase $code_base): bool
    {
        if ($type instanceof LiteralIntType) {
            return $this->lower_bound !== null && $this->lower_bound === $this->upper_bound && $this->lower_bound === $type->getValue();
        }
        if ($type instanceof self) {
            return $this->isWithinBounds($type->lower_bound, $type->upper_bound);
        }
        // (Not canCastToIntType(): a range can be used as a float or as a range with some of its values, but it is not a subtype of those)
        if ($type instanceof PositiveIntType) {
            return $this->isWithinBounds(1, null);
        }
        if ($type instanceof NegativeIntType) {
            return $this->isWithinBounds(null, -1);
        }
        if ($type instanceof NonZeroIntType) {
            return $this->isWithinBounds(1, null) || $this->isWithinBounds(null, -1);
        }
        // `int`, `scalar` and `mixed`
        return parent::isSubtypeOfNonNullableType($type, $code_base);
    }

    /**
     * Whether a value of this range can be used as the given int type, or null if that is not an int type.
     * (An int in the range is an `int`, and a `positive-int` if the range has no int below 1. As for `int` and a literal int,
     * a range can be used as a literal int or a range that has some of its values)
     */
    private function canCastToIntType(Type $type): ?bool
    {
        if ($type instanceof self) {
            if ($type->lower_bound === null || $type->upper_bound === null || $this->lower_bound === null || $this->upper_bound === null) {
                return true;
            }
            return $this->lower_bound >= $type->lower_bound && $this->upper_bound <= $type->upper_bound;
        }
        if ($type instanceof LiteralIntType) {
            return $this->containsValue($type->getValue());
        }
        if ($type instanceof PositiveIntType) {
            return $this->isWithinBounds(1, null);
        }
        if ($type instanceof NegativeIntType) {
            return $this->isWithinBounds(null, -1);
        }
        if ($type instanceof NonZeroIntType) {
            return $this->isWithinBounds(1, null) || $this->isWithinBounds(null, -1);
        }
        if ($type instanceof LiteralFloatType) {
            // `3.0` for `int<1, 5>`, but not `1.5` or `99.0`
            $value = $type->getValue();
            // (Compared with the bounds as floats, as PHP compares an int with a float: INF and NAN are not ints)
            return \is_finite($value) && \floor($value) === $value
                && ($this->lower_bound === null || $value >= (float)$this->lower_bound)
                && ($this->upper_bound === null || $value <= (float)$this->upper_bound);
        }
        if ($type instanceof IntType || $type instanceof FloatType) {
            return true;
        }
        return null;
    }

    /**
     * Whether some int of this range is within these bounds (null for no bound): `int<0, 255>` has a positive int, but no negative int.
     */
    public function overlaps(?int $lower, ?int $upper): bool
    {
        return ($lower === null || $this->upper_bound === null || $this->upper_bound >= $lower)
            && ($upper === null || $this->lower_bound === null || $this->lower_bound <= $upper);
    }

    /**
     * Whether every int of this range is within these bounds (null for no bound)
     */
    private function isWithinBounds(?int $lower, ?int $upper): bool
    {
        if ($lower !== null && ($this->lower_bound === null || $this->lower_bound < $lower)) {
            return false;
        }
        return $upper === null || ($this->upper_bound !== null && $this->upper_bound <= $upper);
    }

    public function isPossiblyFalsey(): bool
    {
        if ($this->is_nullable) {
            return true;
        }
        if ($this->lower_bound === null || $this->upper_bound === null) {
            return true;
        }
        return $this->lower_bound <= 0 && $this->upper_bound >= 0;
    }

    public function isAlwaysFalsey(): bool
    {
        return !$this->is_nullable && $this->lower_bound === 0 && $this->upper_bound === 0;
    }

    public function isPossiblyTruthy(): bool
    {
        if ($this->is_nullable) {
            return true;
        }
        if ($this->lower_bound === null || $this->upper_bound === null) {
            return true;
        }
        return !($this->lower_bound === 0 && $this->upper_bound === 0);
    }

    public function isAlwaysTruthy(): bool
    {
        if ($this->is_nullable) {
            return false;
        }
        if ($this->lower_bound === null || $this->upper_bound === null) {
            return false;
        }
        return $this->lower_bound > 0 || $this->upper_bound < 0;
    }

    public function asFQSENString(): string
    {
        return self::NAME;
    }

    /**
     * @return string
     * A human readable representation of this int-range type including the bounds
     */
    public function __toString(): string
    {
        $string = $this->getMemoizedForCurrentState(__METHOD__);
        if ($string === null) {
            $string = $this->asFQSENString();

            // Include the range bounds in the string representation for clearer error messages
            if ($this->lower_bound !== null && $this->upper_bound !== null) {
                $string .= '<' . $this->lower_bound . ', ' . $this->upper_bound . '>';
            } elseif (count($this->template_parameter_type_list) > 0) {
                $string .= $this->templateParameterTypeListAsString();
            }

            if ($this->is_nullable) {
                $string = '?' . $string;
            }

            $this->memoized_data[__METHOD__] = $string;
        }
        return $string;
    }

    /**
     * @param list<UnionType> $template_parameter_type_list
     * @return ?list<UnionType>
     */
    private static function normalizeTemplateParameterTypeList(array $template_parameter_type_list): ?array
    {
        if (\count($template_parameter_type_list) < 2) {
            return null;
        }
        $lower = self::literalIntFromUnion($template_parameter_type_list[0]);
        $upper = self::literalIntFromUnion($template_parameter_type_list[1]);
        if ($lower === null || $upper === null) {
            return null;
        }
        if ($lower > $upper) {
            [$lower, $upper] = [$upper, $lower];
        }
        return [
            LiteralIntType::instanceForValue($lower, false)->asPHPDocUnionType(),
            LiteralIntType::instanceForValue($upper, false)->asPHPDocUnionType(),
        ];
    }

    /**
     * @param list<UnionType> $template_parameter_type_list
     * @return array{?int,?int}
     */
    private static function extractBounds(array $template_parameter_type_list): array
    {
        $lower = isset($template_parameter_type_list[0]) ? self::literalIntFromUnion($template_parameter_type_list[0]) : null;
        $upper = isset($template_parameter_type_list[1]) ? self::literalIntFromUnion($template_parameter_type_list[1]) : null;
        if ($lower !== null && $upper !== null && $lower > $upper) {
            [$lower, $upper] = [$upper, $lower];
        }
        return [$lower, $upper];
    }

    private static function literalIntFromUnion(?UnionType $union_type): ?int
    {
        if (!$union_type || $union_type->isEmpty()) {
            return null;
        }
        $type_set = $union_type->getTypeSet();
        if (\count($type_set) !== 1) {
            return null;
        }
        $type = \reset($type_set);
        return $type instanceof LiteralIntType ? $type->getValue() : null;
    }
}
