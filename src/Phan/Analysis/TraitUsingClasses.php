<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\ClassElement;
use Phan\Language\Element\Clazz;

/**
 * In the body of a trait, `$this`, `self` and `static` are the classes using the trait. A member that the trait lacks
 * is not reported as undeclared there if every one of those classes has it. The member still gets no type.
 */
final class TraitUsingClasses
{
    public const METHOD = 0;
    public const STATIC_METHOD = 1;
    public const PROPERTY = 2;
    public const PROPERTY_WRITE = 3;
    public const STATIC_PROPERTY = 4;
    public const CONSTANT = 5;

    /**
     * Returns true if $class is the trait whose body $context is in, $receiver is `$this`, `self` or `static`,
     * at least one class uses the trait (directly or through other traits), and every such class has
     * the member $name of kind $kind (one of the constants of this class).
     * An abstract using class must have the member itself: its subclasses are not checked.
     * @param ?list<ClassElement> $members
     * @param-out list<ClassElement> $members set to the declared members of the using classes (not those handled by a magic method)
     */
    public static function everyUsingClassHasMember(CodeBase $code_base, Context $context, Clazz $class, mixed $receiver, int $kind, string $name, ?array &$members = null): bool
    {
        $members = [];
        if (!$class->isTrait() || !$context->isInClassScope() || $context->getClassFQSEN() !== $class->getFQSEN()
            || !$receiver instanceof Node
            || !($receiver->kind === ast\AST_VAR ? $receiver->children['name'] === 'this'
                : $receiver->kind === ast\AST_NAME && \in_array(\strtolower((string)$receiver->children['name']), ['self', 'static'], true))) {
            return false;
        }
        $index = $code_base->getDirectChildClassIndex();
        $found = false;
        $visited = [];
        $queue = [$class];
        while ($queue) {
            $trait = \array_pop($queue);
            foreach ($index[$trait->getFQSEN()->__toString()] ?? [] as $child_fqsen) {
                $key = $child_fqsen->__toString();
                if (isset($visited[$key]) || !$code_base->hasClassWithFQSEN($child_fqsen)) {
                    continue;
                }
                $child = $code_base->getClassByFQSENWithoutHydrating($child_fqsen);
                // The index also lists the classes with `@mixin` of the trait: only `use` counts.
                if (!self::usesTrait($code_base, $child, $trait)) {
                    continue;
                }
                $visited[$key] = true;
                if ($child->isTrait()) {
                    $queue[] = $child;
                } elseif (!self::hasMember($code_base, $child, $kind, $name, $members)) {
                    return false;
                } else {
                    $found = true;
                }
            }
        }
        return $found;
    }

    private static function usesTrait(CodeBase $code_base, Clazz $class, Clazz $trait): bool
    {
        foreach ($class->getTraitFQSENList() as $fqsen) {
            if ($code_base->hasClassWithFQSEN($fqsen) && $code_base->getClassByFQSENWithoutHydrating($fqsen) === $trait) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<ClassElement> $members the member of $class is added to this if it is declared
     */
    private static function hasMember(CodeBase $code_base, Clazz $class, int $kind, string $name, array &$members): bool
    {
        $class->hydrate($code_base);
        if ($kind === self::CONSTANT) {
            $constant = $class->hasConstantWithName($code_base, $name) ? $class->getConstantMap($code_base)[$name] : null;
            if ($constant && self::isAccessible($class, $constant)) {
                $members[] = $constant;
                return true;
            }
            return false;
        }
        if ($kind <= self::STATIC_METHOD) {
            if ($class->hasMethodWithName($code_base, $name, true)) {
                $method = $class->getMethodByName($code_base, $name);
                if (self::isAccessible($class, $method)) {
                    // A static call from a static method needs a static method: PHP does not try `__callStatic` then.
                    $members[] = $method;
                    return $kind === self::METHOD || $method->isStatic();
                }
            }
            // `@phan-forbid-undeclared-magic-methods` is honored by these.
            return $kind === self::METHOD ? $class->allowsCallingUndeclaredInstanceMethod($code_base) : $class->allowsCallingUndeclaredStaticMethod($code_base);
        }
        if ($class->hasPropertyWithName($code_base, $name)) {
            $property = $class->getPropertyByName($code_base, $name);
            if (self::isAccessible($class, $property)) {
                $members[] = $property;
                return $property->isStatic() === ($kind === self::STATIC_PROPERTY);
            }
        }
        return $kind !== self::STATIC_PROPERTY && !$class->getForbidUndeclaredMagicProperties($code_base)
            && $class->hasMethodWithName($code_base, $kind === self::PROPERTY ? '__get' : '__set', true);
    }

    /**
     * A private member that the using class inherits from an ancestor cannot be used from the body of the trait.
     */
    private static function isAccessible(Clazz $class, ClassElement $element): bool
    {
        return !$element->isPrivate() || $element->getDefiningClassFQSEN() === $class->getFQSEN();
    }
}
