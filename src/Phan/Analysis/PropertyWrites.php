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
 * - A write that is not tracked: then what is known depends on what is written.
 *   - Something inside the property (the node is an offset of it, `$x->prop['k']`): a reference to the offset
 *     (`$r = &$x->prop['k']`, `[&$x->prop['k']]`), an offset passed by reference (`f($x->prop['k'])`).
 *     PHP creates the array (or throws), so the property is not null after it: the declared type without null.
 *   - The whole property, with WRITE_REFERENCE: a reference to the property (`$r = &$x->prop`, `$x->prop = &$r`, `[&$x->prop]`,
 *     `foreach ($values as &$x->prop)`), the argument of a user-defined (or untyped) parameter by reference.
 *     Anything, null included, can be written through it: what was inferred is forgotten (the declared type, with null).
 *   - The whole property, with WRITE_CONTENTS: the elements of the property may be written, but not the property itself
 *     (`foreach ($x->prop as &$v)`, `['k' => &$r] = $x->prop`), or a call may have assigned it (a static property of another class,
 *     see PostOrderAnalysisVisitor): the declared type, without null if the property was not null before.
 *   - The whole property, with WRITE_NON_NULL: a parameter by reference of an internal function whose type does not accept null
 *     (`sort($x->prop)`): PHP throws for null, so the property is not null after the call: the declared type without null.
 *   Without null, the real type is still the declared real type (null included), so nothing is reported as "Real".
 *   If the declared type is only null, unknown or mixed, what was inferred is forgotten.
 *   Through a receiver that may be an instance of several classes with the property (`A|B $x`, `list<A|B> $list`), each other receiver
 *   gets the types of the properties of the classes that it may be (Context::widenPropertyOverridesOfReceiversOfTypePerClassInPlace()),
 *   and nothing is inferred for the receiver itself.
 * - WRITE_FORGET: what was inferred is forgotten (the declared type is used), e.g. `unset($x->prop)`.
 *
 * A property whose name or class is not known (`$x->$name`, `$class::$prop`) is treated as any of the properties
 * of the object (or any static property): what was inferred for those is forgotten.
 *
 * Static properties are identified by the property that the access resolves to (its declaring FQSEN),
 * the same for `self::`, `static::`, `parent::`, a class name and a `use` alias.
 *
 * A property whose type is inferred in the scope (`$this->a`, `$x->a`, `self::$a`) is itself a receiver (`$this->a->b`):
 * see getReceiverKey().
 */
final class PropertyWrites
{
    /** A reference to the property (or an offset of it), or an argument by reference: see the class comment */
    public const WRITE_REFERENCE = 1;
    /** The contents of the property may be written: see the class comment */
    public const WRITE_CONTENTS = 2;
    /** Written by something that cannot leave it null: see the class comment */
    public const WRITE_NON_NULL = 3;
    /** What was inferred is forgotten: the declared type is used */
    public const WRITE_FORGET = 4;

    /**
     * Records a write of the kind $kind to the property that $node refers to (or that the property it is an offset of),
     * in a new context.
     */
    public static function withWrite(CodeBase $code_base, Context $context, Node|string|int|float|null $node, int $kind): Context
    {
        foreach (self::getTargets($code_base, $context, $node) as $target) {
            $context = self::applyToTarget($code_base, $context, $target, $kind, false);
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
            self::applyToTarget($code_base, $context, $target, $kind, true);
        }
    }

    /**
     * @param array{0:?string,1:?string,2:?Property,3:bool,4?:?Node} $target [receiver ('this', the name of a variable, or '' for static properties,
     *        or null for a receiver that is not tracked: see getTargets()),
     *        the name of the property (or the key of a static property), or null for all of them, the property if known,
     *        whether something inside the property is written (an offset of it), the node of the access `$x->prop` for an instance property]
     */
    private static function applyToTarget(CodeBase $code_base, Context $context, array $target, int $kind, bool $in_place): Context
    {
        [$receiver, $name, $property, $is_inside] = $target;
        $property_node = $target[4] ?? null;
        if ($name === null) {
            // A property that is not known: any of them may be written
            if ($receiver === '') {
                if ($in_place) {
                    $context->forgetStaticPropertyOverridesInPlace();
                    return $context;
                }
                return $context->withoutStaticPropertyOverrides();
            }
            if ($receiver === null) {
                // (Not for a receiver that is not tracked: see getTargets())
                return $context;
            }
            $names = $receiver === 'this' ? $context->getThisPropertyOverrideNames() : $context->getVariablePropertyOverrideNames($receiver);
            foreach ($names as $overridden_name) {
                $context = self::setType($context, $receiver, $overridden_name, null, $in_place);
            }
            return $context;
        }
        $type_after_untracked_write = null;
        // For a receiver that may be an instance of several classes with the property (`A|B $x`), the type after the write
        // of the property of each of them. (Nothing is inferred for the receiver itself: a read gives the type of the property of one
        // of the classes, and what is inferred is not changed by `instanceof B`)
        $types_after_untracked_write_of_candidates = null;
        if ($property && $kind !== self::WRITE_FORGET) {
            if ($receiver === '') {
                $type_after_untracked_write = self::getTypeAfterUntrackedWrite($property);
            } else {
                if ($receiver !== 'this' && $property_node !== null) {
                    $types_after_untracked_write_of_candidates = self::getTypesAfterUntrackedWriteOfCandidates($code_base, $context, $property_node, $name);
                }
                if ($types_after_untracked_write_of_candidates === null) {
                    $type_after_untracked_write = self::getTypeAfterUntrackedWriteOfInstanceProperty($code_base, $context, $receiver, $name, $property, $property_node);
                }
            }
        }
        if ($receiver !== '') {
            if (!$in_place) {
                $context = $context->withScope(clone($context->getScope()));
            }
            // Another variable (or `$this`) may refer to the same object: it may have any value after a reference to the whole property,
            // and it is not null if it was not null after the other writes.
            $is_reference_to_whole = !$is_inside && $kind === self::WRITE_REFERENCE;
            $written_type = $is_reference_to_whole ? null : $type_after_untracked_write;
            $written_types_of_candidates = $is_reference_to_whole ? null : $types_after_untracked_write_of_candidates;
            if ($receiver === null) {
                // A receiver that is not tracked: nothing is inferred for it, but it may be the object of a tracked receiver of its type
                self::widenReceiversAfterWriteThroughUntrackedReceiver($code_base, $context, $property_node?->children['expr'], $name, $written_type, $written_types_of_candidates);
                return $context;
            }
            if ($written_types_of_candidates !== null) {
                $context->widenPropertyOverridesOfOtherReceiversPerClassInPlace($code_base, $receiver, $name, $written_types_of_candidates);
            } else {
                $context->widenPropertyOverridesOfOtherReceiversInPlace($code_base, $receiver, $name, $written_type);
            }
        }
        $type = null;
        if ($type_after_untracked_write !== null) {
            if ($is_inside || $kind === self::WRITE_NON_NULL) {
                $type = $type_after_untracked_write;
            } elseif ($kind === self::WRITE_CONTENTS && $property && !self::mayBeNull($context, $receiver, $name, $property)) {
                $type = $type_after_untracked_write;
            }
        }
        if ($type === null && !self::hasOverride($context, $receiver, $name)) {
            return $context;
        }
        return self::setType($context, $receiver, $name, $type, $in_place);
    }

    /**
     * After a write to `$receiver->$name` (not static): another variable (or `$this`) may refer to the same object,
     * so what was inferred about its property also gets the type of `$receiver->$name` after the write. Modifies $context.
     */
    public static function widenOtherReceiversToTypeAfterWrite(CodeBase $code_base, Context $context, string $receiver, string $name): void
    {
        $context->widenPropertyOverridesOfOtherReceiversInPlace(
            $code_base,
            $receiver,
            $name,
            $receiver === 'this' ? $context->getThisPropertyIfOverridden($name) : $context->getVariablePropertyIfOverridden($receiver, $name)
        );
    }

    /**
     * After a write to `->$name` of the receiver expression $expr that is not tracked (`$list[0]->prop`, `$x->getA()->prop`: getReceiverKey()
     * returns null): it may be the object of a tracked receiver, so what was inferred for its property also gets $written_type,
     * or, for null, is forgotten (see Context::widenPropertyOverridesOfReceiversOfTypeInPlace()). Modifies $context.
     * The caller checks Context::hasPropertyOverrideOfAnyReceiver() first.
     * @param ?non-empty-list<array{0:UnionType,1:?UnionType}> $written_types_of_candidates for a receiver that may be an instance of several classes
     *        with the property, each class with the type of its property after the write (see getTypesAfterUntrackedWriteOfCandidates()),
     *        used instead of $written_type: see Context::widenPropertyOverridesOfReceiversOfTypePerClassInPlace()
     */
    public static function widenReceiversAfterWriteThroughUntrackedReceiver(CodeBase $code_base, Context $context, Node|string|int|float|null $expr, string $name, ?UnionType $written_type, ?array $written_types_of_candidates = null): void
    {
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $receiver_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr, false);
        } catch (Exception) {
            $receiver_type = null;
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        if ($written_types_of_candidates !== null) {
            $context->widenPropertyOverridesOfReceiversOfTypePerClassInPlace($code_base, $receiver_type, $name, $written_types_of_candidates);
        } else {
            $context->widenPropertyOverridesOfReceiversOfTypeInPlace($code_base, $receiver_type, $name, $written_type);
        }
    }

    /**
     * The type of the property that $property_node accesses through a receiver that is not tracked (`$list[0]->prop`) after a write inside it
     * (`$list[0]->prop[] = $v`): PHP creates the array (or throws), so it is the declared type without null, as for the other writes inside
     * a property (see getTypeAfterUntrackedWriteOfInstanceProperty()). Null if it is not known.
     * (For a receiver that may be an instance of several classes with the property, see getTypeAfterUntrackedWriteOfCandidate())
     * @param Node $property_node the access `$expr->prop` (of kind ast\AST_PROP)
     */
    public static function getTypeAfterWriteInsidePropertyOfUntrackedReceiver(CodeBase $code_base, Context $context, Property $property, Node $property_node): ?UnionType
    {
        return self::getTypeAfterUntrackedWriteOfInstanceProperty($code_base, $context, null, $property->getName(), $property, $property_node);
    }

    /**
     * A call may have assigned the static property $key (of another class): see WRITE_CONTENTS. Modifies $context.
     */
    public static function applyContentsWriteToStaticPropertyInPlace(CodeBase $code_base, Context $context, string $key, Property $property): void
    {
        self::applyToTarget($code_base, $context, ['', $key, $property, false], self::WRITE_CONTENTS, true);
    }

    /**
     * Returns true if the property may be null before the write (the type inferred for it, or its declared type)
     */
    private static function mayBeNull(Context $context, string $receiver, string $name, Property $property): bool
    {
        if ($receiver === '') {
            $type = $context->getStaticPropertyIfOverridden($name);
        } elseif ($receiver === 'this') {
            $type = $context->getThisPropertyIfOverridden($name);
        } else {
            $type = $context->getVariablePropertyIfOverridden($receiver, $name);
        }
        $type ??= $property->getUnionType();
        return $type->isEmpty() || $type->containsNullableOrUndefined();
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
     * The type of `$receiver->$name` that is not null after a write that is not tracked: the type of a read of it without what was inferred
     * in the scope (the declared type, with the template types of the receiver), without null.
     * Null if it is not known (the declared type applies when the property is read).
     * (For a receiver that may be an instance of several classes with the property, see getTypesAfterUntrackedWriteOfCandidates())
     * @param ?string $receiver null for a receiver that is not tracked (nothing is inferred for it)
     */
    private static function getTypeAfterUntrackedWriteOfInstanceProperty(CodeBase $code_base, Context $context, ?string $receiver, string $name, Property $property, ?Node $property_node): ?UnionType
    {
        if ($property_node === null || self::getTypeAfterUntrackedWrite($property) === null) {
            return null;
        }
        if ($receiver === null) {
            $context_without = $context;
        } else {
            $context_without = $receiver === 'this' ? $context->withoutThisPropertyOverrides([$name]) : $context->withoutVariablePropertyOverrides($receiver, [$name]);
        }
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $read_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context_without, $property_node, false);
        } catch (Exception) {
            return null;
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        if ($read_type->isEmpty() || $read_type->isNull() || $read_type->hasMixedOrNonEmptyMixedType()) {
            return null;
        }
        $non_null = $read_type->nonNullableClone();
        return $non_null->isEmpty() ? null : $non_null;
    }

    /**
     * For a write that is not tracked through a receiver that may be an instance of several classes with the property $name
     * (`A|B $x`, `list<A|B> $list`): each of these classes with the type of its property after the write
     * (getTypeAfterUntrackedWriteOfCandidate()). Null for one class or none (the type of a read of the property is used then).
     * @param Node $property_node the access `$expr->prop` (of kind ast\AST_PROP)
     * @return ?non-empty-list<array{0:UnionType,1:?UnionType}>
     */
    private static function getTypesAfterUntrackedWriteOfCandidates(CodeBase $code_base, Context $context, Node $property_node, string $name): ?array
    {
        $candidates = self::getCandidates($code_base, $context, $property_node->children['expr'], $name);
        if (\count($candidates) < 2) {
            return null;
        }
        $result = [];
        foreach ($candidates as [$class_type, $property]) {
            $result[] = [$class_type, self::getTypeAfterUntrackedWriteOfCandidate($code_base, $context, $property)];
        }
        return $result;
    }

    /**
     * The type of the property of one of the classes that a receiver may be an instance of after a write that is not tracked:
     * its declared type without null (getTypeAfterUntrackedWrite()). Null if that is not known: an untyped property, a type that is only
     * null or mixed, an assignment that is intercepted (a magic property, hooks), or a template type (only a read through the receiver
     * gives the type arguments of the class).
     */
    public static function getTypeAfterUntrackedWriteOfCandidate(CodeBase $code_base, Context $context, Property $property): ?UnionType
    {
        $type = self::getTypeAfterUntrackedWrite($property);
        if ($type === null || $type->hasTemplateTypeRecursive()
            || AssignmentVisitor::isAssignmentToPropertyIntercepted($code_base, $context, $property, false)) {
            return null;
        }
        return $type;
    }

    /**
     * The classes that the receiver $expr may be an instance of that have a property $name, each (as a type) with that property.
     * For an inherited property, the class is the one of the type of the receiver, not the class that declares the property.
     * @return list<array{0:UnionType,1:Property}>
     */
    public static function getCandidates(CodeBase $code_base, Context $context, Node|string|int|float|null $expr, string $name): array
    {
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $result = [];
            foreach (UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr, false)->asClassList($code_base, $context) as $clazz) {
                if ($clazz->hasPropertyWithName($code_base, $name)) {
                    $result[] = [$clazz->getFQSEN()->asType()->asPHPDocUnionType(), $clazz->getInstancePropertyByName($code_base, $name)];
                }
            }
            return $result;
        } catch (Exception) {
            return [];
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
    }

    /**
     * The type of a property that is not null after a write that is not tracked: the declared type without null,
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
     * @return list<array{0:?string,1:?string,2:?Property,3:bool,4?:?Node}> the properties that a write to $node writes (see applyToTarget())
     */
    private static function getTargets(CodeBase $code_base, Context $context, Node|string|int|float|null $node, bool $is_inside = false): array
    {
        if (!$node instanceof Node) {
            return [];
        }
        if ($node->kind === ast\AST_ARRAY) {
            $result = [];
            foreach ($node->children as $elem) {
                if ($elem instanceof Node) {
                    $result = \array_merge($result, self::getTargets($code_base, $context, $elem->children['value'] ?? null, $is_inside));
                }
            }
            return $result;
        }
        if ($node->kind === ast\AST_REF) {
            return self::getTargets($code_base, $context, $node->children['var'], $is_inside);
        }
        // A write to `$x->prop['k']['j']` changes `$x->prop`
        while ($node->kind === ast\AST_DIM) {
            $is_inside = true;
            $node = $node->children['expr'];
            if (!$node instanceof Node) {
                return [];
            }
        }
        if ($node->kind === ast\AST_STATIC_PROP) {
            $resolved = self::resolveStaticProperty($code_base, $context, $node);
            return [$resolved ? ['', $resolved[0], $resolved[1], $is_inside] : ['', null, null, $is_inside]];
        }
        if ($node->kind !== ast\AST_PROP) {
            return [];
        }
        $expr = $node->children['expr'];
        $receiver = self::getReceiverKey($code_base, $context, $expr);
        $property_name = $node->children['prop'];
        if ($property_name instanceof Node) {
            // `$x->$name`: the name, if it is a known string
            $property_name = self::getKnownPropertyName($code_base, $context, $property_name);
            if ($property_name === null) {
                // (For a receiver that is not tracked, what was inferred for the tracked receivers is left as it is)
                return $receiver !== null ? [[$receiver, null, null, $is_inside]] : [];
            }
            // Look up the property as for `$x->name`
            $node = new Node(ast\AST_PROP, $node->flags, ['expr' => $expr, 'prop' => $property_name], $node->lineno);
        }
        if (!\is_string($property_name)) {
            return [];
        }
        if ($receiver === null && !$context->hasPropertyOverrideOfAnyReceiver($property_name)) {
            // A receiver that is not tracked (`$list[0]->prop`, `$x->getA()->prop`) may be the object of a tracked receiver (see applyToTarget()),
            // which matters only if a type is inferred for a property with this name
            return [];
        }
        return [[$receiver, $property_name, self::getInstanceProperty($code_base, $context, $node), $is_inside, $node]];
    }

    /**
     * The receiver (see applyToTarget()) for the receiver expression $expr_node of an instance property access, or null if it is not tracked:
     * the name of a variable (`this` included), or the key of a property whose type is inferred in the scope:
     * `this->a` for `$this->a`, `x->a` for `$x->a`, `this->a->b` for `$this->a->b`, the key of a static property for `self::$a`.
     * (An assignment to a property of a static property gives the static property a type in the scope: see withStaticPropertyReceiver())
     * What is inferred for the properties of such a receiver applies while the type inferred for it is unchanged:
     * Context forgets it when that type is set or forgotten.
     */
    public static function getReceiverKey(CodeBase $code_base, Context $context, Node|string|int|float|null $expr_node): ?string
    {
        if (!$expr_node instanceof Node) {
            return null;
        }
        if ($expr_node->kind === ast\AST_VAR) {
            $name = $expr_node->children['name'];
            return \is_string($name) ? $name : null;
        }
        if ($expr_node->kind === ast\AST_PROP || $expr_node->kind === ast\AST_NULLSAFE_PROP) {
            // (`$x?->a` is the same receiver as `$x->a`)
            $receiver = self::getReceiverKey($code_base, $context, $expr_node->children['expr']);
            if ($receiver === null) {
                return null;
            }
            // (`$this->$name` with a name that is a known string is `$this->a`, as in getTargets())
            $name = self::getKnownPropertyName($code_base, $context, $expr_node->children['prop']);
            if ($name === null) {
                return null;
            }
            // (Each check starts with a lookup of the variable that holds the types for the receiver: cheap when nothing is inferred)
            $type = $receiver === 'this' ? $context->getThisPropertyIfOverridden($name) : $context->getVariablePropertyIfOverridden($receiver, $name);
            if ($type === null) {
                return null;
            }
            // A read of a magic property or of a property with hooks may return another object each time
            // (a condition gives such a property a type in the scope: `if ($x->a !== null)`)
            $property = self::getInstanceProperty($code_base, $context, $expr_node);
            if ($property !== null && AssignmentVisitor::isAssignmentToPropertyIntercepted($code_base, $context, $property, $receiver === 'this')) {
                return null;
            }
            return $receiver . '->' . $name;
        }
        if ($expr_node->kind === ast\AST_STATIC_PROP && $context->getScope()->hasVariableWithName(Context::VAR_NAME_STATIC_PROPERTIES)) {
            $key = self::getStaticPropertyKey($code_base, $context, $expr_node);
            if ($key === null) {
                return null;
            }
            $is_possibly_undefined = false;
            return $context->getStaticPropertyIfOverridden($key, $is_possibly_undefined) !== null && !$is_possibly_undefined ? $key : null;
        }
        return null;
    }

    /**
     * For an assignment to a property through the static property $expr_node (`self::$a->prop = v`, `static::$a->prop = v`,
     * `Cls::$a->prop = v`): makes the static property a receiver (see getReceiverKey()) if it is not one yet, by giving it, in the
     * returned context, the type that it has here as its inferred type. The write shows that the static property holds an object,
     * as a check of it would, so what is assigned to its property applies until the static property changes.
     * The type is not narrowed to non-null, as for a variable receiver (`$x->prop = v` does not narrow `$x`).
     * Returns $context unchanged if the static property is not known, is a receiver already or has no known type,
     * or if types are inferred for static properties on only some of the branches that lead here and other static properties are among them.
     */
    public static function withStaticPropertyReceiver(CodeBase $code_base, Context $context, Node|string|int|float|null $expr_node): Context
    {
        if (!$expr_node instanceof Node || $expr_node->kind !== ast\AST_STATIC_PROP) {
            return $context;
        }
        $key = self::getStaticPropertyKey($code_base, $context, $expr_node);
        if ($key === null) {
            return $context;
        }
        $is_possibly_undefined = false;
        if ($context->getStaticPropertyIfOverridden($key, $is_possibly_undefined) !== null && !$is_possibly_undefined) {
            return $context;
        }
        // ($is_possibly_undefined is set whenever types are inferred for static properties: true if that is only on some of the branches)
        if ($is_possibly_undefined && \array_diff($context->getStaticPropertyOverrideNames(), [$key])) {
            // Setting the type of one static property would make Context read the others with their declared type alone
            // (see Context::withStaticPropertySetToTypeByName() and Context::addArrayShapeTypes()), so they are left as they are.
            return $context;
        }
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr_node, false);
        } catch (Exception) {
            return $context;
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        if ($type->isEmpty()) {
            return $context;
        }
        return $context->withStaticPropertySetToTypeByName($key, $type);
    }

    /**
     * The name of the property for the `prop` child of a property access: the string, or for `$x->$name` the value of the name
     * if it is a known string (without emitting issues). Null if it is not known.
     */
    private static function getKnownPropertyName(CodeBase $code_base, Context $context, Node|string|int|float|null $name): ?string
    {
        if (!$name instanceof Node) {
            return \is_string($name) ? $name : null;
        }
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $name = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $name)->asSingleScalarValueOrNull();
        } catch (Exception) {
            return null;
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        return \is_string($name) ? $name : null;
    }

    /**
     * Returns the instance property that $node refers to, or null if it is not found (without emitting issues)
     * @param Node $node a node of kind ast\AST_PROP with a name
     */
    public static function getInstanceProperty(CodeBase $code_base, Context $context, Node $node): ?Property
    {
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            return (new ContextNode($code_base, $context, $node))->getProperty(false);
        } catch (Exception) {
            return null;
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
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
        if (!$property->isStatic()) {
            // A magic property that the class declares for an inherited real static property: `Cls::$prop` is that static property
            // (see Clazz::getPropertyByNameInContext())
            $property = $property->getRealPropertyForAccessibleScope();
        }
        return $property && $property->isStatic() ? $property : null;
    }
}
