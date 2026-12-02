<?php

declare(strict_types=1);

use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Method;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\UnionType;
use Phan\PluginV3;
use Phan\PluginV3\MagicMethodCapability;
use Phan\PluginV3\MagicPropertyCapability;

/**
 * A test plugin of MagicMethodCapability: for every call that Phan asks it about on a class whose name starts with `Magic`,
 * the method is a public method without parameters that returns `int`;
 * and for every property read through `__get()` on such a class, the property is a `MagicChild` (other classes are declined).
 */
final class MagicMethodTestPlugin extends PluginV3 implements MagicMethodCapability, MagicPropertyCapability
{
    /**
     * @unused-param $code_base
     * @unused-param $context
     * @unused-param $object_type
     * @unused-param $method
     */
    public function getMagicMethod(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        UnionType $object_type,
        string $method_name,
        bool $is_static,
        ?Method $method
    ): ?Method {
        if (!\str_starts_with($class->getName(), 'Magic')) {
            return null;
        }
        return new Method(
            $class->getInternalContext(),
            $method_name,
            UnionType::fromFullyQualifiedPHPDocString('int'),
            \ast\flags\MODIFIER_PUBLIC | ($is_static ? \ast\flags\MODIFIER_STATIC : 0),
            FullyQualifiedMethodName::make($class->getFQSEN(), $method_name),
            []
        );
    }

    /**
     * @unused-param $code_base
     * @unused-param $context
     * @unused-param $object_type
     * @unused-param $property_name
     */
    public function getMagicPropertyType(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        UnionType $object_type,
        string $property_name
    ): ?UnionType {
        return \str_starts_with($class->getName(), "Magic") ? UnionType::fromFullyQualifiedRealString("\\MagicChild") : null;
    }
}

return new MagicMethodTestPlugin();
