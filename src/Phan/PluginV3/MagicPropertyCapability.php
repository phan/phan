<?php

declare(strict_types=1);

namespace Phan\PluginV3;

use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\UnionType;

/**
 * MagicPropertyCapability is used when a plugin knows the type of a property that PHP reads through `__get()`,
 * e.g. a framework whose objects return the result of a method for a property with the name of that method
 * (Laravel's Eloquent relation properties).
 *
 * Phan asks the plugins for a read of `$obj->name` when the class of `$obj` has `__get()` and no property `name`
 * (neither declared nor a `(at)property` annotation), and would otherwise use the return type of `__get()`.
 * It is not called for writes, or for `isset()` and `unset()`.
 */
interface MagicPropertyCapability
{
    /**
     * @param Context $context the context of the read
     * @param Clazz $class the class of the object (for a union type, this is called for each class of the union)
     * @param UnionType $object_type the type of the object (all of its types, which may include other classes)
     * @param string $property_name the name of the property
     *
     * @return ?UnionType the type of the property, or null to leave it to Phan (the return type of `__get()`).
     * If the object may be of several classes, the type is used only if every class gets one.
     * This may be called more than once for the same read, and must not emit issues.
     */
    public function getMagicPropertyType(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        UnionType $object_type,
        string $property_name
    ): ?UnionType;
}
