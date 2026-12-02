<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Exception;
use Phan\AST\ContextNode;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Property;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\UnionType;

/**
 * The types that are inferred in a scope for properties (`$this->prop`, `$x->prop` for a variable $x, and static properties),
 * for the writes that are not tracked precisely.
 *
 * A property with a declared type keeps its declared type (assignments do not change it); in the scope of a function,
 * the type of what was assigned is used instead (AssignmentVisitor, ConditionVisitor). Each way of writing a property is one of:
 *
 * - A precise write (handled where it happens): an assignment of a compatible value (with the conversions of typed properties),
 *   a write to an offset (computed from the type inferred before), an element of a destructuring assignment,
 *   a property passed by reference to a parameter with a specific output type, the key or value of a foreach, a condition.
 * - WRITE_UNTRACKED: something that writes or may write the property or a part of it, in a way that is not tracked:
 *   a reference to the property or to an offset of it (`=&`, `[&$x->prop]`, a foreach by reference, a destructuring by reference,
 *   a function returning a reference), an argument for a parameter by reference without a specific output type
 *   (`sort($x->prop)`, `function f(&$a)`), an offset of the property passed by reference.
 *   PHP creates the property's value or throws for all of these, so the property is not null after it:
 *   the type is the declared type without null (the real type is the declared real type, null included, so nothing is "Real").
 *   If the declared type is only null, unknown or mixed, what was inferred is forgotten.
 * - WRITE_FORGET: what was inferred is forgotten (the declared type is used), e.g. `unset($x->prop)`.
 *
 * A property whose name or class is not known (`$x->$name`, `$class::$prop`) is treated as any of the properties
 * of the object (or any static property): what was inferred for those is forgotten.
 *
 * Static properties are identified by the property that the access resolves to (its declaring FQSEN),
 * the same for `self::`, `static::`, `parent::`, a class name and a `use` alias.
 */
final class PropertyWrites
{
    /** A write that is not tracked: the declared type without null (see the class comment) */
    public const WRITE_UNTRACKED = 1;
    /** What was inferred is forgotten: the declared type is used */
    public const WRITE_FORGET = 2;

    /**
     * Records a write of the kind $kind to the property that $node refers to (or that the property it is an offset of),
     * in a new context.
     */
    public static function withWrite(CodeBase $code_base, Context $context, Node|string|int|float|null $node, int $kind): Context
    {
        foreach (self::getTargets($code_base, $context, $node) as $target) {
            $context = self::applyToTarget($context, $target, $kind, false);
        }
        return $context;
    }

    /**
     * Records a write of the kind $kind to the property that $node refers to, modifying $context
     * (for the arguments of a call, which are analyzed in the context of the call).
     */
    public static function applyWriteInPlace(CodeBase $code_base, Context $context, Node|string|int|float|null $node, int $kind): void
    {
        foreach (self::getTargets($code_base, $context, $node) as $target) {
            self::applyToTarget($context, $target, $kind, true);
        }
    }

    /**
     * @param array{0:string,1:?string,2:?Property} $target [receiver ('this', the name of a variable, or '' for static properties),
     *        the name of the property (or the key of a static property), or null for all of them, the property if known]
     */
    private static function applyToTarget(Context $context, array $target, int $kind, bool $in_place): Context
    {
        [$receiver, $name, $property] = $target;
        if ($name === null) {
            // A property that is not known: any of them may be written
            if ($receiver === '') {
                if ($in_place) {
                    $context->forgetStaticPropertyOverridesInPlace();
                    return $context;
                }
                return $context->withoutStaticPropertyOverrides();
            }
            $names = $receiver === 'this' ? $context->getThisPropertyOverrideNames() : $context->getVariablePropertyOverrideNames($receiver);
            foreach ($names as $overridden_name) {
                $context = self::setType($context, $receiver, $overridden_name, null, $in_place);
            }
            return $context;
        }
        $type = $kind === self::WRITE_UNTRACKED && $property ? self::getTypeAfterUntrackedWrite($property) : null;
        if ($type === null && !self::hasOverride($context, $receiver, $name)) {
            return $context;
        }
        return self::setType($context, $receiver, $name, $type, $in_place);
    }

    private static function hasOverride(Context $context, string $receiver, string $name): bool
    {
        if ($receiver === '') {
            return \in_array($name, $context->getStaticPropertyOverrideNames(), true);
        }
        if ($receiver === 'this') {
            return \in_array($name, $context->getThisPropertyOverrideNames(), true);
        }
        return \in_array($name, $context->getVariablePropertyOverrideNames($receiver), true);
    }

    private static function setType(Context $context, string $receiver, string $name, ?UnionType $type, bool $in_place): Context
    {
        if ($in_place) {
            if ($receiver === '') {
                $context->setStaticPropertyTypeInPlace($name, $type);
            } else {
                $context->setPropertyTypeInPlace($receiver, $name, $type);
            }
            return $context;
        }
        if ($receiver === '') {
            return $type !== null ? $context->withStaticPropertySetToTypeByName($name, $type) : $context->withoutStaticPropertyOverrides([$name]);
        }
        if ($receiver === 'this') {
            return $type !== null ? $context->withThisPropertySetToTypeByName($name, $type) : $context->withoutThisPropertyOverrides([$name]);
        }
        return $type !== null
            ? $context->withVariablePropertySetToTypeByName($receiver, $name, $type)
            : $context->withoutVariablePropertyOverrides($receiver, [$name]);
    }

    /**
     * The type of a property after a write that is not tracked: the declared type without null,
     * and the declared real type unchanged. Null if the declared type is only null, unknown or mixed (or there is none).
     */
    public static function getTypeAfterUntrackedWrite(Property $property): ?UnionType
    {
        if ($property->getRealUnionType()->isEmpty() && $property->getPHPDocUnionType()->isEmpty()) {
            return null;
        }
        $declared = $property->getUnionType()->withStaticResolvedInContext($property->getContext());
        if ($declared->isEmpty() || $declared->isNull() || $declared->hasMixedOrNonEmptyMixedType()) {
            return null;
        }
        $non_null = $declared->nonNullableClone();
        if ($non_null->isEmpty()) {
            return null;
        }
        return UnionType::of($non_null->getTypeSet(), $declared->getRealTypeSet());
    }

    /**
     * @return list<array{0:string,1:?string,2:?Property}> the properties that a write to $node writes (see applyToTarget())
     */
    private static function getTargets(CodeBase $code_base, Context $context, Node|string|int|float|null $node): array
    {
        if (!$node instanceof Node) {
            return [];
        }
        if ($node->kind === ast\AST_ARRAY) {
            $result = [];
            foreach ($node->children as $elem) {
                if ($elem instanceof Node) {
                    $result = \array_merge($result, self::getTargets($code_base, $context, $elem->children['value'] ?? null));
                }
            }
            return $result;
        }
        if ($node->kind === ast\AST_REF) {
            return self::getTargets($code_base, $context, $node->children['var']);
        }
        // A write to `$x->prop['k']['j']` changes `$x->prop`
        while ($node->kind === ast\AST_DIM) {
            $node = $node->children['expr'];
            if (!$node instanceof Node) {
                return [];
            }
        }
        if ($node->kind === ast\AST_STATIC_PROP) {
            $resolved = self::resolveStaticProperty($code_base, $context, $node);
            return [$resolved ? ['', $resolved[0], $resolved[1]] : ['', null, null]];
        }
        if ($node->kind !== ast\AST_PROP) {
            return [];
        }
        $expr = $node->children['expr'];
        if (!$expr instanceof Node || $expr->kind !== ast\AST_VAR) {
            return [];
        }
        $receiver = $expr->children['name'];
        if (!\is_string($receiver)) {
            return [];
        }
        $property_name = $node->children['prop'];
        if ($property_name instanceof Node) {
            // `$x->$name`: the name, if it is a known string
            $was_discarding_issues = Issue::$is_discarding_issues;
            Issue::$is_discarding_issues = true;
            try {
                $property_name = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $property_name)->asSingleScalarValueOrNull();
            } catch (Exception) {
                $property_name = null;
            } finally {
                Issue::$is_discarding_issues = $was_discarding_issues;
            }
            if (!\is_string($property_name)) {
                return [[$receiver, null, null]];
            }
            return [[$receiver, $property_name, null]];
        }
        if (!\is_string($property_name)) {
            return [];
        }
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $property = (new ContextNode($code_base, $context, $node))->getProperty(false);
        } catch (Exception) {
            $property = null;
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        return [[$receiver, $property_name, $property]];
    }

    /**
     * The key of the type inferred in the scope for the static property that $node (of kind ast\AST_STATIC_PROP) accesses
     * (the declaring FQSEN of the property that the access resolves to), or null if it is not tracked
     * (a dynamic class or property name, or a property or class that is not known).
     */
    public static function getStaticPropertyKey(CodeBase $code_base, Context $context, Node $node): ?string
    {
        return self::resolveStaticProperty($code_base, $context, $node)[0] ?? null;
    }

    /**
     * @return ?array{0:string,1:Property} the key (see getStaticPropertyKey()) and the static property that $node accesses
     */
    public static function resolveStaticProperty(CodeBase $code_base, Context $context, Node $node): ?array
    {
        $property_name = $node->children['prop'];
        $class_node = $node->children['class'];
        if (!\is_string($property_name) || !$class_node instanceof Node || $class_node->kind !== ast\AST_NAME) {
            return null;
        }
        $class_name = $class_node->children['name'];
        if (!\is_string($class_name)) {
            return null;
        }
        $lower = \strtolower($class_name);
        if ($lower === 'self' || $lower === 'static') {
            $class_fqsen = $context->getClassFQSENOrNull();
        } elseif ($lower === 'parent') {
            $class_fqsen = null;
            $class_in_scope_fqsen = $context->getClassFQSENOrNull();
            if ($class_in_scope_fqsen && $code_base->hasClassWithFQSEN($class_in_scope_fqsen)) {
                $class_in_scope = $code_base->getClassByFQSEN($class_in_scope_fqsen);
                $class_fqsen = $class_in_scope->hasParentType() ? $class_in_scope->getParentClassFQSEN() : null;
            }
        } else {
            $was_discarding_issues = Issue::$is_discarding_issues;
            Issue::$is_discarding_issues = true;
            try {
                $types = UnionTypeVisitor::unionTypeFromClassNode($code_base, $context, $class_node)->getTypeSet();
            } catch (Exception) {
                $types = [];
            } finally {
                Issue::$is_discarding_issues = $was_discarding_issues;
            }
            $class_fqsen = \count($types) === 1 && $types[0]->isObjectWithKnownFQSEN() ? FullyQualifiedClassName::fromType($types[0]) : null;
        }
        if ($class_fqsen === null) {
            return null;
        }
        $property = self::getStaticPropertyOfClass($code_base, $class_fqsen, $property_name);
        return $property ? [self::getKeyOfStaticProperty($property), $property] : null;
    }

    /**
     * The key of the static property $property_name of the class in scope (that `self::$property_name` accesses), or null
     */
    public static function getStaticPropertyKeyOfClassInScope(CodeBase $code_base, Context $context, string $property_name): ?string
    {
        $class_fqsen = $context->getClassFQSENOrNull();
        if ($class_fqsen === null) {
            return null;
        }
        $property = self::getStaticPropertyOfClass($code_base, $class_fqsen, $property_name);
        return $property ? self::getKeyOfStaticProperty($property) : null;
    }

    /**
     * The FQSEN of the declaration of a static property (for a property of a trait, the property of the class that uses the trait)
     */
    public static function getKeyOfStaticProperty(Property $property): string
    {
        return (string)($property->hasDefiningFQSEN() ? $property->getDefiningFQSEN() : $property->getFQSEN());
    }

    private static function getStaticPropertyOfClass(CodeBase $code_base, FullyQualifiedClassName $class_fqsen, string $property_name): ?Property
    {
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        if (!$class->hasPropertyWithName($code_base, $property_name)) {
            return null;
        }
        try {
            $property = $class->getPropertyByName($code_base, $property_name);
        } catch (Exception) {
            return null;
        }
        return $property->isStatic() ? $property : null;
    }
}
