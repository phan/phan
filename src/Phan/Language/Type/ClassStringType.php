<?php

declare(strict_types=1);

namespace Phan\Language\Type;

use Closure;
use Phan\CodeBase;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Type;
use Phan\Language\UnionType;

/**
 * A type representing a string with an unknown value that is a fully qualified class name.
 *
 * Phan's representation for `class-string` and `class-string<T>`.
 * @phan-pure
 */
final class ClassStringType extends StringType
{
    use NativeTypeTrait;

    /** @phan-override */
    public const NAME = 'class-string';

    /** @override */
    public function isPossiblyNumeric(): bool
    {
        return false;
    }

    /**
     * Returns the type after an expression such as `++$x`
     */
    public function getTypeAfterIncOrDec(): UnionType
    {
        return UnionType::fromFullyQualifiedPHPDocString('string');
    }

    /**
     * Replaces the template type of `class-string<T>`: for `T` => `Foo`, `class-string<Foo>`.
     * (The other native types have no template types)
     *
     * @param array<string,UnionType> $template_parameter_type_map
     * @override
     */
    public function withTemplateParameterTypeMap(
        array $template_parameter_type_map
    ): UnionType {
        $template_union_type = $this->template_parameter_type_list[0] ?? null;
        if (!$template_parameter_type_map || !$template_union_type) {
            return $this->asPHPDocUnionType();
        }
        $new_union_type = $template_union_type->withTemplateParameterTypeMap($template_parameter_type_map);
        if ($new_union_type === $template_union_type || $new_union_type->isEqualTo($template_union_type)) {
            return $this->asPHPDocUnionType();
        }
        return Type::fromType($this, [$new_union_type])->asPHPDocUnionType();
    }

    public function hasTemplateTypeRecursive(): bool
    {
        $template_union_type = $this->template_parameter_type_list[0] ?? null;
        if (!$template_union_type) {
            return false;
        }
        foreach ($template_union_type->getTypeSet() as $type) {
            if ($type instanceof TemplateType) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the class union type this class string represents, or the empty union type
     */
    public function getClassUnionType(): UnionType
    {
        $template_union_type = $this->template_parameter_type_list[0] ?? null;
        if (!$template_union_type) {
            return UnionType::empty();
        }
        // TODO: Update uses to support intersection types?
        return $template_union_type->makeFromFilter(static function (Type $type): bool {
            return $type instanceof TemplateType || $type->isObjectWithKnownFQSEN();
        });
    }

    /**
     * Like getClassUnionType(), but also resolves any bounded template type (e.g.
     * `@template T of Foo`) to its bound, so `class-string<T>` resolves the same way
     * `class-string<Foo>` would for the purposes of looking up members (methods, etc.) - unlike
     * getClassUnionType(), which callers use to determine the *resulting value type* of an
     * expression (e.g. `new $class()`), and must keep an unresolved T as T to preserve
     * genericity for template-aware return type checks.
     */
    public function getClassUnionTypeResolvingBounds(): UnionType
    {
        $class_union_type = $this->getClassUnionType();
        if (!$class_union_type->hasTypeMatchingCallback(static fn(Type $type): bool => $type instanceof TemplateType)) {
            return $class_union_type;
        }
        $result = UnionType::empty();
        foreach ($class_union_type->getTypeSet() as $type) {
            if ($type instanceof TemplateType) {
                $bound_union_type = $type->getBoundUnionType();
                if ($bound_union_type && !$bound_union_type->isEmpty()) {
                    $result = $result->withUnionType($bound_union_type);
                    continue;
                }
            }
            $result = $result->withType($type);
        }
        return $result;
    }

    /**
     * @param CodeBase $code_base used to check whether a string literal names a declared class
     * @param TemplateType $template_type the template type that this union type is being searched for
     *
     * @return ?Closure(UnionType, \Phan\Language\Context):UnionType a closure to determine the union type(s) that are in the same position(s) as the template type.
     * This is overridden in subclasses.
     */
    public function getTemplateTypeExtractorClosure(CodeBase $code_base, TemplateType $template_type): ?Closure
    {
        return $this->getTemplateTypeExtractorClosureForClassNames($code_base, $template_type, false);
    }

    /**
     * @param bool $only_declared_classes if true, a string literal that is not the name of a declared class is not
     * treated as a class. This is used when the parameter also accepts plain strings
     * (e.g. `class-string<T>|string`), where such a literal is just a string.
     *
     * @return ?Closure(UnionType, \Phan\Language\Context):UnionType
     */
    public function getTemplateTypeExtractorClosureForClassNames(CodeBase $code_base, TemplateType $template_type, bool $only_declared_classes): ?Closure
    {
        $template_union_type = $this->template_parameter_type_list[0] ?? null;
        if (!$template_union_type) {
            return null;
        }
        if (!$template_union_type->isType($template_type)) {
            return null;
        }
        // @phan-suppress-next-line PhanUnusedClosureParameter - Context parameter required for parent signature compatibility
        return static function (UnionType $type, \Phan\Language\Context $_context) use ($code_base, $only_declared_classes): UnionType {
            $result = UnionType::empty();
            foreach ($type->getTypeSet() as $inner_type) {
                if ($inner_type instanceof ClassStringType) {
                    $result = $result->withUnionType($inner_type->getClassUnionType());
                }
            }
            foreach ($type->asStringScalarValues() as $string) {
                // Convert string arguments to the classes they represent
                try {
                    $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($string);
                } catch (\Exception) {
                    continue;
                }
                if ($only_declared_classes && !$code_base->hasClassWithFQSEN($fqsen)) {
                    continue;
                }
                // Include the type, which may or may not be undefined
                $result = $result->withType($fqsen->asType());
            }
            return $result;
        };
    }

    public function __toString(): string
    {
        $string = self::NAME;

        if (\count($this->template_parameter_type_list) > 0) {
            $string .= $this->templateParameterTypeListAsString();
        }

        if ($this->is_nullable) {
            $string = '?' . $string;
        }

        return $string;
    }

    public function canUseInRealSignature(): bool
    {
        return false;
    }

    public function withIsNullable(bool $is_nullable): Type
    {
        if ($is_nullable === $this->is_nullable) {
            return $this;
        }
        // make() will throw if the namespace is the empty string
        return static::make(
            '\\',
            $this->name,
            $this->template_parameter_type_list,
            $is_nullable,
            Type::FROM_TYPE
        );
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
}
