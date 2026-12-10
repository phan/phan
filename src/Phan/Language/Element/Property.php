<?php

declare(strict_types=1);

namespace Phan\Language\Element;

use ast;
use Closure;
use Phan\AST\ASTReverter;
use Phan\CodeBase;
use Phan\Exception\IssueException;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Comment\CustomAnnotation;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\Scope\PropertyScope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\NullType;
use Phan\Language\UnionType;
use TypeError;

/**
 * Phan's representation of a class/trait/interface's property (including magic and dynamic properties)
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 * @phan-file-suppress PhanPluginNoCommentOnPublicMethod TODO: Add comments
 * @method FullyQualifiedPropertyName getDefiningFQSEN()
 */
class Property extends ClassElement
{
    use ElementFutureUnionType;
    use ClosedScopeElement;
    use HasAttributesTrait;

    /**
     * @var ?FullyQualifiedPropertyName If this was originally defined in a trait, this is the trait's defining fqsen.
     * This is tracked separately from getDefiningFQSEN() in order to not break access checks on protected/private properties.
     * Used for dead code detection.
     */
    private $real_defining_fqsen;

    /**
     * @var ?FullyQualifiedPropertyName If this property redeclares a property from an ancestor class
     * (e.g. to widen visibility), this is the FQSEN of the ancestor property it overrides.
     * Used to inherit the ancestor's declared/inferred type when this property has no type of its own.
     */
    private $overridden_fqsen;

    /**
     * @var UnionType The real union type of this property
     * This does not change.
     */
    private $real_union_type;

    /**
     * @var ?UnionType the phpdoc union type of this property
     */
    private $phpdoc_union_type;

    /**
     * @var ?UnionType the default type
     */
    private $default_type;

    /**
     * @var ?array{0:UnionType,1:UnionType,2:string,3:int}
     * [phpdoc type, default type, representation of the default, line number] of a TypeMismatchPropertyDefault
     * check that failed during the parse phase. Classes referenced by the default (e.g. an invokable class, or an
     * implementation of the declared interface) may not have been parsed yet, so the check is repeated
     * in PropertyTypesAnalyzer once all classes are known.
     */
    private $pending_default_type_check;

    /**
     * @var ?PropertyHook The 'get' hook for this property (PHP 8.4+)
     */
    private $get_hook;

    /**
     * @var ?PropertyHook The 'set' hook for this property (PHP 8.4+)
     */
    private $set_hook;

    /**
     * @var ?Property the magic property that a doc comment declared with (at)property, (at)property-read or (at)property-write
     * for this real, non-public property.
     * The real property is used where it is accessible, and the magic property (accessed through __get()/__set()) is used elsewhere.
     */
    private $magic_property_for_inaccessible_scope = null;

    /**
     * @var ?Property for a magic property that a doc comment of a subclass declared with (at)property, (at)property-read
     * or (at)property-write for a real, non-public property that the subclass inherits (e.g. to narrow its type):
     * the real property. The magic property replaces it, but it is not read-only or write-only where the real property is accessible.
     */
    private $real_property_for_accessible_scope = null;

    /**
     * @var bool for a magic property declared in the doc comment of a class: whether the class also declares a real
     * (public or static) property with that name, which the magic property replaces.
     */
    private $hides_real_declaration = false;

    /**
     * @param Context $context
     * The context in which the structural element lives
     *
     * @param string $name
     * The name of the typed structural element
     *
     * @param UnionType $type
     * A '|' delimited set of types satisfied by this
     * typed structural element.
     *
     * @param int $flags
     * The flags property contains node specific flags. It is
     * always defined, but for most nodes it is always zero.
     * ast\kind_uses_flags() can be used to determine whether
     * a certain kind has a meaningful flags value.
     */
    public function __construct(
        Context $context,
        string $name,
        UnionType $type,
        int $flags,
        FullyQualifiedPropertyName $fqsen,
        UnionType $real_union_type
    ) {
        $internal_scope = new PropertyScope(
            $context->getScope(),
            $fqsen
        );
        $context = $context->withScope($internal_scope);
        parent::__construct(
            $context,
            $name,
            $type,
            $flags,
            $fqsen
        );

        // Presume that this is the original definition
        // of this property, and let it be overwritten
        // if it isn't.
        $this->setDefiningFQSEN($fqsen);
        $this->real_defining_fqsen = $fqsen;
        $this->real_union_type = $real_union_type;

        // Set an internal scope, so that issue suppressions can be placed on property doc comments.
        // (plugins acting on properties would then pick those up).
        // $fqsen is used to locate this property.
        $this->setInternalScope($internal_scope);
    }

    /**
     * @return FullyQualifiedPropertyName the FQSEN with the original definition (Even if this is private/protected and inherited from a trait). Used for dead code detection.
     *                                    Inheritance tests use getDefiningFQSEN() so that access checks won't break.
     */
    public function getRealDefiningFQSEN(): FullyQualifiedPropertyName
    {
        return $this->real_defining_fqsen ?? $this->getDefiningFQSEN();
    }

    /**
     * Returns the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of the declaration.
     * They are kept by the class that declares the property (Clazz::getCustomAnnotationsOfProperty()), which is found
     * through getRealDefiningFQSEN(), also for inherited copies and the copies imported from traits.
     *
     * @return list<CustomAnnotation>
     */
    public function getCustomAnnotations(CodeBase $code_base): array
    {
        $fqsen = $this->getRealDefiningFQSEN();
        $class_fqsen = $fqsen->getFullyQualifiedClassName();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return [];
        }
        return $code_base->getClassByFQSENWithoutHydrating($class_fqsen)->getCustomAnnotationsOfProperty($fqsen->getName());
    }

    /**
     * Records that this property redeclares (overrides) the property with the given FQSEN
     * from an ancestor class.
     */
    public function setOverriddenFQSEN(FullyQualifiedPropertyName $fqsen): void
    {
        $this->overridden_fqsen = $fqsen;
    }

    /**
     * @return ?FullyQualifiedPropertyName the FQSEN of the ancestor property this property overrides,
     * or null if this property does not redeclare an ancestor property.
     */
    public function getOverriddenFQSEN(): ?FullyQualifiedPropertyName
    {
        return $this->overridden_fqsen;
    }

    /**
     * Returns the visibility for this property in context of reading (for issue messages and stubs)
     */
    public function getVisibilityName(): string
    {
        if ($this->isPrivate()) {
            return 'private';
        } elseif ($this->isProtected()) {
            return 'protected';
        } else {
            return 'public';
        }
    }

    /**
     * Returns the visibility for this property in context of setting (for issue messages and stubs)
     */
    public function getVisibilitySetName(): ?string
    {
        if ($this->isPrivateSet()) {
            return 'private';
        } elseif ($this->isProtectedSet()) {
            return 'protected';
        } elseif ($this->isPublicSet()) {
            return 'public';
        }

        return null;
    }

    public function __toString(): string
    {
        $string = $this->getVisibilityName() . ' ';

        $visibilitySet = $this->getVisibilitySetName();
        if (null !== $visibilitySet) {
            $string .= $visibilitySet . '(set) ';
        }

        if ($this->isStatic()) {
            $string .= 'static ';
        }

        // Since the UnionType can be a future, and that
        // can throw an exception, we catch it and ignore it
        try {
            $union_type = $this->getUnionType()->__toString();
            if ($union_type !== '') {
                $string .= "$union_type ";
            } // Don't emit 2 spaces if there is no union type
        } catch (\Exception) {
            // do nothing
        }

        $string .= "\${$this->name}";

        return $string;
    }

    /**
     * Returns a representation of the visibility for issue messages.
     */
    public function asVisibilityAndFQSENString(): string
    {
        return $this->getVisibilityName() . ' ' . $this->asPropertyFQSENString();
    }

    /**
     * Returns a representation of the property's FQSEN for issue messages.
     */
    public function asPropertyFQSENString(): string
    {
        return $this->getClassFQSEN()->__toString() .
            ($this->isStatic() ? '::$' : '->') .
            $this->name;
    }

    /**
     * @return string the representation of this FQSEN for issue messages.
     * @override
     */
    public function getRepresentationForIssue(): string
    {
        return $this->asPropertyFQSENString();
    }

    /**
     * Override the default getter to fill in a future
     * union type if available.
     * @throws IssueException if getFutureUnionType fails.
     */
    public function getUnionType(): UnionType
    {
        if (null !== ($union_type = $this->getFutureUnionType())) {
            $this->setUnionType(parent::getUnionType()->withUnionType($union_type->asNonLiteralType()));
        }

        return parent::getUnionType();
    }

    /**
     * @return FullyQualifiedPropertyName
     * The fully-qualified structural element name of this
     * structural element
     * @suppress PhanTypeMismatchReturn
     */
    public function getFQSEN(): FullyQualifiedPropertyName
    {
        return $this->fqsen;
    }

    public function getMarkupDescription(): string
    {
        $string = $this->getVisibilityName() . ' ';

        if ($this->isStatic()) {
            $string .= 'static ';
        }

        $string .= "\${$this->name}";

        return $string;
    }


    /**
     * Returns a stub declaration for this property that can be used to build a class stub
     * in `tool/make_stubs`.
     */
    public function toStub(): string
    {
        $string = '';
        if (self::shouldAddDescriptionsToStubs()) {
            $description = (string)MarkupDescription::extractDescriptionFromDocComment($this);
            if ($description !== '') {
                if ($this->real_union_type->isEmptyOrMixed() && !$this->getUnionType()->isEmptyOrMixed()) {
                    $description = "@var {$this->getUnionType()} $description";
                }
                $string .= MarkupDescription::convertStringToDocComment($description, '    ');
            }
        }
        $string .= '    ' . $this->getVisibilityName() . ' ';

        if ($this->isStatic()) {
            $string .= 'static ';
        }

        $string .= "\${$this->name}";
        $string .= ';';

        return $string;
    }

    /**
     * Used by daemon mode to restore an element to the state it had before parsing.
     * @internal
     */
    public function createRestoreCallback(): ?Closure
    {
        $future_union_type = $this->future_union_type;
        if ($future_union_type === null) {
            // We already inferred the type for this class constant/global constant.
            // Nothing to do.
            return null;
        }
        // If this refers to a class constant in another file,
        // the resolved union type might change if that file changes.
        return function () use ($future_union_type): void {
            $this->future_union_type = $future_union_type;
            // Probably don't need to call setUnionType(mixed) again...
        };
    }

    /**
     * Returns the magic property that a doc comment declared for this real, non-public property, if there is one.
     * It is used to access this property from scopes where this property is inaccessible (through __get()/__set()).
     */
    public function getMagicPropertyForInaccessibleScope(): ?Property
    {
        return $this->magic_property_for_inaccessible_scope;
    }

    /**
     * Records the magic property that a doc comment declared (with (at)property, (at)property-read or (at)property-write)
     * for this real, non-public property.
     */
    public function setMagicPropertyForInaccessibleScope(?Property $magic_property): void
    {
        $this->magic_property_for_inaccessible_scope = $magic_property;
    }

    /**
     * Records that this magic property replaces a real (public instance) declaration of the same class.
     */
    public function setHidesRealDeclaration(): void
    {
        $this->hides_real_declaration = true;
    }

    /**
     * Returns true if this magic property replaces a real (public instance) declaration of the same class.
     * (What that declaration is, e.g. whether it has a set hook, is not known)
     */
    public function hidesRealDeclaration(): bool
    {
        return $this->hides_real_declaration;
    }

    /**
     * Returns the real, non-public property that this magic property replaces in a subclass, if there is one.
     */
    public function getRealPropertyForAccessibleScope(): ?Property
    {
        return $this->real_property_for_accessible_scope;
    }

    /**
     * Records the real, non-public property that this magic property replaces in a subclass.
     */
    public function setRealPropertyForAccessibleScope(Property $real_property): void
    {
        $this->real_property_for_accessible_scope = $real_property;
    }

    /**
     * Returns true if this is a magic property that replaces a real property that is accessible from $context,
     * so that it can be read and written there whether or not it is declared with (at)property-read or (at)property-write.
     */
    public function isMagicPropertyForRealPropertyAccessibleFrom(CodeBase $code_base, Context $context, bool $is_read): bool
    {
        return $this->getRealPropertyAccessibleFrom($code_base, $context, $is_read) !== null;
    }

    /**
     * Returns the real property that this magic property replaces in a subclass, if it is accessible from $context.
     * Its own restrictions (e.g. `readonly` or (at)phan-read-only) apply there instead of those of the magic property.
     */
    public function getRealPropertyAccessibleFrom(CodeBase $code_base, Context $context, bool $is_read): ?Property
    {
        $real_property = $this->real_property_for_accessible_scope;
        // (A real static property has its own storage, and is not accessed in place of the magic property: see Clazz::getPropertyByNameInContext())
        if ($real_property !== null && !$real_property->isStatic() && $real_property->isAccessibleFromClass($code_base, $context->getClassFQSENOrNull(), $is_read)) {
            return $real_property;
        }
        return null;
    }

    /**
     * Returns true if this is a magic property declared with (at)property, (at)property-read or (at)property-write
     * in the doc comment of a class (not a copy for (at)mixin or (at)require-extends)
     */
    public function isMagicPropertyFromClassDocComment(): bool
    {
        return $this->isFromPHPDoc() && !($this->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION);
    }

    /**
     * Returns true if this is a real, non-public instance property, which a magic property declared with
     * (at)property, (at)property-read or (at)property-write can stand for outside of the scopes where it is accessible,
     * or a real static property (of any visibility), which can be paired with a magic property of the same name
     * that is used for instance accesses (`$obj->prop` goes to __get()/__set(), `Cls::$prop` to the static property).
     */
    public function canHaveMagicPropertyForInaccessibleScope(): bool
    {
        return !$this->isFromPHPDoc() && !$this->isDynamicProperty() && ($this->isStatic() || !$this->isPublic());
    }

    /**
     * Returns true if at least one of the references to this property was **reading** the property
     *
     * Precondition: Config::get_track_references() === true
     */
    public function hasReadReference(): bool
    {
        return $this->getPhanFlagsHasState(Flags::WAS_PROPERTY_READ);
    }

    public function setHasReadReference(): void
    {
        $this->enablePhanFlagBits(Flags::WAS_PROPERTY_READ);
    }

    /**
     * Returns true if at least one of the references to this property was **writing** the property
     *
     * Precondition: Config::get_track_references() === true
     */
    public function hasWriteReference(): bool
    {
        return $this->getPhanFlagsHasState(Flags::WAS_PROPERTY_WRITTEN);
    }

    public function setHasWriteReference(): void
    {
        $this->enablePhanFlagBits(Flags::WAS_PROPERTY_WRITTEN);
    }

    /**
     * Copy addressable references from an element of the same subclass
     * @override
     */
    public function copyReferencesFrom(AddressableElement $element): void
    {
        if ($this === $element) {
            // Should be impossible
            return;
        }
        if (!($element instanceof Property)) {
            throw new TypeError('Expected $element to be Phan\Language\Element\Property in ' . __METHOD__);
        }
        foreach ($element->reference_list as $key => $file_ref) {
            $this->reference_list[$key] = $file_ref;
        }
        if ($element->hasReadReference()) {
            $this->setHasReadReference();
        }
        if ($element->hasWriteReference()) {
            $this->setHasWriteReference();
        }
    }

    /**
     * @internal
     */
    protected const _IS_DYNAMIC_OR_MAGIC = Flags::IS_FROM_PHPDOC | Flags::IS_DYNAMIC_PROPERTY;

    /**
     * Equivalent to $this->isDynamicProperty() || $this->isFromPHPDoc()
     * i.e. this is a property that is not created from an AST_PROP_ELEM Node.
     */
    public function isDynamicOrFromPHPDoc(): bool
    {
        return ($this->getPhanFlags() & self::_IS_DYNAMIC_OR_MAGIC) !== 0;
    }

    /**
     * @return bool
     * True if this is a magic phpdoc property (declared via (at)property (-read,-write,) on class declaration phpdoc)
     */
    public function isFromPHPDoc(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_FROM_PHPDOC);
    }

    /**
     * @param bool $from_phpdoc - True if this is a magic phpdoc property (declared via (at)property (-read,-write,) on class declaration phpdoc)
     * @suppress PhanUnreferencedPublicMethod the caller now just sets all phan flags at once (including IS_READ_ONLY)
     */
    public function setIsFromPHPDoc(bool $from_phpdoc): void
    {
        $this->setPhanFlags(
            Flags::bitVectorWithState(
                $this->getPhanFlags(),
                Flags::IS_FROM_PHPDOC,
                $from_phpdoc
            )
        );
    }

    /**
     * Record whether this property contains `static` anywhere in the original union type.
     */
    public function setHasStaticInUnionType(bool $has_static): void
    {
        $this->setPhanFlags(
            Flags::bitVectorWithState(
                $this->getPhanFlags(),
                Flags::HAS_STATIC_UNION_TYPE,
                $has_static
            )
        );
    }

    /**
     * Does this property contain `static` anywhere in the original union type?
     */
    public function hasStaticInUnionType(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_STATIC_UNION_TYPE);
    }

    /**
     * Was this property undeclared (and created at runtime)?
     */
    public function isDynamicProperty(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_DYNAMIC_PROPERTY);
    }

    /**
     * Is this property declared in a way hinting that it should only be written to?
     * (E.g. magic properties declared as (at)property-read, regular properties with (at)phan-read-only)
     */
    public function isReadOnly(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_READ_ONLY);
    }

    /**
     * Is this property declared with a default value, e.g. `public int $x = 1;`?
     * (false for a promoted constructor property: the default belongs to the parameter)
     */
    public function hasDefaultValue(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_DEFAULT_VALUE);
    }

    /**
     * Record whether this property is declared with a default value.
     */
    public function setHasDefaultValue(bool $has_default_value): void
    {
        $this->setPhanFlags(
            Flags::bitVectorWithState(
                $this->getPhanFlags(),
                Flags::HAS_DEFAULT_VALUE,
                $has_default_value
            )
        );
    }

    /**
     * Is this property declared with the PHP 8.1+ `readonly` modifier?
     */
    public function isReadOnlyReal(): bool
    {
        return ($this->getFlags() & ast\flags\MODIFIER_READONLY) !== 0;
    }

    /**
     * Record whether this property is read-only.
     * TODO: Warn about combining IS_READ_ONLY and IS_WRITE_ONLY
     */
    public function setIsReadOnly(bool $is_read_only): void
    {
        $this->setPhanFlags(
            Flags::bitVectorWithState(
                $this->getPhanFlags(),
                Flags::IS_READ_ONLY,
                $is_read_only
            )
        );
    }

    /**
     * Is this property declared in a way hinting that it should only be written to?
     * (E.g. magic properties declared as (at)property-write, regular properties with (at)phan-write-only)
     */
    public function isWriteOnly(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_WRITE_ONLY);
    }

    public function setIsDynamicProperty(bool $is_dynamic): void
    {
        $this->setPhanFlags(
            Flags::bitVectorWithState(
                $this->getPhanFlags(),
                Flags::IS_DYNAMIC_PROPERTY,
                $is_dynamic
            )
        );
    }

    public function inheritStaticUnionType(FullyQualifiedClassName $old, FullyQualifiedClassName $new): void
    {
        $union_type = $this->getUnionType();
        foreach ($union_type->getTypeSet() as $type) {
            // TODO: Replace $old in intersection types as well?
            if (!$type->isObjectWithKnownFQSEN()) {
                continue;
            }
            // $type is the name of a class - replace it with $new and preserve nullability.
            if (FullyQualifiedClassName::fromType($type) === $old) {
                $union_type = $union_type
                    ->withoutType($type)
                    ->withType($new->asType()->withIsNullable($type->isNullable()));
            }
        }
        $this->setUnionType($union_type);
    }

    /**
     * @return UnionType|null
     * Get the UnionType from a future union type defined
     * on this object or null if there is no future
     * union type.
     * @override
     */
    public function getFutureUnionType(): ?UnionType
    {
        $future_union_type = $this->future_union_type;
        if ($future_union_type === null) {
            return null;
        }

        // null out the future_union_type before
        // we compute it to avoid unbounded
        // recursion
        $this->future_union_type = null;

        try {
            $union_type = $future_union_type->get();
            if (!$this->real_union_type->isEmpty()
                && !$union_type->canCastToUnionType($this->real_union_type, $future_union_type->getCodeBase())) {
                    Issue::maybeEmit(
                        $future_union_type->getCodeBase(),
                        $future_union_type->getContext(),
                        Issue::TypeMismatchPropertyDefaultReal,
                        $future_union_type->getContext()->getLineNumberStart(),
                        $this->real_union_type,
                        $this->name,
                        ASTReverter::toShortString($future_union_type->getNode()),
                        $union_type->asNonLiteralType()  // Make issue messages less verbose for property declarations. Same as ParseVisitor::addProperty
                    );
            }
        } catch (IssueException) {
            $union_type = UnionType::empty();
        }

        // Don't set 'null' as the type if that's the default
        // given that its the default.
        if ($union_type->isType(NullType::instance(false))) {
            $union_type = UnionType::empty();
        } else {
            $union_type = $union_type->eraseRealTypeSetRecursively();
            if ($this->real_union_type->isEmpty()
                && !$this->isPrivate()
                && $this->getPHPDocUnionType()->isEmpty()
                && $union_type->hasTypeMatchingCallback(static function (Type $type): bool {
                    return $type instanceof ArrayShapeType && !$type->isEmptyArrayShape();
                })
                && (!$this->isStatic()
                    || $future_union_type->getCodeBase()->hasStaticPropertyWrite($this->getRealDefiningFQSEN()->getFullyQualifiedClassName(), $this->name))) {
                // A non-private property with no declared type and no (at)var can be assigned any array
                // by code that Phan does not see (e.g. other packages or subclasses), so the keys of its default value
                // are not the only keys it can have.
                // Treat it like `public array $prop = [...]`, which keeps the types of the known fields
                // without reporting reads of other fields as invalid offsets (or inferring null for them).
                // (Phan sees the writes to private properties, and dim assignments such as `$this->prop['key'] = ...` add to their types)
                // A static property keeps the keys of its default unless the parse phase saw a write to it
                // through its class, a subclass, a parent class or trait, or a class that could not be determined.
                // The class is the one that declares the property: for a property declared in a trait, the trait,
                // so that every copy decides the same (a write through the trait or any class using it counts for all of them).
                $union_type = $union_type->withType(ArrayType::instance(false));
            }
        }

        return $union_type->withRealTypeSet($this->real_union_type->getTypeSet());
    }

    public function getRealUnionType(): UnionType
    {
        return $this->real_union_type;
    }

    public function setPHPDocUnionType(UnionType $type): void
    {
        $this->phpdoc_union_type = $type;
    }

    public function getPHPDocUnionType(): UnionType
    {
        return $this->phpdoc_union_type ?? UnionType::empty();
    }

    /**
     * Inherited properties are clones of the declaring class's property (see Clazz::addProperty()).
     * Only the declaring property should repeat the pending default type check.
     */
    public function __clone()
    {
        parent::__clone();
        $this->pending_default_type_check = null;
    }

    /**
     * Record a TypeMismatchPropertyDefault check that failed during the parse phase, to be repeated during class analysis.
     */
    public function setPendingDefaultTypeCheck(UnionType $phpdoc_type, UnionType $default_type, string $default_representation, int $lineno): void
    {
        $this->pending_default_type_check = [$phpdoc_type, $default_type, $default_representation, $lineno];
    }

    /**
     * Returns the check recorded by setPendingDefaultTypeCheck(), if any.
     * This is not cleared, because daemon mode and the language server analyze classes repeatedly without re-parsing them.
     * @return ?array{0:UnionType,1:UnionType,2:string,3:int}
     */
    public function getPendingDefaultTypeCheck(): ?array
    {
        return $this->pending_default_type_check;
    }

    /**
     * Record the union type of the default value (for declared properties)
     */
    public function setDefaultType(UnionType $type): void
    {
        $this->default_type = $type;
    }

    /**
     * Return the recorded union type of the default value (for declared properties).
     * This is null if there is no declared type.
     * (TODO: Consider ways to represent an "undefined" state for typed properties)
     */
    public function getDefaultType(): ?UnionType
    {
        return $this->default_type;
    }

    /**
     * Set the 'get' hook for this property (PHP 8.4+)
     */
    public function setGetHook(?PropertyHook $hook): void
    {
        $this->get_hook = $hook;
    }

    /**
     * Get the 'get' hook for this property (PHP 8.4+)
     */
    public function getGetHook(): ?PropertyHook
    {
        return $this->get_hook;
    }

    /**
     * Set the 'set' hook for this property (PHP 8.4+)
     */
    public function setSetHook(?PropertyHook $hook): void
    {
        $this->set_hook = $hook;
    }

    /**
     * Get the 'set' hook for this property (PHP 8.4+)
     */
    public function getSetHook(): ?PropertyHook
    {
        return $this->set_hook;
    }

    /**
     * Check if this property has a 'get' hook
     */
    public function hasGetHook(): bool
    {
        return $this->get_hook !== null;
    }

    /**
     * Check if this property has a 'set' hook
     */
    public function hasSetHook(): bool
    {
        return $this->set_hook !== null;
    }

    /**
     * Check if this property has any hooks
     */
    public function hasHooks(): bool
    {
        return $this->get_hook !== null || $this->set_hook !== null;
    }

    /**
     * @var bool whether this is a hooked property without backing storage: no hook reads or writes `$this->name`
     */
    private $is_virtual = false;

    /**
     * Records whether this hooked property has no backing storage
     */
    public function setIsVirtual(bool $is_virtual): void
    {
        $this->is_virtual = $is_virtual;
    }

    /**
     * Check if this is a virtual property: it has hooks, and none of them uses the backing storage (`$this->name`).
     * Virtual properties cannot have a default value.
     */
    public function isVirtual(): bool
    {
        return $this->is_virtual && $this->hasHooks();
    }

    /**
     * Clone this, substituting the given types for template types in our type.
     * @param array<string,UnionType> $template_type_map
     * A map from template type identifier to a concrete type
     */
    public function cloneWithTemplateParameterTypeMap(array $template_type_map): self
    {
        // Early exit: if no template types to substitute, just clone
        if (!$template_type_map) {
            return clone($this);
        }

        // Check if this property actually has any template types that need substitution
        $has_template_types = false;
        if (!$this->hasUnresolvedFutureUnionType() &&
            $this->getUnionType()->hasTemplateTypeRecursive()) {
            $has_template_types = true;
        }
        if (!$has_template_types && $this->getPHPDocUnionType()->hasTemplateTypeRecursive()) {
            $has_template_types = true;
        }

        // If no template types found, just clone
        if (!$has_template_types) {
            return clone($this);
        }

        $property = clone($this);

        if (!$property->hasUnresolvedFutureUnionType() &&
            $property->getUnionType()->hasTemplateTypeRecursive()) {
            $property->setUnionType(
                $property->getUnionType()->withTemplateParameterTypeMap($template_type_map)
            );
        }

        // Map the property's PHPDoc type as well
        // (the final union type may not have been computed yet)
        if ($property->getPHPDocUnionType()->hasTemplateTypeRecursive()) {
            $property->setPHPDocUnionType(
                $property->getPHPDocUnionType()->withTemplateParameterTypeMap($template_type_map)
            );
        }

        return $property;
    }

    /**
     * True if this is a property publicly settable
     */
    public function isPublicSet(): bool
    {
        return $this->getFlagsHasState(\ast\flags\MODIFIER_PUBLIC_SET);
    }

    /**
     * True if this is a property protected settable
     */
    public function isProtectedSet(): bool
    {
        return $this->getFlagsHasState(\ast\flags\MODIFIER_PROTECTED_SET);
    }

    /**
     * True if this is a property privately settable
     */
    public function isPrivateSet(): bool
    {
        return $this->getFlagsHasState(\ast\flags\MODIFIER_PRIVATE_SET);
    }

    /**
     * @param CodeBase $code_base used for access checks to protected properties
     * @param ?FullyQualifiedClassName $accessing_class_fqsen the class FQSEN of the current scope.
     *                                    null if in the global scope.
     * @param bool $forRead context for accessibility
     * @return bool true if this can be accessed from the scope of $accessing_class_fqsen
     */
    public function isAccessibleFromClass(
        CodeBase $code_base,
        ?FullyQualifiedClassName $accessing_class_fqsen,
        bool $forRead = true
    ): bool {
        // Asymmetric visibility
        if (!$forRead && ($this->isPrivateSet() || $this->isProtectedSet())) {
            if (!$accessing_class_fqsen) {
                // private(set) and protected(set) can not be accessed from outside class scope
                return false;
            }

            if ($this->isAccessedFromSameClass($accessing_class_fqsen)) {
                return true;
            }

            if ($this->isPrivateSet()) {
                return $this->isPrivatelyAccessibleByClass($code_base, $accessing_class_fqsen);
            }

            if ($this->isProtectedSet()) {
                return $this->checkCanAccessProtectedElement($code_base, $accessing_class_fqsen);
            }
        }

        return parent::isAccessibleFromClass($code_base, $accessing_class_fqsen, $forRead);
    }
}
