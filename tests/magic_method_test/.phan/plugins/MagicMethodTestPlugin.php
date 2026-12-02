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

/**
 * A test plugin of MagicMethodCapability: for every call that Phan asks it about on a class whose name starts with `Magic`,
 * the method is a public method without parameters that returns `int`.
 */
final class MagicMethodTestPlugin extends PluginV3 implements MagicMethodCapability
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
}

return new MagicMethodTestPlugin();
