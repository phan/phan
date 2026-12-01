<?php

declare(strict_types=1);

namespace Phan\Language\Type;

use Phan\Language\Type;

/**
 * Represents the phpdoc utility type `positive-int`.
 */
final class PositiveIntType extends IntType
{
    use NativeTypeTrait;

    public const NAME = 'positive-int';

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
    public function isAlwaysTruthy(): bool
    {
        return !$this->is_nullable;
    }

    /** @override */
    public function getIntBounds(): array
    {
        return [1, null, true];
    }

    /** @override */
    protected function canCastToNonNullableType(Type $type, \Phan\CodeBase $code_base): bool
    {
        if ($type instanceof LiteralIntType) {
            return $type->getValue() > 0;
        }
        if ($type instanceof IntRangeType) {
            // As for `int`, a range is rejected only if it has none of these values (`positive-int` for `int<min, 0>`):
            // Phan infers this type from conditions (`$x > 0`), and does not infer a range.
            return $type->overlaps(1, null);
        }
        if ($type instanceof NegativeIntType) {
            // positive-int and negative-int have no value in common
            return false;
        }
        if ($type instanceof NonZeroIntType || $type instanceof IntType || $type instanceof FloatType) {
            return true;
        }
        return parent::canCastToNonNullableType($type, $code_base);
    }

    /** @override */
    protected function canCastToNonNullableTypeWithoutConfig(Type $type, \Phan\CodeBase $code_base): bool
    {
        if ($type instanceof LiteralIntType) {
            return $type->getValue() > 0;
        }
        if ($type instanceof IntRangeType) {
            // As for `int`, a range is rejected only if it has none of these values (`positive-int` for `int<min, 0>`):
            // Phan infers this type from conditions (`$x > 0`), and does not infer a range.
            return $type->overlaps(1, null);
        }
        if ($type instanceof NegativeIntType) {
            // positive-int and negative-int have no value in common
            return false;
        }
        if ($type instanceof NonZeroIntType || $type instanceof IntType || $type instanceof FloatType) {
            return true;
        }
        return parent::canCastToNonNullableTypeWithoutConfig($type, $code_base);
    }

    /** @override */
    public function asSignatureType(): Type
    {
        return IntType::instance($this->is_nullable);
    }
}
