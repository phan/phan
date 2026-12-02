<?php

declare(strict_types=1);

namespace Phan\PluginV3;

use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\Clazz;
use Phan\Language\Element\Method;
use Phan\Language\UnionType;

/**
 * MagicMethodCapability is used when a plugin knows which method handles a call that PHP sends to `__call()` or `__callStatic()`,
 * e.g. a framework whose classes forward calls to another object (Laravel's Eloquent models forward to a query builder).
 *
 * Phan asks the plugins for a method call `$obj->name(...)` or `Cls::name(...)` on a class that has `__call()` (for an instance call)
 * or `__callStatic()` (for a static call), when PHP would call that magic method:
 *
 * - the class has no method `name`, or
 * - the class has `name` only as a copy for a `(at)mixin` annotation (of the class, a parent class or a trait):
 *   that is a doc comment, and PHP calls the magic method, or
 * - the class has `name`, but it is not accessible from the caller (a protected or private method).
 *
 * Only method calls and static calls are asked about (not `new Foo()`, which PHP never sends to a magic method).
 *
 * The first plugin that returns a method wins. Without one, Phan does what it does without the plugin
 * (the `(at)mixin` copy, the method that is not accessible, or the magic method itself).
 */
interface MagicMethodCapability
{
    /**
     * @param Context $context the context of the call
     * @param Clazz $class the class of the object (or the class) that the method is called on
     * (for a union type, this is called for each class of the union)
     * @param UnionType $object_type the type of the object for an instance call (all of its types, which may include other classes),
     * or the type of the class name expression for a static call (e.g. a class-string type for `$class::name()`).
     * For `parent::name()`, `self::name()` and `static::name()` in a class, it is the class of the call's context, as PHP forwards
     * the called class (`static`) to the magic method; $class is then the class whose method or magic method is looked up.
     * @param string $method_name the name of the called method
     * @param bool $is_static true for a static call (`Cls::name()`), false for an instance call (`$obj->name()`)
     * @param ?Method $method the method `name` of $class that PHP does not call (a `(at)mixin` copy, or a method that is not accessible),
     * or null if $class has no such method
     *
     * @return ?Method the method that handles the call, with the parameters that the arguments are checked against.
     * Its return type is the type of the call (set a closure with setDependentReturnTypeClosure() for a type that depends on the arguments).
     * Return null to leave the call to Phan.
     * This may be called more than once for the same call, and must not emit issues.
     */
    public function getMagicMethod(
        CodeBase $code_base,
        Context $context,
        Clazz $class,
        UnionType $object_type,
        string $method_name,
        bool $is_static,
        ?Method $method
    ): ?Method;
}
