<?php

declare(strict_types=1);

namespace Phan\Language\Type;

use Phan\CodeBase;
use Phan\Config;
use Phan\Language\Context;
use Phan\Language\Type;

/**
 * Phan's representation of a non-zero-int.
 * @phan-pure
 */
class NonZeroIntType extends IntType
{
    use NativeTypeTrait;

    public const NAME = 'non-zero-int';

    /** @var int $value */
    private $value;

    protected function __construct(bool $is_nullable)
    {
        parent::__construct('\\', self::NAME, [], $is_nullable);
    }

    /** @override */
    public function isPossiblyFalsey(): bool
    {
        return $this->is_nullable;
    }

    /** @override */
    public function isAlwaysFalsey(): bool
    {
        return false;
    }

    /** @override */
    public function isPossiblyTruthy(): bool
    {
        return true;
    }

    /** @override */
    public function isAlwaysTruthy(): bool
    {
        return !$this->is_nullable;
    }

    /** @override */
    public function getIntBounds(): array
    {
        return [null, null, true];
    }

    /**
     * @return bool
     * True if this Type can be cast to the given Type
     * cleanly
     */
    protected function canCastToNonNullableType(Type $type, CodeBase $code_base): bool
    {
        if ($type instanceof IntRangeType) {
            // As for `int`, a range is rejected only if it has none of these values (`int<0, 0>`):
            // Phan infers this type from conditions (`if ($x)`), and does not infer a range.
            return $type->overlaps(1, null) || $type->overlaps(null, -1);
        }
        if ($type instanceof ScalarType) {
            switch ($type::NAME) {
                case 'int':
                    if ($type instanceof LiteralIntType) {
                        return (bool)$type->getValue();
                    }
                    return true;
                case 'non-zero-int':
                case 'scalar':
                    return true;
                case 'string':
                    if ($type instanceof LiteralStringType) {
                        return (bool)$type->getValue();
                    }
                    break;
                case 'float':
                    if ($type instanceof LiteralFloatType) {
                        return (bool)$type->getValue();
                    }
                    return true;
                case 'true':
                    if (!$this->value) {
                        return false;
                    }
                    break;
                case 'false':
                    if ($this->value) {
                        return false;
                    }
                    break;
                case 'null':
                    // null is also a scalar.
                    if ($this->value && !Config::get_null_casts_as_any_type()) {
                        return false;
                    }
                    break;
            }
        }

        return parent::canCastToNonNullableType($type, $code_base);
    }

    /**
     * @return bool
     * True if this Type can be cast to the given Type
     * cleanly
     */
    protected function canCastToNonNullableTypeWithoutConfig(Type $type, CodeBase $code_base): bool
    {
        if ($type instanceof IntRangeType) {
            // As for `int`, a range is rejected only if it has none of these values (`int<0, 0>`):
            // Phan infers this type from conditions (`if ($x)`), and does not infer a range.
            return $type->overlaps(1, null) || $type->overlaps(null, -1);
        }
        if ($type instanceof ScalarType) {
            switch ($type::NAME) {
                case 'int':
                    if ($type instanceof LiteralIntType) {
                        return (bool)$type->getValue();
                    }
                    return true;
                case 'float':
                    if ($type instanceof LiteralFloatType) {
                        return (bool)$type->getValue();
                    }
                    return true;
                case 'non-zero-int':
                case 'scalar':
                    return true;
                default:
                    return false;
            }
        }

        return parent::canCastToNonNullableType($type, $code_base);
    }

    /**
     * @return bool
     * True if this Type is a subtype of the given type
     */
    protected function isSubtypeOfNonNullableType(Type $type, CodeBase $code_base): bool
    {
        if ($type instanceof ScalarType) {
            if ($type instanceof IntType) {
                if ($type instanceof LiteralIntType) {
                    return false;
                }
                return true;
            }
            return $type instanceof ScalarRawType;
        }

        return parent::canCastToNonNullableType($type, $code_base);
    }

    /**
     * A non-zero int is either a positive or a negative int: `non-zero-int` can be used as `negative-int|positive-int`
     * (which is how `int<min, -1>|int<1, max>` is read).
     * @param Type[] $target_type_set
     */
    public function canCastToAnyTypeInSet(array $target_type_set, CodeBase $code_base): bool
    {
        return parent::canCastToAnyTypeInSet($target_type_set, $code_base)
            || (self::hasPositiveAndNegativeIntTypes($target_type_set)
                && (!$this->is_nullable || Config::get_null_casts_as_any_type() || self::acceptsNull($target_type_set)));
    }

    /**
     * @param Type[] $target_type_set
     */
    public function canCastToAnyTypeInSetWithoutConfig(array $target_type_set, CodeBase $code_base): bool
    {
        return parent::canCastToAnyTypeInSetWithoutConfig($target_type_set, $code_base)
            || (self::hasPositiveAndNegativeIntTypes($target_type_set) && (!$this->is_nullable || self::acceptsNull($target_type_set)));
    }

    /**
     * Whether a null value can be used as one of these types (`?positive-int|negative-int`, `positive-int|negative-int|null`)
     * @param Type[] $type_set
     */
    private static function acceptsNull(array $type_set): bool
    {
        foreach ($type_set as $type) {
            if ($type->isNullable()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Type[] $type_set
     */
    private static function hasPositiveAndNegativeIntTypes(array $type_set): bool
    {
        $has_positive = false;
        $has_negative = false;
        foreach ($type_set as $type) {
            if ($type instanceof PositiveIntType) {
                $has_positive = true;
            } elseif ($type instanceof NegativeIntType) {
                $has_negative = true;
            }
        }
        return $has_positive && $has_negative;
    }

    public function asSignatureType(): Type
    {
        return IntType::instance($this->is_nullable);
    }

    public function weaklyOverlaps(Type $other, CodeBase $code_base): bool
    {
        // TODO: Could be stricter
        if ($other instanceof ScalarType) {
            if ($other instanceof LiteralTypeInterface) {
                return (bool)$other->getValue();
            }
            if (!$other->isPossiblyTruthy()) {
                return $this->is_nullable;
            }
            return true;
        }
        return parent::weaklyOverlaps($other, $code_base);
    }

    public function canCastToDeclaredType(CodeBase $code_base, Context $context, Type $other): bool
    {
        if ($other instanceof LiteralIntType) {
            return (bool)$other->getValue();
        } elseif ($other instanceof NonZeroIntType) {
            return true;
        }
        return parent::canCastToDeclaredType($code_base, $context, $other);
    }

    public function asNonTruthyType(): Type
    {
        return $this->is_nullable ? NullType::instance(false) : LiteralIntType::instanceForValue(0, true);
    }
}
