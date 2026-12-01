<?php

declare(strict_types=1);

namespace Phan\Language\Type;

use Closure;
use Generator;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Type;
use Phan\Language\UnionType;

/**
 * A generic array type with a template as the key
 * @phan-pure
 */
class GenericArrayTemplateKeyType extends GenericArrayType
{
    /**
     * @var UnionType 1 or more template types
     */
    private $template_key_type;

    protected function __construct(Type $type, bool $is_nullable, UnionType $template_key_type)
    {
        parent::__construct($type, $is_nullable, GenericArrayType::KEY_MIXED);
        $this->template_key_type = $template_key_type;
    }

    /**
     * @return UnionType the template type(s) of the keys of this array type
     */
    public function getTemplateKeyUnionType(): UnionType
    {
        return $this->template_key_type;
    }

    /**
     * Generate a GenericArrayTemplateKeyType for an element type and a template type
     */
    public static function fromTemplateAndElementType(
        Type $type,
        bool $is_nullable,
        UnionType $key_type
    ): GenericArrayTemplateKeyType {
        return new self($type, $is_nullable, $key_type);
    }

    private static function isExclusivelyTemplateTypes(UnionType $union_type): bool
    {
        if ($union_type->isEmpty()) {
            return false;
        }
        foreach ($union_type->getTypeSet() as $type) {
            if (!$type instanceof TemplateType) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,UnionType> $template_parameter_type_map
     */
    public function withTemplateParameterTypeMap(
        array $template_parameter_type_map
    ): UnionType {
        if (!$template_parameter_type_map) {
            return $this->asPHPDocUnionType();
        }
        $element_type = $this->genericArrayElementUnionType();
        $new_element_type = $element_type->withTemplateParameterTypeMap($template_parameter_type_map);
        $new_key_type = $this->template_key_type->withTemplateParameterTypeMap($template_parameter_type_map);
        if ($element_type === $new_element_type && $new_key_type === $this->template_key_type) {
            return $this->asPHPDocUnionType();
        }
        if ($this->template_key_type !== $new_key_type) {
            if ($new_element_type->isEmpty()) {
                $new_element_type = MixedType::instance(false)->asPHPDocUnionType();
            }
            if (self::isExclusivelyTemplateTypes($new_key_type)) {
                // The key template is mapped to a template type of another class (`(at)implements Pair<TKey, T>`):
                // keep it, for the class that gives that template type a type (`(at)extends Base<string, Album>`)
                $is_nullable = $this->is_nullable;
                return $new_element_type->asMappedUnionType(static function (Type $type) use ($is_nullable, $new_key_type): Type {
                    return self::fromTemplateAndElementType($type, $is_nullable, $new_key_type);
                });
            }
            return $new_element_type->asGenericArrayTypes(
                GenericArrayType::keyTypeFromUnionTypeValues($new_key_type)
            )->withIsNullable($this->is_nullable);
        }
        return $new_element_type->asMappedUnionType(function (Type $type): Type {
            return self::fromTemplateAndElementType($type, $this->is_nullable, $this->template_key_type);
        });
    }

    /**
     * Given a type such as array<TKey,self>, return array<TKey,SomeClass> (keeping the template of the key)
     * @override
     */
    public function withSelfResolvedInContext(Context $context): Type
    {
        $resolved_element_type = $this->element_type->withSelfResolvedInContext($context);
        if ($this->element_type === $resolved_element_type) {
            return $this;
        }
        return self::fromTemplateAndElementType($resolved_element_type, $this->is_nullable, $this->template_key_type);
    }

    /**
     * @override
     */
    public function withStaticResolvedInContext(Context $context): Type
    {
        $resolved_element_type = $this->element_type->withStaticResolvedInContext($context);
        if ($this->element_type === $resolved_element_type) {
            return $this;
        }
        return self::fromTemplateAndElementType($resolved_element_type, $this->is_nullable, $this->template_key_type);
    }

    /**
     * @override
     */
    public function withStaticResolvedTo(Type $static_type): Type
    {
        $resolved_element_type = $this->element_type->withStaticResolvedTo($static_type);
        if ($this->element_type === $resolved_element_type) {
            return $this;
        }
        return self::fromTemplateAndElementType($resolved_element_type, $this->is_nullable, $this->template_key_type);
    }

    public function __toString(): string
    {
        $string = 'array<' . $this->template_key_type->__toString() . ','
            . $this->element_type->__toString() . '>';

        if ($this->is_nullable) {
            $string = '?' . $string;
        }

        return $string;
    }

    public function hasTemplateTypeRecursive(): bool
    {
        return true;
    }

    public function getTypesRecursively(): Generator
    {
        yield $this;
        yield from $this->template_key_type->getTypesRecursively();
        yield from $this->element_type->getTypesRecursively();
    }

    /**
     * If this generic array type in a parameter declaration has template types,
     * get the closure to extract the real types for that template type from argument union types
     *
     * @return ?Closure(UnionType, Context):UnionType
     */
    public function getTemplateTypeExtractorClosure(CodeBase $code_base, TemplateType $template_type): ?Closure
    {
        $element_closure = parent::getTemplateTypeExtractorClosure($code_base, $template_type);
        $key_closure = $this->template_key_type->getTemplateTypeExtractorClosure($code_base, $template_type);
        if ($key_closure) {
            // If a function expects array<TKey,...>, then TKey is the key type of the passed in array (not the array itself)
            $inner_key_closure = $key_closure;
            $key_closure = static function (UnionType $array_type, Context $context) use ($inner_key_closure, $code_base): UnionType {
                return $inner_key_closure($array_type->iterableKeyUnionType($code_base), $context);
            };
        }
        return TemplateType::combineParameterClosures($key_closure, $element_closure);
    }
}
