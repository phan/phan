<?php

declare(strict_types=1);

namespace Phan\Language\Element;

// Note: This file uses both class Phan\Language\Element\Flags and namespace ast\flags
use ast;
use ast\Node;
use Phan\Analysis\Analyzable;
use Phan\Analysis\CloneReplaySnapshot;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\CodeBase\InheritedMethodLink;
use Phan\Config;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\ElementContext;
use Phan\Language\FileRef;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\Scope\ClassScope;
use Phan\Language\Scope\FunctionLikeScope;
use Phan\Language\Scope\GlobalScope;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;
use Phan\Library\Set;
use Phan\Memoize;

/**
 * Phan's representation of a class's method.
 *
 * @phan-file-suppress PhanPartialTypeMismatchArgument
 * @method FullyQualifiedMethodName getDefiningFQSEN()
 * @property FullyQualifiedMethodName $fqsen
 */
class Method extends ClassElement implements FunctionInterface
{
    use Analyzable;
    use Memoize;
    use FunctionTrait;
    use ClosedScopeElement;

    /**
     * @internal used to guard a PHP 8.5-dev workaround when setting real parameter lists.
     */
    private static bool $handling_real_parameter_list = false;

    /**
     * @var ?FullyQualifiedMethodName If this was originally defined in a trait, this is the trait's defining fqsen.
     * This is tracked separately from getDefiningFQSEN() in order to not break access checks on protected/private methods.
     * Used for dead code detection.
     */
    private $real_defining_fqsen;

    /**
     * @var ?Method The defining method, if this method was inherited.
     *              This is only set if this is needed to recursively infer method types - do not use this.
     *
     *              This may become out of date in language server mode.
     */
    private $defining_method_for_type_fetching;

    /**
     * @var Set<FullyQualifiedMethodName> FQSENs of methods potentially overriding this one.
     * (This Set is shared with clones, so adding to it does not change the state version.)
     */
    private $method_overrides;

    /**
     * @var ?array<int,Method> cache of overridden methods (abstract before concrete)
     * (Filling it does not change the state version: clones reset it.)
     */
    private $overridden_methods_cache = null;

    /**
     * @var ?Method the method that Clazz::addMethod() cloned to create this inherited method, if it was created that way.
     *              Used by Analysis\CloneReplay during the method analysis phase - do not use this.
     */
    private $clone_source = null;

    /**
     * @var int the rank of this method in the order in which methods were added to the code base
     * (set by CodeBase::addMethod(), 0 if it was not added). Clones keep it until they are added themselves.
     * A later change that creates inherited method copies lazily uses it to process those copies in the order
     * in which they would have been added.
     */
    private $eager_ordinal = 0;

    // The keys of $this->rare_state (see FunctionTrait) that only a Method has:
    // - return_type_link_template_parameter_type_map (default []): the types of the template types of the class of
    //   $defining_method_for_type_fetching in the class of this inherited method (`(at)extends Base<string>`). The return type
    //   of that method is only known after its declaration was analyzed (e.g. `{(at)inheritDoc}` from an interface), after this copy was created.
    // - self_class_fqsen (default null): the class that `self` is in the signature of this method, if it is a method of a trait that a class uses
    // - inherited_throws_union_type (default null): see setInheritedThrowsUnionType()
    // - is_template_specialized (default false): whether this is a clone whose parameter or return types were specialized by template
    //   substitution (cloneWithTemplateParameterTypeMap()), e.g. the copy of `Base<T>::run(T $x)` in a class extending `Base<callable>`.
    //   Kept by further clones of such a clone.
    // - has_static_keyword_without_return_type (default false): whether this is a magic method declared as `(at)method static name(...)`
    //   without a return type that was added as an instance method returning `static` (the reading of phpDocumentor).
    //   A class with a static `__callStatic` changes its copy into a static method with an unknown return type
    //   (see Clazz::resolveMagicMethodsWithStaticKeywordWithoutReturnType()). Kept by clones.
    // - is_static_for_call_static (default false): whether this is a magic method declared as `(at)method static name(...)` without
    //   a return type that was changed into a static method because the class has a static `__callStatic`.
    //   (Either reading of the annotation is possible, so a method overriding it may be static or not). Kept by clones.
    // - static_property_set_types (default []): by class, the static properties assigned within this method and the union types assigned
    // - static_property_set_unknown_types (default []): the static properties that this method assigns a value of an unknown type to,
    //   by class and by property name. No union type is recorded for those assignments.
    // - param_out_type_map_of_receiver (default null): for a clone made by resolveTemplateType() for the object of a call,
    //   the (at)param-out types before the template types of the class were substituted
    // - template_specialization_map (default []): the types of the template types of the class that cloneWithTemplateParameterTypeMap()
    //   substituted in this clone (for the bounds of the template types of the method that refer to them: `(at)template T of TElement`)

    /**
     * @var ?\WeakMap<Method,array<int,true>> for the methods that have them, the offsets of the parameters
     * (and -1 for the return type) whose phpdoc types ParameterTypesAnalyzer::inheritPHPDoc() set on the method,
     * or that a copy of an inherited method took from the method it was cloned from (inheritPHPDocTypesFromCloneSource()).
     * Those were set in the method phase, after the copies of the method in the descendant classes were cloned.
     * (Not a property: few methods have them, and every method and copy would be larger. Clones have none:
     * they were created with those types.)
     */
    private static $inherited_phpdoc_type_offsets = null;

    /**
     * @var ?\WeakMap<Method,array<string,true>> for the methods that inherited phpdoc types (see $inherited_phpdoc_type_offsets)
     * from a method that declares template types of its own (`(at)template T` on the method of the interface), the names of those
     * template types: they are not the template types of the class in the inherited types, even with the same name.
     */
    private static $inherited_method_template_names = null;

    /**
     * The phan flags that the declaration analysis replayed by Analysis\CloneReplay does not read
     * (IS_OVERRIDE and IS_OVERRIDDEN_BY_ANOTHER are set for each clone, HAS_TEMPLATE_TYPE is overwritten)
     */
    private const CLONE_REPLAY_IGNORED_PHAN_FLAGS = Flags::IS_OVERRIDE | Flags::IS_OVERRIDDEN_BY_ANOTHER | Flags::HAS_TEMPLATE_TYPE;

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
     *
     * @param FullyQualifiedMethodName $fqsen
     * A fully qualified name for the element
     *
     * @param ?list<Parameter> $parameter_list
     * A list of parameters to set on this method
     */
    public function __construct(
        Context $context,
        string $name,
        UnionType $type,
        int $flags,
        FullyQualifiedMethodName $fqsen,
        $parameter_list
    ) {
        $internal_scope = new FunctionLikeScope(
            $context->getScope(),
            $fqsen
        );
        $context = $context->withScope($internal_scope);
        parent::__construct(
            $context,
            FullyQualifiedMethodName::canonicalName($name),
            $type,
            $flags,
            $fqsen
        );

        // Presume that this is the original definition
        // of this method, and let it be overwritten
        // if it isn't.
        $this->setDefiningFQSEN($fqsen);
        $this->real_defining_fqsen = $fqsen;

        // Record the FQSEN of this method (With the current Clazz),
        // to prevent recursing from a method into itself in non-quick mode.
        $this->setInternalScope($internal_scope);

        if ($parameter_list !== null) {
            $this->setParameterList($parameter_list);
        }
        $this->checkForTemplateTypes();

        $this->method_overrides = new Set();
    }

    public function __clone()
    {
        // (Not setInternalScope(): a clone starts with the state version of the method it was cloned from.)
        $this->internal_scope = clone($this->internal_scope);
        $this->overridden_methods_cache = null;
        // Only Clazz::addMethod() records the method that a clone was created from
        $this->clone_source = null;
    }

    /**
     * Sets the template types of a magic method (`(at)method T pick<T>(T $value)`)
     * @param list<TemplateType> $template_type_list
     */
    public function setMagicMethodTemplateTypeList(array $template_type_list): void
    {
        $this->bumpStateVersion();
        $this->rare_state['magic_method_template_type_list'] = $template_type_list;
    }

    /**
     * Infers the template types of a magic method (`(at)method T pick<T>(T $value)`) from the arguments of a call.
     * (The setters that this calls increment the state version)
     */
    public function inferMagicMethodTemplateTypesAtCalls(CodeBase $code_base, Context $context): void
    {
        $template_type_list = $this->rare_state['magic_method_template_type_list'] ?? [];
        if ($template_type_list) {
            $this->addClosureForDependentTemplateType($code_base, $context, $template_type_list);
        }
    }

    /**
     * Sets hasTemplateType to true if it finds any template types in the parameters or methods,
     * or false otherwise. This should be always called after modifying the return or param types.
     */
    public function checkForTemplateTypes(): void
    {
        if ($this->getUnionType()->hasTemplateTypeRecursive()) {
            $this->recordHasTemplateType(true);
            return;
        }
        foreach ($this->parameter_list as $parameter) {
            if ($parameter->getUnionType()->hasTemplateTypeRecursive()) {
                $this->recordHasTemplateType(true);
                return;
            }
        }
        if ($this->comment) {
            foreach ($this->comment->getParameterList() as $parameter) {
                if ($parameter->getUnionType()->hasTemplateTypeRecursive()) {
                    $this->recordHasTemplateType(true);
                    return;
                }
            }
            foreach ($this->comment->getParameterMap() as $parameter) {
                if ($parameter->getUnionType()->hasTemplateTypeRecursive()) {
                    $this->recordHasTemplateType(true);
                    return;
                }
            }
            // Also check if the PHPDoc return type has template types
            // This is important for stub methods where the signature returns mixed
            // but the PHPDoc has template types like @return TValue
            if ($this->comment->hasReturnUnionType() &&
                $this->comment->getReturnType()->hasTemplateTypeRecursive()) {
                $this->recordHasTemplateType(true);
                return;
            }
        }
        if ($this->conditional_return_type?->hasTemplateTypeRecursive()) {
            $this->recordHasTemplateType(true);
            return;
        }
        $this->recordHasTemplateType(false);
    }

    /**
     * @return bool
     * True if this is a magic phpdoc method (declared via (at)method on class declaration phpdoc)
     */
    public function isFromPHPDoc(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_FROM_PHPDOC);
    }

    /**
     * Returns true if this is a magic method declared as `(at)method static name(...)` without a return type,
     * that is still an instance method returning `static`.
     * @internal
     */
    public function hasStaticKeywordWithoutReturnType(): bool
    {
        return $this->rare_state['has_static_keyword_without_return_type'] ?? false;
    }

    /**
     * Sets whether this is a magic method declared as `(at)method static name(...)` without a return type,
     * that is still an instance method returning `static`.
     * @internal
     */
    public function setHasStaticKeywordWithoutReturnType(bool $value): void
    {
        $this->bumpStateVersion();
        if ($value) {
            $this->rare_state['has_static_keyword_without_return_type'] = true;
        } else {
            unset($this->rare_state['has_static_keyword_without_return_type']);
        }
    }

    /**
     * Returns true if this is a magic method declared as `(at)method static name(...)` without a return type
     * that was changed into a static method because the class has a static `__callStatic`.
     * @internal
     */
    public function isStaticForCallStatic(): bool
    {
        return $this->rare_state['is_static_for_call_static'] ?? false;
    }

    /**
     * Records that this magic method declared as `(at)method static name(...)` without a return type
     * was changed into a static method because the class has a static `__callStatic`.
     * @internal
     */
    public function markAsStaticForCallStatic(): void
    {
        $this->bumpStateVersion();
        $this->rare_state['is_static_for_call_static'] = true;
    }

    /**
     * Sets whether this is a magic phpdoc method (declared via (at)method on class declaration phpdoc)
     * @param bool $from_phpdoc - True if this is a magic phpdoc method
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
     * @return bool whether a class that inherits this static method can give the template types of the class their types
     * (`(at)implements Setting<bool>`, `(at)use Getter<bool>`, `(at)extends Base<bool>`):
     * the method is declared in an interface, a trait or an abstract class.
     * A static method of such a class can use the template types of the class.
     */
    public function isStaticMethodOfClassThatIsInherited(CodeBase $code_base): bool
    {
        if (!$this->isStatic()) {
            return false;
        }
        // (The class that declares the method, also for the copy of the method that a class inherits or gets from a trait:
        // the template types of such a copy can be the ones of a class in between, or the ones of `@throws`, which are not replaced.)
        $class_fqsen = $this->getRealDefiningFQSEN()->getFullyQualifiedClassName();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return false;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        return $class->isInterface() || $class->isTrait() || $class->isAbstract();
    }

    /**
     * Returns true if this element is overridden by at least one other element
     */
    public function isOverriddenByAnother(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_OVERRIDDEN_BY_ANOTHER);
    }

    /**
     * Returns a (possibly incomplete) list of methods overriding this one.
     * @return list<Method>
     * @suppress PhanUnreferencedPublicMethod May be called by plugins (#4502)
     */
    public function getPossibleOverrides(CodeBase $code_base): array
    {
        $ret = [];
        foreach ($this->method_overrides as $fqsen) {
            // Consistency checks, mostly for language server mode.
            /** @var FullyQualifiedMethodName $fqsen */
            if (!$code_base->hasMethodWithFQSEN($fqsen)) {
                continue;
            }
            $method = $code_base->getMethodByFQSEN($fqsen);
            if ($method->getDefiningFQSEN() !== $fqsen) {
                continue;
            }
            $subclassExpanded = $method->getClassFQSEN()->asType()->asExpandedTypes($code_base);
            $thisClassType = $this->getClassFQSEN()->asType();
            if ($subclassExpanded->hasType($thisClassType)) {
                $ret[] = $method;
            }
        }
        return $ret;
    }

    /**
     * Sets whether this method is overridden by another method
     *
     * @param bool $is_overridden_by_another
     * True if this method is overridden by another method
     * @param FullyQualifiedMethodName|null $fqsen
     * FQSEN of the overriding method, if available and $is_overridden_by_another is true.
     */
    public function setIsOverriddenByAnother(bool $is_overridden_by_another, ?FullyQualifiedMethodName $fqsen = null): void
    {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::IS_OVERRIDDEN_BY_ANOTHER,
            $is_overridden_by_another
        ));
        if ($is_overridden_by_another && $fqsen) {
            $this->method_overrides->offsetSet($fqsen);
        }
    }

    /**
     * @return bool
     * True if this is an abstract method
     */
    public function isAbstract(): bool
    {
        return $this->getFlagsHasState(ast\flags\MODIFIER_ABSTRACT);
    }

    /**
     * @return bool
     * True if this is a final method
     */
    public function isFinal(): bool
    {
        return $this->getFlagsHasState(ast\flags\MODIFIER_FINAL);
    }

    /**
     * @return bool
     * True if this should be analyzed as if it is a final method
     */
    public function isEffectivelyFinal(): bool
    {
        if ($this->isFinal()) {
            return true;
        }
        return Config::getValue('assume_no_external_class_overrides')
            && !$this->isOverriddenByAnother()
            && !$this->isAbstract();
    }

    /**
     * @return bool
     * True if this method returns a reference
     */
    public function returnsRef(): bool
    {
        return $this->getFlagsHasState(ast\flags\FUNC_RETURNS_REF);
    }

    /**
     * Returns true if this is a magic method
     * (Names are all normalized in FullyQualifiedMethodName::make())
     */
    public function isMagic(): bool
    {
        return \array_key_exists($this->name, FullyQualifiedMethodName::MAGIC_METHOD_NAME_SET);
    }

    /**
     * Returns the return union type of this magic method, if known.
     */
    public function getUnionTypeOfMagicIfKnown(): ?UnionType
    {
        $type_string = FullyQualifiedMethodName::MAGIC_METHOD_TYPE_MAP[$this->name] ?? null;
        return $type_string ? UnionType::fromFullyQualifiedPHPDocString($type_string) : null;
    }

    /**
     * Returns true if this is a magic method which should have return type of void
     * (Names are all normalized in FullyQualifiedMethodName::make())
     */
    public function isMagicAndVoid(): bool
    {
        return \array_key_exists($this->name, FullyQualifiedMethodName::MAGIC_VOID_METHOD_NAME_SET);
    }

    /**
     * Returns true if this is the `__construct` method
     * (Does not return true for php4 constructors)
     */
    public function isNewConstructor(): bool
    {
        // NOTE: This is normalized to lowercase by canonicalName
        return $this->name === '__construct';
    }

    /**
     * Returns true if this is a placeholder for the `__construct` method that was never declared
     */
    public function isFakeConstructor(): bool
    {
        return ($this->getPhanFlags() & Flags::IS_FAKE_CONSTRUCTOR) !== 0;
    }

    /**
     * Returns true if this is the magic `__call` method
     */
    public function isMagicCall(): bool
    {
        // NOTE: This is normalized to lowercase by canonicalName
        return $this->name === '__call';
    }

    /**
     * Returns true if this is the magic `__callStatic` method
     */
    public function isMagicCallStatic(): bool
    {
        // NOTE: This is normalized to lowercase by canonicalName
        return $this->name === '__callStatic';
    }

    /**
     * @return Method
     * A default constructor for the given class
     */
    public static function defaultConstructorForClass(Clazz $clazz): Method {
        $method_fqsen = FullyQualifiedMethodName::make(
            $clazz->getFQSEN(),
            '__construct'
        );

        $method = new Method(
            $clazz->getContext(),
            '__construct',
            $clazz->getUnionType(),
            0,
            $method_fqsen,
            null
        );

        $method->setPhanFlags($method->getPhanFlags() | Flags::IS_FAKE_CONSTRUCTOR);

        return $method;
    }

    /**
     * Convert this method to a method from phpdoc.
     * Used when importing methods with mixins.
     *
     * Precondition: This is not a magic method
     */
    public function asPHPDocMethod(Clazz $class): Method
    {
        $method = clone($this);
        $method->setFlags($method->getFlags() & (
            ast\flags\MODIFIER_PUBLIC |
            ast\flags\MODIFIER_PROTECTED |
            ast\flags\MODIFIER_PRIVATE |
            ast\flags\MODIFIER_STATIC
        ));  // clear MODIFIER_ABSTRACT and other flags
        $method->setPhanFlags(
            ($method->getPhanFlags() | Flags::IS_FROM_PHPDOC) & ~(Flags::IS_OVERRIDDEN_BY_ANOTHER | Flags::IS_OVERRIDE)
        );

        // TODO: Handle template. Possibly support @mixin Foo<stdClass, bool> and resolve methods.
        // $method->setPhanFlags(Flags::IS_FROM_PHPDOC);
        $method->clearNode();
        // Set the new FQSEN but keep the defining FQSEN
        $method->setFQSEN(FullyQualifiedMethodName::make($class->getFQSEN(), $method->getName()));
        return $method;
    }

    /**
     * @param Clazz $clazz - The class to treat as the defining class of the alias. (i.e. the inheriting class)
     * @param string $alias_method_name - The alias method name.
     * @param int $new_visibility_flags (0 if unchanged)
     * @return Method
     *
     * An alias from a trait use, which is treated as though it was defined in $clazz
     * E.g. if you import a trait's method as private/protected, it becomes private/protected **to the class which used the trait**
     *
     * The resulting alias doesn't inherit the Node of the method body, so aliases won't have a redundant analysis step.
     */
    public function createUseAlias(
        Clazz $clazz,
        string $alias_method_name,
        int $new_visibility_flags
    ): Method {

        $method_fqsen = FullyQualifiedMethodName::make(
            $clazz->getFQSEN(),
            $alias_method_name
        );

        $method = new Method(
            $this->getContext(),
            $alias_method_name,
            $this->getUnionTypeWithUnmodifiedStatic(),
            $this->getFlags(),
            $method_fqsen,
            $this->getParameterList()
        );
        $method->setPhanFlags($this->getPhanFlags() & ~(Flags::IS_OVERRIDE | Flags::IS_OVERRIDDEN_BY_ANOTHER));
        // A trait method specialized with `@use T<...>` keeps its parameters of its own when adapted into the using class.
        foreach (['is_template_specialized', 'template_specialization_map', 'has_static_keyword_without_return_type', 'is_static_for_call_static'] as $key) {
            if (isset($this->rare_state[$key])) {
                $method->rare_state[$key] = $this->rare_state[$key];
            }
        }
        switch ($new_visibility_flags) {
            case ast\flags\MODIFIER_PUBLIC:
            case ast\flags\MODIFIER_PROTECTED:
            case ast\flags\MODIFIER_PRIVATE:
                // Replace the visibility with the new visibility.
                $method->setFlags(Flags::bitVectorWithState(
                    Flags::bitVectorWithState(
                        $method->getFlags(),
                        ast\flags\MODIFIER_PUBLIC | ast\flags\MODIFIER_PROTECTED | ast\flags\MODIFIER_PRIVATE,
                        false
                    ),
                    $new_visibility_flags,
                    true
                ));
                break;
            default:
                break;
        }

        $defining_fqsen = $this->getDefiningFQSEN();
        if ($method->isPublic()) {
            $method->setDefiningFQSEN($defining_fqsen);
        }
        $method->rare_state['self_class_fqsen'] = $clazz->getFQSEN();
        // The original declaration, also for a trait used through another trait: for a protected or private method,
        // $defining_fqsen is the trait the method is imported from. Dead code detection merges the references
        // to the copies into the original declaration, and must not depend on the order of the class declarations.
        $method->real_defining_fqsen = $this->getRealDefiningFQSEN();

        $method->setRealParameterList($this->getRealParameterList());
        $method->setRealReturnType($this->getRealReturnType());
        $method->setNumberOfRequiredParameters($this->getNumberOfRequiredParameters());
        $method->setNumberOfOptionalParameters($this->getNumberOfOptionalParameters());
        // Copy the comment so that features such as templates will work
        $method->comment = $this->comment;
        $method->conditional_return_type = $this->conditional_return_type;
        // (The class using the trait infers them at calls, see Clazz::addTemplateTypeClosuresOfMagicMethods())
        if (isset($this->rare_state['magic_method_template_type_list'])) {
            $method->rare_state['magic_method_template_type_list'] = $this->rare_state['magic_method_template_type_list'];
        }

        return $method;
    }

    /**
     * These magic **instance** methods don't inherit pureness from the class in question
     */
    private const NON_PURE_METHOD_NAME_SET = [
        '__clone'       => true,
        '__construct'   => true,
        '__destruct'    => true,
        '__set'         => true,  // This could exist in a pure class to throw exceptions or do nothing
        '__unserialize' => true,
        '__unset'       => true,  // This could exist in a pure class to throw exceptions or do nothing
        '__wakeup'      => true,
    ];

    /**
     * @param Context $context
     * The context in which the node appears
     *
     * @param CodeBase $code_base
     *
     * @param Node $node
     * An AST node representing a method
     *
     * @param ?Clazz $class @phan-mandatory-param
     * This will be mandatory in a future Phan release.
     *
     * @return Method
     * A Method representing the AST node in the
     * given context
     */
    public static function fromNode(
        Context $context,
        CodeBase $code_base,
        Node $node,
        FullyQualifiedMethodName $fqsen,
        ?Clazz $class = null
    ): Method {

        // Create the skeleton method object from what
        // we know so far
        $method = new Method(
            $context,
            (string)$node->children['name'],
            UnionType::empty(),
            $node->flags,
            $fqsen,
            null
        );
        $doc_comment = $node->children['docComment'] ?? '';
        $method->setDocComment($doc_comment);

        // Parse the comment above the method to get
        // extra meta information about the method.
        $comment = Comment::fromStringInContext(
            $doc_comment,
            $code_base,
            $context,
            $node->lineno,
            Comment::ON_METHOD
        );

        // Defer adding params to the local scope for user functions. (FunctionTrait::addParamsToScopeOfFunctionOrMethod)
        // See PostOrderAnalysisVisitor->analyzeCallToMethod
        $method->setComment($comment);

        // Record @internal, @deprecated, and @phan-pure
        $method->setPhanFlags($method->getPhanFlags() | $comment->getPhanFlagsForMethod());

        $element_context = new ElementContext($method);
        // @var list<Parameter>
        // The list of parameters specified on the
        // method
        $parameter_list = Parameter::listFromNode(
            $element_context,
            $code_base,
            $node->children['params']
        );
        $method->setParameterList($parameter_list);
        $method->setAttributeList(Attribute::fromNodeForAttributeList(
            $code_base,
            $element_context,
            $node->children['attributes'] ?? null
        ));

        // Add each parameter to the scope of the function
        // NOTE: it's important to clone this,
        // because we don't want any assignments to modify the original Parameter
        foreach ($parameter_list as $parameter) {
            $method->getInternalScope()->addVariable(
                $parameter->cloneAsNonVariadic()
            );
        }
        foreach ($comment->getTemplateTypeList() as $template_type) {
            if (!$method->isStatic() && $method->getInternalScope()->hasTemplateType($template_type->getName())) {
                Issue::maybeEmit(
                    $code_base,
                    $element_context,
                    Issue::TemplateTypeShadowsClass,
                    $element_context->getLineNumberStart(),
                    (string)$template_type
                );
            }
            $method->getInternalScope()->addTemplateType($template_type);
        }

        if (!$method->isPHPInternal()) {
            // If the method is Analyzable, set the node so that
            // we can come back to it whenever we like and
            // rescan it
            $method->setNode($node);
        }

        // Keep an copy of the original parameter list, to check for fatal errors later on.
        try {
            $method->setRealParameterList($parameter_list);
        } catch (\ArgumentCountError $e) {
            if (!str_contains($e->getMessage(), __METHOD__) || self::$handling_real_parameter_list) {
                throw $e;
            }
            self::$handling_real_parameter_list = true;
            try {
                $method->real_parameter_list = \array_map(static function (Parameter $param): Parameter {
                    return clone($param);
                }, $parameter_list);
                $required_count = self::computeNumberOfRequiredParametersForList($parameter_list);
                $method->number_of_required_real_parameters = $required_count;
                $method->number_of_optional_real_parameters = \count($parameter_list) - $required_count;
            } finally {
                self::$handling_real_parameter_list = false;
            }
        }

        $required_parameter_count = self::computeNumberOfRequiredParametersForList($parameter_list);
        $method->setNumberOfRequiredParameters($required_parameter_count);

        $method->setNumberOfOptionalParameters(\count($parameter_list) - $required_parameter_count);

        // Check to see if the comment or #[Deprecated] attribute (PHP 8.4+) specifies that the
        // method is deprecated
        $method->setIsDeprecated($comment->isDeprecated() || $method->hasDeprecatedAttribute());

        // Set whether or not the method is internal to
        // the namespace.
        $method->setIsNSInternal($comment->isNSInternal());

        // Set whether or not the comment or #[Override] attribute (PHP 8.3+) indicates
        // that the method is intended to override another method.
        $method->setIsOverrideIntended($comment->isOverrideIntended() || $method->hasOverrideAttribute());
        $method->setSuppressIssueSet($comment->getSuppressIssueSet());

        $class ??= $context->getClassInScope($code_base);

        if ($method->isMagicCall() || $method->isMagicCallStatic()) {
            $method->setNumberOfOptionalParameters(FunctionInterface::INFINITE_PARAMETERS);
            $method->setNumberOfRequiredParameters(0);
        }

        if ($class->isPure() && !$method->isStatic() &&
                !\array_key_exists(\strtolower($method->getName()), self::NON_PURE_METHOD_NAME_SET)) {
            $method->setIsPure();
        }
        if ($class->hasNoNamedArguments()) {
            $method->setHasNoNamedArguments();
        }

        $is_trait = $class->isTrait();
        // Add the syntax-level return type to the method's union type
        // if it exists
        $return_type = $node->children['returnType'];
        if ($return_type instanceof Node) {
            // TODO: Avoid resolving this, but only in traits
            $return_union_type = (new UnionTypeVisitor($code_base, $context))->fromTypeInSignature(
                $return_type
            );
            $method->setUnionType($method->getUnionType()->withUnionType($return_union_type)->withRealTypeSet($return_union_type->getTypeSet()));
            // TODO: Replace 'self' with the real class when not in a trait
        } else {
            $return_union_type = UnionType::empty();
        }
        // TODO: Deprecate the setRealReturnType API due to properly tracking real return type?
        $method->setRealReturnType($return_union_type);

        // If available, add in the doc-block annotated return type
        // for the method.
        if ($comment->hasReturnUnionType()) {
            $comment_return_union_type = $comment->getReturnType();
            if (!$is_trait) {
                $comment_return_union_type = $comment_return_union_type->withSelfResolvedInContext($context);
            }
            $signature_union_type = $method->getUnionType();

            $new_type = self::computeNewTypeForComment($code_base, $context, $signature_union_type, $comment_return_union_type);
            $method->setUnionType($new_type);
            $method->setPHPDocReturnType($comment_return_union_type);
        }
        $conditional_return_type = $comment->getConditionalReturnType();
        if ($conditional_return_type) {
            if (!$is_trait) {
                $conditional_return_type = $conditional_return_type->mapTypes(static function (UnionType $type) use ($context): UnionType {
                    return $type->withSelfResolvedInContext($context);
                });
            }
            $method->setConditionalReturnType($conditional_return_type);
            $method->warnAboutUndeclaredConditionalReturnParams($code_base, $element_context);
        }
        $element_context->freeElementReference();
        // Populate the original return type.
        $method->setOriginalReturnType();

        $method->checkForTemplateTypes();

        return $method;
    }

    private static function computeNewTypeForComment(CodeBase $code_base, Context $context, UnionType $signature_union_type, UnionType $comment_return_union_type): UnionType
    {
        $new_type = self::withoutTypesNotCastableToSignatureType($code_base, $context, $signature_union_type, $comment_return_union_type);

        if ($new_type !== $comment_return_union_type) {
            $new_type = $signature_union_type->withUnionType($new_type)->withRealTypeSet($signature_union_type->getRealTypeSet());
            if ($comment_return_union_type->hasRealTypeSet() && !$new_type->hasRealTypeSet()) {
                $new_type = $new_type->withRealTypeSet($comment_return_union_type->getRealTypeSet());
            }
            return $new_type;
        }
        if ($comment_return_union_type->hasRealTypeSet() && !$signature_union_type->hasRealTypeSet()) {
            return $comment_return_union_type;
        }
        return $comment_return_union_type->withRealTypeSet($signature_union_type->getRealTypeSet());
    }


    /**
     * Ensure that this clone will use the return type of the ancestor method
     */
    public function ensureClonesReturnType(Method $original_method): void
    {
        if (!$this->defining_method_for_type_fetching) {
            $link_target = $original_method->getReturnTypeLinkTargetForClone();
            if ($link_target) {
                $this->bumpStateVersion();
                $this->defining_method_for_type_fetching = $link_target;
            }
        }
    }

    /**
     * Records that the class of this inherited method gives the template types of the class it inherits it from
     * the types in $template_parameter_type_map (`(at)extends Base<string>`, `(at)implements I<string>`):
     * the return type of the method that this copy uses the return type of (ensureClonesReturnType()) is mapped with them.
     *
     * @param array<string,UnionType> $template_parameter_type_map
     */
    public function addReturnTypeLinkTemplateParameterTypeMap(array $template_parameter_type_map): void
    {
        if (!$template_parameter_type_map) {
            return;
        }
        $this->bumpStateVersion();
        $link_map = $this->rare_state['return_type_link_template_parameter_type_map'] ?? [];
        if ($link_map) {
            // The link was made in an ancestor: map the types that ancestor gave the template types of the linked method's class
            $map = [];
            foreach ($link_map as $name => $type) {
                $map[$name] = $type->withTemplateParameterTypeMap($template_parameter_type_map);
            }
            $this->rare_state['return_type_link_template_parameter_type_map'] = $map;
        } else {
            $this->rare_state['return_type_link_template_parameter_type_map'] = $template_parameter_type_map;
        }
    }

    /**
     * The return type of $this->defining_method_for_type_fetching, with the template types of its class mapped
     * to the types that the class of this copy gives them.
     */
    private function getLinkedUnionType(Method $defining_method): UnionType
    {
        $union_type = $defining_method->getUnionTypeWithStatic();
        $link_map = $this->rare_state['return_type_link_template_parameter_type_map'] ?? [];
        if ($link_map && $union_type->hasTemplateTypeRecursive()) {
            return $union_type->withTemplateParameterTypeMap($link_map);
        }
        return $union_type;
    }

    /**
     * Returns the method whose return type a clone of this method would use (what ensureClonesReturnType($this) would
     * record in a clone that has none yet), or null if a clone of this method would use its own return type.
     * This has no side effects.
     * @internal
     */
    public function getReturnTypeLinkTargetForClone(): ?Method
    {
        // Get the real ancestor of C::method() if C extends B and B extends A
        $original_method = $this->defining_method_for_type_fetching ?? $this;

        // Don't bother with methods that can't have types inferred recursively
        if ($original_method->isAbstract() || $original_method->isFromPHPDoc() || $original_method->isPHPInternal()) {
            return null;
        }

        if (!$original_method->getUnionType()->isEmpty() || !$original_method->getRealReturnType()->isEmpty()) {
            // This heuristic is used as little as possible.
            // It will only use this fallback of directly using the (possibly modified)
            // parent's type if the parent method declaration had no phpdoc return type and no real return type (and nothing was guessed such as `void`).
            return null;
        }
        return $original_method;
    }

    /**
     * Returns the method whose return type a clone of this method created now would use
     * (Clazz::addMethod() clones this method, which keeps its link, then calls ensureClonesReturnType()),
     * or null if such a clone would use its own return type. This has no side effects.
     * @internal
     */
    public function getReturnTypeLinkOfClone(): ?Method
    {
        return $this->defining_method_for_type_fetching ?: $this->getReturnTypeLinkTargetForClone();
    }

    /**
     * Records that Clazz::addMethod() created this inherited method by cloning $source.
     * @internal
     */
    public function setCloneSource(Method $source): void
    {
        // This does not change the state version: Clazz::addMethod() sets this on every copy, and clones reset it.
        $this->clone_source = $source;
    }

    /**
     * Sets the method whose return type this copy uses, as ensureClonesReturnType() would have when the copy was cloned
     * from the method that $link_target was computed for (getReturnTypeLinkOfClone()). Used for copies of inherited methods
     * created lazily (Analysis\LazyInheritedMethods), which take that decision when the copy would have been created.
     * @internal
     */
    public function setReturnTypeLinkForLazyCopy(?Method $link_target): void
    {
        if ($link_target && !$this->defining_method_for_type_fetching) {
            $this->bumpStateVersion();
            $this->defining_method_for_type_fetching = $link_target;
        }
    }

    /**
     * Records the rank of this method in the order in which methods were added to the code base.
     * This does not change the state version: CodeBase::addMethod() sets it on every method it adds.
     * @internal
     */
    public function setEagerOrdinal(int $eager_ordinal): void
    {
        $this->eager_ordinal = $eager_ordinal;
    }

    /**
     * Returns the rank of this method in the order in which methods were added to the code base
     * (CodeBase::nextEagerOrdinal()), or 0 if it was not added.
     * @internal
     */
    public function getEagerOrdinal(): int
    {
        return $this->eager_ordinal;
    }

    /**
     * Whether this is a clone whose parameter or return types were specialized by template substitution
     * (see cloneWithTemplateParameterTypeMap()), so that its parameters are not those of the method it was copied from.
     */
    public function isTemplateSpecialized(): bool
    {
        return $this->rare_state['is_template_specialized'] ?? false;
    }

    /**
     * @return ?Method the method that Clazz::addMethod() cloned to create this inherited method, if any
     * (used by Analysis\CloneReplay)
     */
    public function getCloneSource(): ?Method
    {
        return $this->clone_source;
    }

    /**
     * Records that ParameterTypesAnalyzer::inheritPHPDoc() set the phpdoc type of the parameter at $offset
     * (or of the return type, for -1) of this method.
     * @internal
     */
    public function recordInheritedPHPDocType(int $offset, ?Method $from = null): void
    {
        if ($from) {
            $names = self::getMethodTemplateNamesOf($from);
            if ($names) {
                $names_map = self::$inherited_method_template_names ??= new \WeakMap();
                $names_map[$this] = ($names_map[$this] ?? []) + $names;
            }
        }
        $map = self::$inherited_phpdoc_type_offsets ??= new \WeakMap();
        $offsets = $map[$this] ?? [];
        if (!isset($offsets[$offset])) {
            $this->bumpStateVersion();
            $offsets[$offset] = true;
            $map[$this] = $offsets;
        }
    }

    /**
     * @return array<string,true> the names of the template types of $method itself that may be in its phpdoc types:
     * those its doc comment declares, and those of the methods it inherited phpdoc types from
     */
    private static function getMethodTemplateNamesOf(Method $method): array
    {
        $names = self::$inherited_method_template_names[$method] ?? [];
        $comment = $method->comment;
        if ($comment) {
            foreach ($comment->getTemplateTypeList() as $template_type) {
                $names[$template_type->getName()] = true;
            }
        }
        return $names;
    }

    /**
     * @return ?array<int,true> the offsets of the parameters (and -1 for the return type) whose phpdoc types were inherited
     * after this method was created (see recordInheritedPHPDocType())
     * @internal
     */
    public function getInheritedPHPDocTypeOffsets(): ?array
    {
        return self::$inherited_phpdoc_type_offsets[$this] ?? null;
    }

    /**
     * This is a copy of an inherited method, cloned from $source, which inherited phpdoc types from the methods it overrides
     * after this copy was created (in the method phase, see ParameterTypesAnalyzer::inheritPHPDoc()).
     * Take those types, as if this copy had been cloned after that, unless they are less precise than the types it has.
     *
     * @param array<string,UnionType> $template_parameter_type_map the types that the class of this copy gives
     * the template types of the class of $source (`(at)extends Base<Album>`)
     * @param array<int,true> $offsets the offsets of the parameters (and -1 for the return type) to take
     * @param array<string,UnionType> $link_template_parameter_type_map for a copy that uses the return type of another method
     * (ensureClonesReturnType()), the types that the class of this copy gives the template types of the class of that method
     * @internal
     */
    public function inheritPHPDocTypesFromCloneSource(
        CodeBase $code_base,
        Method $source,
        array $template_parameter_type_map,
        array $offsets,
        array $link_template_parameter_type_map = []
    ): void {
        // A template type that the method declares itself (or the method it inherited the types from) is not
        // the template type of the class with that name
        $method_template_names = self::getMethodTemplateNamesOf($source);
        if ($method_template_names) {
            $template_parameter_type_map = \array_diff_key($template_parameter_type_map, $method_template_names);
            $link_template_parameter_type_map = \array_diff_key($link_template_parameter_type_map, $method_template_names);
        }
        // Phan infers the template types of a method from the arguments of a call only for those that its doc comment
        // declares, so an inherited type with such a template type is not taken: the copy keeps its type.
        $method_template_mixed_map = $method_template_names ? \array_fill_keys(\array_keys($method_template_names), \Phan\Language\Type\MixedType::instance(false)->asPHPDocUnionType()) : [];
        $has_method_template_type = static function (UnionType $type) use ($method_template_mixed_map): bool {
            return $method_template_mixed_map && $type->hasTemplateTypeRecursive() &&
                !$type->withTemplateParameterTypeMap($method_template_mixed_map)->isEqualTo($type);
        };
        $map = static function (UnionType $type) use ($template_parameter_type_map): UnionType {
            return $template_parameter_type_map && $type->hasTemplateTypeRecursive() ? $type->withTemplateParameterTypeMap($template_parameter_type_map) : $type;
        };
        $parameter_list = $this->parameter_list;
        $source_parameter_list = $source->parameter_list;
        $taken = [];
        foreach ($offsets as $offset => $_) {
            if ($offset < 0) {
                $link_target = $this->defining_method_for_type_fetching;
                if ($link_target !== null && ($link_target === $source || $link_target === $source->defining_method_for_type_fetching)) {
                    // This copy already uses the return type of the method that $source uses (ensureClonesReturnType()),
                    // which is the inherited type. The template types of the class of that method that the class of this copy
                    // does not give a type are their bounds (getLinkedUnionType() would make them `mixed`).
                    if ($link_template_parameter_type_map && $link_template_parameter_type_map !== ($this->rare_state['return_type_link_template_parameter_type_map'] ?? [])) {
                        $this->rare_state['return_type_link_template_parameter_type_map'] = $link_template_parameter_type_map;
                    }
                    // The conditional return type is not read through the link: copy the one that $source inherited
                    // (`(at)return ($flag is true ? Album : Song)` of the interface).
                    $conditional = $source->getConditionalReturnType();
                    if ($conditional && !$this->getConditionalReturnType()) {
                        // (It has the template types of the class of $source, not of the class of the link target:
                        // `Middle<U> extends Base<U>` has `U` where Base has `T`)
                        if ($template_parameter_type_map && $conditional->hasTemplateTypeRecursive()) {
                            $conditional = $conditional->mapTypes($map);
                        }
                        $this->setConditionalReturnType($conditional);
                    }
                    $taken[$offset] = true;
                    continue;
                }
                $current_type = parent::getUnionType();
                $new_type = $map($source->getUnionTypeWithStatic());
                if ($has_method_template_type($new_type)) {
                    continue;
                }
                if (!$current_type->isEmpty()) {
                    // Never less precise than the type this copy has (e.g. `mixed` for a template type without a bound)
                    if (!$new_type->isExclusivelyNarrowedFormOf($code_base, $current_type)) {
                        continue;
                    }
                    if ($current_type->hasRealTypeSet()) {
                        $new_type = $new_type->withRealTypeSet($current_type->getRealTypeSet());
                    }
                }
                $this->setUnionType($new_type);
                $conditional = $source->getConditionalReturnType();
                if ($conditional && $template_parameter_type_map && $conditional->hasTemplateTypeRecursive()) {
                    $conditional = $conditional->mapTypes($map);
                }
                $this->setConditionalReturnType($conditional);
            } else {
                $parameter = $parameter_list[$offset] ?? null;
                $source_parameter = $source_parameter_list[$offset] ?? null;
                if (!$parameter || !$source_parameter || $parameter->getName() !== $source_parameter->getName()) {
                    continue;
                }
                $current_type = $parameter->getNonVariadicUnionType();
                $source_type = $source_parameter->getNonVariadicUnionType();
                $new_type = $map($source_type);
                if ($has_method_template_type($new_type)) {
                    continue;
                }
                if (!$current_type->isEmpty()) {
                    if (!$new_type->isExclusivelyNarrowedFormOf($code_base, $current_type)) {
                        continue;
                    }
                    if ($current_type->containsNullable() && !$new_type->containsNullableOrMixed()) {
                        // The parameter accepts null (`?Model $m`, `Model $m = null`): `(at)param T $m` of the interface
                        // does not take that away, as for a parameter that is not inherited.
                        $new_type = $new_type->nullableClone();
                    }
                    if ($current_type->hasRealTypeSet()) {
                        $new_type = $new_type->withRealTypeSet($current_type->getRealTypeSet());
                    }
                }
                $parameter->setUnionType($new_type);
                if ($source_parameter->hasNullFromDefault()) {
                    $parameter->setHasNullFromDefault();
                }
                if (($source->rare_state['is_template_specialized'] ?? false) || !$new_type->isEqualTo($source_type)) {
                    // The parameters of this copy are no longer those of the method that declares it
                    // (e.g. `callable` for `T`: see CodeBase::isInheritedCopyWithSameSignature())
                    $this->rare_state['is_template_specialized'] = true;
                }
            }
            $taken[$offset] = true;
        }
        if ($taken) {
            if ($method_template_names) {
                $names_map = self::$inherited_method_template_names ??= new \WeakMap();
                $names_map[$this] = ($names_map[$this] ?? []) + $method_template_names;
            }
            $map = self::$inherited_phpdoc_type_offsets ??= new \WeakMap();
            $map[$this] = ($map[$this] ?? []) + $taken;
            $this->bumpStateVersion();
            $this->checkForTemplateTypes();
        }
    }

    /**
     * @return ?Method the method whose return type this inherited method uses (see ensureClonesReturnType()), if any
     * (for PHAN_DUMP_METHOD_STATE_DIGEST_EXTENDED=1)
     * @internal
     */
    public function getReturnTypeLink(): ?Method
    {
        return $this->defining_method_for_type_fetching;
    }

    /**
     * @return ?UnionType the (at)throws types that this method inherits (see setInheritedThrowsUnionType()), if set
     * (for PHAN_DUMP_METHOD_STATE_DIGEST_EXTENDED=1)
     * @internal
     */
    public function getInheritedThrowsUnionType(): ?UnionType
    {
        return $this->rare_state['inherited_throws_union_type'] ?? null;
    }

    /**
     * @return bool true if ensureScopeInitialized() was called (or replayed) for this method
     */
    public function isScopeInitialized(): bool
    {
        return $this->is_inner_scope_initialized;
    }

    /**
     * Returns everything that the declaration analysis of this method reads from it (Analysis\CloneReplay):
     * the parameters part of ensureScopeInitialized() and ParameterTypesAnalyzer::analyzeParameterTypesOfDeclaration().
     * Objects are compared by identity: they are either immutable (Comment, UnionType, FutureUnionType, ast\Node),
     * shared on purpose (Context), or not modified during the method analysis phase (the real parameters).
     * (The return type is only read by checkForTemplateTypes(), which CloneReplay handles separately.)
     *
     * @return list<mixed>
     */
    public function getCloneReplayFingerprint(): array
    {
        $fingerprint = [
            $this->comment,
            $this->getContext(),
            $this->name,
            $this->getFlags(),
            $this->getPhanFlags() & ~self::CLONE_REPLAY_IGNORED_PHAN_FLAGS,
            $this->last_mandatory_phpdoc_param_offset,
            $this->conditional_return_type,
            $this->real_parameter_list,
        ];
        foreach ($this->parameter_list as $parameter) {
            $fingerprint[] = $parameter->getCloneReplayFingerprint();
        }
        return $fingerprint;
    }

    /**
     * Returns true if getCloneReplayFingerprint() would return $fingerprint (without creating it)
     *
     * @param list<mixed> $fingerprint
     */
    public function matchesCloneReplayFingerprint(array $fingerprint): bool
    {
        $parameter_list = $this->parameter_list;
        if (\count($fingerprint) !== 8 + \count($parameter_list) ||
            $fingerprint[0] !== $this->comment ||
            $fingerprint[1] !== $this->getContext() ||
            $fingerprint[2] !== $this->name ||
            $fingerprint[3] !== $this->getFlags() ||
            $fingerprint[4] !== ($this->getPhanFlags() & ~self::CLONE_REPLAY_IGNORED_PHAN_FLAGS) ||
            $fingerprint[5] !== $this->last_mandatory_phpdoc_param_offset ||
            $fingerprint[6] !== $this->conditional_return_type ||
            $fingerprint[7] !== $this->real_parameter_list) {
            return false;
        }
        foreach ($parameter_list as $i => $parameter) {
            $parameter_fingerprint = $fingerprint[8 + $i];
            if (!\is_array($parameter_fingerprint) || !$parameter->matchesCloneReplayFingerprint($parameter_fingerprint)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns everything that the declaration analysis of this method wrote to it (see Analysis\CloneReplay).
     * This is called right after it, if it found no template type.
     */
    public function getCloneReplaySnapshot(CodeBase $code_base): CloneReplaySnapshot
    {
        $parameter_states = [];
        foreach ($this->parameter_list as $parameter) {
            $parameter_states[] = $parameter->getCloneReplayState();
        }
        $return_type = $this->getUnionTypeBeforeStaticResolution();
        return new CloneReplaySnapshot(
            $this->phpdoc_parameter_type_map,
            $this->last_mandatory_phpdoc_param_offset,
            $parameter_states,
            $this->addsThisVariableOfGenericClass($code_base),
            $return_type->isStaticResolutionNoOp() ? $return_type : null
        );
    }

    /**
     * Returns true if ensureScopeInitialized() adds the variable `$this` of a generic class to the scope
     * (it called getClassByFQSEN() for the same class, so this does not hydrate it)
     */
    private function addsThisVariableOfGenericClass(CodeBase $code_base): bool
    {
        if ($this->isStatic()) {
            return false;
        }
        $context = $this->getContext();
        return $context->isInClassScope() && (bool)$code_base->getClassByFQSENWithoutHydrating($context->getClassFQSEN())->getTemplateTypeMap();
    }

    /**
     * The union type that getUnionType() resolves `static` in
     */
    private function getUnionTypeBeforeStaticResolution(): UnionType
    {
        if ($this->defining_method_for_type_fetching) {
            return $this->getLinkedUnionType($this->defining_method_for_type_fetching);
        }
        return parent::getUnionType();
    }

    /**
     * Instead of ensureScopeInitialized() and ParameterTypesAnalyzer::analyzeParameterTypesOfDeclaration(),
     * make the changes to this method that they would make, given that the method it was cloned from had the same
     * fingerprint before its declaration analysis and $snapshot after it (see Analysis\CloneReplay).
     */
    public function replayDeclarationAnalysis(CodeBase $code_base, CloneReplaySnapshot $snapshot): void
    {
        $this->is_inner_scope_initialized = true;
        $this->bumpStateVersion();
        if ($snapshot->adds_this_variable) {
            $this_variable = $this->createThisVariableOfGenericClass($code_base);
            if ($this_variable) {
                $this->getInternalScope()->addVariable($this_variable);
            }
        }
        ++self::$scope_initialization_count;
        $this->applyCloneReplaySnapshot($snapshot);
        $this->recordHasTemplateType($this->hasTemplateTypeAfterCloneReplay($snapshot));
    }

    /**
     * Returns the result of checkForTemplateTypes() for this clone, given that its source had $snapshot.
     *
     * checkForTemplateTypes() found no template type in the parameters, the comment and the conditional return type
     * of the source method, which are the same here. The return type can differ: it may be linked to the
     * return type of the source method, and `static` resolves to the class of this method.
     * If the type that getUnionType() resolves `static` in is the one that the source had, and resolving `static`
     * does not change it, it has no template type either.
     */
    public function hasTemplateTypeAfterCloneReplay(CloneReplaySnapshot $snapshot): bool
    {
        if ($snapshot->return_type !== null && $snapshot->return_type === $this->getUnionTypeBeforeStaticResolution()) {
            return false;
        }
        return $this->getUnionType()->hasTemplateTypeRecursive();
    }

    /**
     * Set the state that the declaration analysis writes (except for the scope and HAS_TEMPLATE_TYPE) to $snapshot.
     * (Analysis\CloneReplay also calls this after verifying that the declaration analysis produced the same state,
     * so that the following methods see the same objects as when it is replayed)
     */
    public function applyCloneReplaySnapshot(CloneReplaySnapshot $snapshot): void
    {
        $this->bumpStateVersion();
        $this->phpdoc_parameter_type_map = $snapshot->phpdoc_parameter_type_map;
        $this->last_mandatory_phpdoc_param_offset = $snapshot->last_mandatory_phpdoc_param_offset;
        $parameter_states = $snapshot->parameter_states;
        foreach ($this->parameter_list as $i => $parameter) {
            $parameter->setCloneReplayState($parameter_states[$i]);
        }
    }

    public function setUnionType(UnionType $union_type): void
    {
        $this->defining_method_for_type_fetching = null;
        parent::setUnionType($union_type);
    }

    protected function getUnionTypeWithStatic(): UnionType
    {
        return parent::getUnionType();
    }

    /**
     * @return UnionType
     * The return type of this method in its given context.
     */
    public function getUnionType(): UnionType
    {
        if ($this->defining_method_for_type_fetching) {
            $union_type = $this->getLinkedUnionType($this->defining_method_for_type_fetching);
        } else {
            $union_type = parent::getUnionType();
        }

        return $this->withStaticExpandedToDeclaringClass($union_type);
    }

    /**
     * If $union_type contains 'static', add this method's class to it (keeping 'static').
     */
    public function withStaticExpandedToDeclaringClass(UnionType $union_type): UnionType
    {
        if ($union_type->isStaticResolutionNoOp()) {
            // withStaticResolvedInContext() would return $union_type, so skip creating the Context.
            return $union_type;
        }
        // `self` is the class that the method was declared in (or that uses the trait declaring it),
        // not the subclass that inherits the method. Resolve it first, also where it is nested in a type.
        $union_type = $union_type->withSelfResolvedInContext($this->getSelfContext());
        $new_union_type = $union_type->withStaticResolvedInContext($this->getDeclaringClassContext());
        if ($new_union_type !== $union_type) {
            $union_type = $union_type->withUnionType($new_union_type);
        }

        return $union_type;
    }

    /**
     * Records the class that uses the trait declaring this method: `self` in its signature is that class,
     * also for the subclasses that inherit the method from it.
     */
    public function setSelfClassFQSEN(FullyQualifiedClassName $class_fqsen): void
    {
        $this->bumpStateVersion();
        $this->rare_state['self_class_fqsen'] = $class_fqsen;
    }

    /**
     * A context whose scope is the class that `self` is in the signature of this method:
     * the class that declares the method, or that uses the trait declaring it (not a subclass that inherits it).
     */
    public function getSelfContext(): Context
    {
        // (The defining FQSEN of a public method of a trait stays the trait, so the class using the trait is recorded separately)
        $class_fqsen = $this->rare_state['self_class_fqsen']
            ?? ($this->hasDefiningFQSEN() ? $this->getDefiningClassFQSEN() : $this->fqsen->getFullyQualifiedClassName());
        $scope = new ClassScope(new GlobalScope(), $class_fqsen, 0);
        return (clone $this->getContext())->withScope($scope);
    }

    /**
     * A context whose scope is the class declaring this method (used to resolve `static`)
     */
    public function getDeclaringClassContext(): Context
    {
        $scope = new ClassScope(new GlobalScope(), $this->fqsen->getFullyQualifiedClassName(), 0);
        return (clone $this->getContext())->withScope($scope);
    }

    public function getUnionTypeWithUnmodifiedStatic(): UnionType
    {
        return parent::getUnionType();
    }

    public function getFQSEN(): FullyQualifiedMethodName
    {
        return $this->fqsen;
    }

    /**
     * @return \Generator
     * @phan-return \Generator<Method>
     * The set of all alternates to this method
     */
    public function alternateGenerator(CodeBase $code_base): \Generator
    {
        // Workaround so that methods of generic classes will have the resolved template types
        yield $this;
        $fqsen = $this->fqsen;
        $alternate_id = $fqsen->getAlternateId() + 1;

        $fqsen = $fqsen->withAlternateId($alternate_id);

        while ($code_base->hasMethodWithFQSEN($fqsen)) {
            yield $code_base->getMethodByFQSEN($fqsen);
            $fqsen = $fqsen->withAlternateId(++$alternate_id);
        }
    }

    /**
     * @param CodeBase $code_base
     * The code base with which to look for classes
     *
     * @return Method[]
     * 0 or more Methods that this Method is overriding
     * (Abstract methods are returned before concrete methods)
     */
    public function getOverriddenMethods(
        CodeBase $code_base
    ): array {
        return $this->overridden_methods_cache ??= $this->computeOverriddenMethods($code_base);
    }

    /**
     * getOverriddenMethods() without the cache.
     * (PHAN_VERIFY_SKIPPED_CHECKS=1 also calls this to check that the result did not change)
     *
     * @return list<Method>
     */
    public function computeOverriddenMethods(
        CodeBase $code_base
    ): array {
        // Get the class that defines this method
        $class = $this->getClass($code_base);

        // Get the list of ancestors of that class (including all grandparents, etc.)
        // Use recursive method to fix issue #4669 where trait methods weren't being
        // tracked when there were intermediate parent classes
        $ancestor_class_list = $class->getAncestorClassListRecursive(
            $code_base
        );

        $defining_fqsen = $this->getDefiningFQSEN();
        // The class map key of a method with alternate id 0 (same lookup as Clazz->hasMethodWithName($code_base, $this->name, true))
        $lowercase_name = \strtolower($this->name);

        $method_list = [];
        $abstract_method_list = [];
        $is_class_like_implementer = !$class->isInterface();
        // Hunt for any ancestor classes that define a method with
        // the same name as this one.
        foreach ($ancestor_class_list as $ancestor_class) {
            // TODO: Handle edge cases in traits.
            // A trait may be earlier in $ancestor_class_list than the parent, but the parent may define abstract classes.
            // TODO: What about trait aliasing rules?
            $ancestor_fqsen = $ancestor_class->getFQSEN();
            $method = $code_base->getMethodEntryByClassAndLowercaseName($ancestor_fqsen, $lowercase_name);
            if (!$method) {
                // Same as Clazz->hasMethodWithName(): hydrate the ancestor if this is the first time, then check again.
                if (!$ancestor_class->hydrateIndicatingFirstTime($code_base)) {
                    continue;
                }
                $method = $code_base->getMethodEntryByClassAndLowercaseName($ancestor_fqsen, $lowercase_name);
                if (!$method) {
                    continue;
                }
            }
            if ($method instanceof InheritedMethodLink) {
                // A copy of an inherited method that was not created yet (see LazyInheritedMethods):
                // skip it without creating it if it is a copy of the same method, otherwise create it.
                if ($method->registry->templateOf($method, $lowercase_name)->getDefiningFQSEN() === $defining_fqsen) {
                    continue;
                }
                $method = $method->registry->materialize($method->class_map, $lowercase_name, $method, 'override_walk');
            }
            if ($method->getDefiningFQSEN() === $defining_fqsen) {
                // Skip it, this method **is** the one which defined this.
                continue;
            }
            if ($is_class_like_implementer && ($method->getPhanFlags() & Flags::IS_FROM_MIXIN) && $ancestor_class->isInterface()) {
                // A copy for the (at)mixin of an interface describes the values of the interface type:
                // a class implementing the interface does not inherit it (see Clazz::importAncestorClass()), and does not override it.
                continue;
            }
            // We initialize the overridden method's scope to ensure that
            // analyzers are aware of the full param/return types of the overridden method.
            $method->ensureScopeInitialized($code_base);
            if ($method->isAbstract()) {
                // TODO: check for trait conflicts, etc.
                $abstract_method_list[] = $method;
                continue;
            }
            $method_list[] = $method;
        }
        // Return abstract methods before concrete methods, in order to best check method compatibility.
        // Give up on throwing exceptions if this method doesn't override anything.
        // Mixins and traits result in too many edge cases: https://github.com/phan/phan/issues/3796
        return \array_merge($abstract_method_list, $method_list);
    }

    /**
     * @return FullyQualifiedMethodName the FQSEN with the original definition (Even if this is private/protected and inherited from a trait). Used for dead code detection.
     *                                  Inheritance tests use getDefiningFQSEN() so that access checks won't break.
     */
    public function getRealDefiningFQSEN(): FullyQualifiedMethodName
    {
        return $this->real_defining_fqsen ?? $this->getDefiningFQSEN();
    }

    /**
     * @return string
     * A string representation of this method signature (preferring phpdoc types)
     */
    public function __toString(): string
    {
        $string = '';
        // TODO: should this representation and other representations include visibility?

        $string .= 'function ';
        if ($this->returnsRef()) {
            $string .= '&';
        }
        $string .= $this->name;

        $string .= '(' . \implode(', ', \array_map(function (Parameter $param): string {
            return $param->toStubString($this->isPHPInternal());
        }, $this->getParameterList())) . ')';

        $union_type = $this->getUnionTypeWithUnmodifiedStatic();
        if (!$union_type->isEmpty()) {
            $string .= ' : ' . (string)$union_type;
        }

        return $string;
    }

    /**
     * @return string
     * A string representation of this method signature
     * (Based on real types only, instead of phpdoc+real types)
     */
    public function toRealSignatureString(): string
    {
        $string = '';

        $string .= 'function ';
        if ($this->returnsRef()) {
            $string .= '&';
        }
        $string .= $this->name;

        $string .= '(' . \implode(', ', \array_map(function (Parameter $param): string {
            return $param->toStubString($this->isPHPInternal());
        }, $this->getRealParameterList())) . ')';

        if (!$this->getRealReturnType()->isEmpty()) {
            $string .= ' : ' . (string)$this->getRealReturnType();
        }

        return $string;
    }

    public function getMarkupDescription(): string
    {
        $string = '';
        // It's an error to have visibility or abstract in an interface's stub (e.g. JsonSerializable)
        if ($this->isPrivate()) {
            $string .= 'private ';
        } elseif ($this->isProtected()) {
            $string .= 'protected ';
        } else {
            $string .= 'public ';
        }

        if ($this->isAbstract()) {
            $string .= 'abstract ';
        }

        if ($this->isStatic()) {
            $string .= 'static ';
        }

        $string .= 'function ';
        if ($this->returnsRef()) {
            $string .= '&';
        }
        $string .= $this->name;

        $string .= '(' . $this->getParameterStubText() . ')';

        if ($this->isPHPInternal()) {
            $return_type = $this->getUnionType();
        } else {
            $return_type = $this->real_return_type;
        }
        if ($return_type && !$return_type->isEmpty()) {
            // Use PSR-12 style with no space before `:`
            $string .= ': ' . (string)$return_type;
        }

        return $string;
    }

    /**
     * Returns this method's visibility ('private', 'protected', or 'public')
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
     * Returns a PHP stub that can be used in the output of `tool/make_stubs`
     */
    public function toStub(bool $class_is_interface = false): string
    {
        $string = '';
        if (self::shouldAddDescriptionsToStubs()) {
            $description = (string)MarkupDescription::extractDescriptionFromDocComment($this);
            if ($description !== '') {
                $string .= MarkupDescription::convertStringToDocComment($description, '    ');
            }
        }
        $string .= '    ';
        if ($this->isFinal()) {
            $string .= 'final ';
        }
        // It's an error to have visibility or abstract in an interface's stub (e.g. JsonSerializable)
        if (!$class_is_interface) {
            $string .= $this->getVisibilityName() . ' ';

            if ($this->isAbstract()) {
                $string .= 'abstract ';
            }
        }

        if ($this->isStatic()) {
            $string .= 'static ';
        }

        $string .= 'function ';
        if ($this->returnsRef()) {
            $string .= '&';
        }
        $string .= $this->name;

        $string .= '(' . $this->getRealParameterStubText() . ')';

        if (!$this->getRealReturnType()->isEmpty()) {
            $string .= ' : ' . (string)$this->getRealReturnType();
        }
        if ($this->isAbstract()) {
            $string .= ';';
        } else {
            $string .= ' {}';
        }

        return $string;
    }

    /**
     * Does this method have template types anywhere in its parameters or return type?
     * (This check is recursive)
     */
    public function hasTemplateType(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_TEMPLATE_TYPE);
    }

    private function recordHasTemplateType(bool $has_template_type): void
    {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::HAS_TEMPLATE_TYPE,
            $has_template_type
        ));
    }

    /**
     * @return array<string,UnionType> the (at)param-out types to resolve for a call on an object: for a clone made by resolveTemplateType(),
     * those of the method it was cloned from (the template types of the class are resolved from each class of the object)
     * @internal
     */
    public function getParamOutTypeMapForReceiver(): array
    {
        return $this->rare_state['param_out_type_map_of_receiver'] ?? $this->getParamOutTypeMap();
    }

    /**
     * Attempt to convert this template method into a method with concrete types
     * Either returns the original method or a clone of the method with more type information.
     */
    public function resolveTemplateType(
        CodeBase $code_base,
        UnionType $object_union_type
    ): Method {
        if ($this->hasTemplateType()) {
            $template_type_map = $object_union_type->getTemplateParameterTypeMap($code_base, true);
            $clone = $this->cloneWithTemplateParameterTypeMap($template_type_map);
            if ($clone->param_out_type_map !== null) {
                // The (at)param-out types resolve the template types of the class from each class of the object of a call
                // (see PostOrderAnalysisVisitor::getClassTemplateTypesOfCall()): `DBox<int>|DBox` is not only `DBox<int>`.
                $clone->rare_state['param_out_type_map_of_receiver'] = $this->getParamOutTypeMap();
            }
            if (!$clone->hasTemplateType()) {
                // If resolved all of the template types, return the clone with concrete types.
                if (Config::get_track_references()) {
                    // Quick and dirty fix to make dead code detection work on this clone.
                    // Consider making this an object instead.
                    // @see AddressableElement::addReference()
                    $clone->reference_list = &$this->reference_list;
                }

                return $clone;
            }
            // TODO: What should happen if we resolved only some of the types, or if we resolved none of them?
            // Returning the original for now since that causes fewest test failures, but I'm not sure if it's correct.
            if ($template_type_map && $this->hasTemplateBoundReferringToTemplateType()) {
                // Keep the types of the template types of the class for the bounds of the template types of the method
                // (`(at)template T of TElement`, called on a `Collection<Delivery>`), but nothing else of the clone.
                $copy = clone($this);
                $specialization_map = $copy->rare_state['template_specialization_map'] ?? [];
                foreach ($specialization_map as $name => $type) {
                    $specialization_map[$name] = $type->withTemplateParameterTypeMap($template_type_map);
                }
                $copy->rare_state['template_specialization_map'] = $specialization_map + $template_type_map;
                if (Config::get_track_references()) {
                    $copy->reference_list = &$this->reference_list;
                }
                return $copy;
            }
        }
        return $this;
    }

    /**
     * For a method whose conditional return type tests a template type of its class (`(at)return (T is 'array' ? A : B)`)
     * that resolveTemplateType() did not substitute (the object type has no template arguments: `Tree $tree`),
     * returns a copy where the template types of the class in the conditional return type are those of $object_union_type,
     * which are the defaults of the template types (or mixed) when they are missing, as for a plain `(at)return T`.
     */
    public function withConditionalReturnTypeResolvedForObject(
        CodeBase $code_base,
        UnionType $object_union_type
    ): Method {
        $conditional = $this->conditional_return_type;
        if (!$conditional || !$conditional->hasTemplateTypeSubject()) {
            return $this;
        }
        $template_type_map = $object_union_type->getTemplateParameterTypeMap($code_base);
        // (A template type of the method with the name of one of the class (PhanTemplateTypeShadowsClass) is inferred from the arguments)
        foreach ($this->getOwnTemplateTypeList() as $method_template_type) {
            unset($template_type_map[$method_template_type->getName()]);
        }
        if (!$template_type_map) {
            return $this;
        }
        $new_conditional = $conditional->mapTypes(static function (UnionType $type) use ($template_type_map): UnionType {
            return $type->withTemplateParameterTypeMap($template_type_map);
        });
        if ($new_conditional === $conditional) {
            return $this;
        }
        $clone = clone($this);
        $clone->conditional_return_type = $new_conditional;
        if (Config::get_track_references()) {
            // (See resolveTemplateType())
            $clone->reference_list = &$this->reference_list;
        }
        return $clone;
    }

    /**
     * Whether a template type of this method has a bound that refers to a template type (`(at)template T of TElement`)
     */
    private function hasTemplateBoundReferringToTemplateType(): bool
    {
        foreach ($this->getOwnTemplateTypeList() as $template_type) {
            if ($template_type->getBoundUnionType()?->hasTemplateTypeRecursive()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string,UnionType> the types of the template types of the class that were substituted in this clone of a method
     * (empty for a method that is not such a clone)
     */
    public function getTemplateSpecializationMap(): array
    {
        return $this->rare_state['template_specialization_map'] ?? [];
    }

    /**
     * Clone this, substituting the given types for the template types of the class in the return and parameter types,
     * for a call of this method (e.g. `parent::foo()` in a class with `(at)extends Base<X>`).
     * The clone shares the references of this method.
     * @param array<string,UnionType> $template_type_map
     */
    public function cloneWithClassTemplateParameterTypeMap(array $template_type_map): self
    {
        $clone = $this->cloneWithTemplateParameterTypeMap($template_type_map);
        if (Config::get_track_references()) {
            $clone->reference_list = &$this->reference_list;
        }
        return $clone;
    }

    /**
     * Clone this, substituting the given types for template types in our return and parameter types.
     * @param array<string,UnionType> $template_type_map
     * A map from template type identifier to a concrete type
     */
    public function cloneWithTemplateParameterTypeMap(array $template_type_map): self
    {
        $method = clone($this);

        // Clone the parameter list, so that modifying the parameters won't modify the others.
        // Parameters are mutated in place during analysis, so this is required.
        $method->cloneParameterList();

        // A template type that the method declares itself (with the name of one of the class: PhanTemplateTypeShadowsClass)
        // is inferred from the arguments, and is not the template type of the class.
        if ($template_type_map) {
            foreach ($this->getOwnTemplateTypeList() as $method_template_type) {
                unset($template_type_map[$method_template_type->getName()]);
            }
        }
        // Early exit: if no template types to substitute, return clone
        if (!$template_type_map) {
            return $method;
        }
        if ($this->getParamOutTypeMap()) {
            // The types of the arguments after a call ((at)param-out)
            $method->param_out_type_map = \array_map(static function (UnionType $type) use ($template_type_map): UnionType {
                return $type->hasTemplateTypeRecursive() ? $type->withTemplateParameterTypeMap($template_type_map) : $type;
            }, $this->getParamOutTypeMap());
        }
        $specialization_map = $method->rare_state['template_specialization_map'] ?? [];
        foreach ($specialization_map as $name => $type) {
            $specialization_map[$name] = $type->withTemplateParameterTypeMap($template_type_map);
        }
        $method->rare_state['template_specialization_map'] = $specialization_map + $template_type_map;

        // Check if this method actually has any template types that need substitution
        $has_template_types = $this->getUnionType()->hasTemplateTypeRecursive();

        if (!$has_template_types) {
            foreach ($this->parameter_list as $parameter) {
                if ($parameter->getUnionType()->hasTemplateTypeRecursive()) {
                    $has_template_types = true;
                    break;
                }
            }
        }

        if (!$has_template_types && $this->conditional_return_type?->hasTemplateTypeRecursive()) {
            $has_template_types = true;
        }

        if (!$has_template_types && ($comment = $this->comment)) {
            if ($comment->hasReturnUnionType() &&
                $comment->getReturnType()->hasTemplateTypeRecursive()) {
                $has_template_types = true;
            }
            if (!$has_template_types) {
                // Check named parameters (getParameterMap) since getParameterList only has unnamed leftovers
                foreach ($comment->getParameterMap() as $param) {
                    if ($param->getUnionType()->hasTemplateTypeRecursive()) {
                        $has_template_types = true;
                        break;
                    }
                }
            }
        }

        // If no template types found, return clone without doing substitution
        if (!$has_template_types) {
            return $method;
        }
        $method->rare_state['is_template_specialized'] = true;

        // Map the method's return type
        if ($method->getUnionType()->hasTemplateTypeRecursive()) {
            $method->setUnionType(
                $method->getUnionType()->withTemplateParameterTypeMap($template_type_map)
            );
        }
        $map_template_types = static function (UnionType $type) use ($template_type_map): UnionType {
            return $type->withTemplateParameterTypeMap($template_type_map);
        };
        if ($method->conditional_return_type?->hasTemplateTypeRecursive()) {
            $method->conditional_return_type = $method->conditional_return_type->mapTypes($map_template_types);
        }

        // Map each method parameter
        // Note: We've already cloned the parameter list above, so we can mutate them
        foreach ($method->getParameterList() as $parameter) {
            // For a variadic parameter, getUnionType() is the array of the arguments,
            // but setUnionType() sets the type of one argument, so map the element type.
            $parameter_type = $parameter->getNonVariadicUnionType();
            if ($parameter_type->hasTemplateTypeRecursive()) {
                $parameter->setUnionType(
                    $parameter_type->withTemplateParameterTypeMap($template_type_map)
                );
            }
        }

        // Map the parameters' PHPDoc types as well
        // (the final union type may not have been computed yet)
        if ($comment = $method->getComment()) {
            $comment = clone($comment);
            // Track which parameters had template types so we only update those
            $params_with_templates = [];
            foreach ($comment->getAndMutateParameters() as &$comment_param) {
                if ($comment_param->getUnionType()->hasTemplateTypeRecursive()) {
                    $params_with_templates[$comment_param->getName()] = true;
                    $comment_param = clone($comment_param);
                    $comment_param->setUnionType(
                        $comment_param->getUnionType()->withTemplateParameterTypeMap($template_type_map)
                    );
                }
            }

            // Copy the updated PHPDoc parameter types to the method's actual parameters,
            // but only for parameters that originally had template types.
            // This preserves native signature types (like ?int) for non-template parameters.
            if ($params_with_templates) {
                $comment_param_map = $comment->getParameterMap();
                foreach ($method->getParameterList() as $method_param) {
                    $param_name = $method_param->getName();
                    if (isset($params_with_templates[$param_name]) && isset($comment_param_map[$param_name])) {
                        $comment_param_type = $comment_param_map[$param_name]->getUnionType();
                        if (!$comment_param_type->isEmpty()) {
                            $method_param->setUnionType($comment_param_type);
                        }
                    }
                }
            }

            // Also map the return type's PHPDoc template types
            // This is important for stub methods where the signature returns mixed
            // but the PHPDoc has template types like @return TValue
            if ($comment->hasReturnUnionType() &&
                $comment->getReturnType()->hasTemplateTypeRecursive()) {
                // Get the return comment and update its type with template substitution
                // We can't use Comment::applyRealReturnOverride here because we need to
                // substitute template types, not real types
                $return_type = $comment->getReturnType()->withTemplateParameterTypeMap($template_type_map);
                // Need to access the return_comment property via reflection since there's no setter
                $reflection = new \ReflectionProperty($comment, 'return_comment');
                $old_return_comment = $reflection->getValue($comment);
                if (!($old_return_comment instanceof \Phan\Language\Element\Comment\ReturnComment)) {
                    throw new \AssertionError('Expected ReturnComment when hasReturnUnionType is true');
                }
                $old_conditional = $old_return_comment->getConditional();
                if ($old_conditional && $old_conditional->hasTemplateTypeRecursive()) {
                    $old_conditional = $old_conditional->mapTypes($map_template_types);
                }
                $new_return_comment = new \Phan\Language\Element\Comment\ReturnComment(
                    $return_type,
                    $old_return_comment->getLineno(),
                    $old_conditional
                );
                // (`(at)return T|self::MODE` is still documented with a class constant when T is known)
                $new_return_comment->setHasClassConstantType($old_return_comment->hasClassConstantType());
                $reflection->setValue($comment, $new_return_comment);

                // Also update the method's actual return type to the resolved template type
                // For stub methods, the signature may be 'mixed' but we now have the concrete type
                $method->setUnionType($return_type);
                $method->setPHPDocReturnType($return_type);
            }
            $method->setComment($comment);
        }

        // We may have removed all template types, check if we still need to treat this method as generic
        $method->checkForTemplateTypes();

        return $method;
    }

    /**
     * @override
     */
    public function addReference(FileRef $file_ref): void
    {
        if (Config::get_track_references()) {
            // Currently, we don't need to track references to PHP-internal methods/functions/constants
            // such as PHP_VERSION, strlen(), Closure::bind(), etc.
            // This may change in the future.
            if ($this->isPHPInternal()) {
                return;
            }
            if ($file_ref instanceof Context && $file_ref->isInFunctionLikeScope() && $file_ref->getFunctionLikeFQSEN() === $this->fqsen) {
                // Don't track methods calling themselves
                return;
            }
            $this->bumpStateVersion();
            $this->reference_list[$file_ref->__toString()] = $file_ref;
        }
    }

    public function getFullThrowsUnionType(): UnionType
    {
        $type = $this->getOwnThrowsUnionType();
        // `(at)throws void` says that this method throws nothing, also what the method that it overrides throws.
        $inherited_throws_union_type = $this->rare_state['inherited_throws_union_type'] ?? null;
        if ($inherited_throws_union_type && !$type->hasType(\Phan\Language\Type\VoidType::instance(false))) {
            $type = $type->withUnionType($inherited_throws_union_type);
        }
        return $type;
    }

    /**
     * Set union type of (at)throws annotations that this method inherits.
     */
    public function setInheritedThrowsUnionType(UnionType $type): void
    {
        $this->bumpStateVersion();
        $this->rare_state['inherited_throws_union_type'] = $type;
    }

    /**
     * Record that this method assigns the given union type to a static property.
     */
    public function recordStaticPropertyModification(FullyQualifiedClassName $class_fqsen, string $property_name, UnionType $union_type, bool $is_late_static): void
    {
        if ($union_type->isEmpty()) {
            $class_key = $class_fqsen->__toString();
            if (!isset($this->rare_state['static_property_set_unknown_types'][$class_key][$property_name])) {
                $this->bumpStateVersion();
                $this->rare_state['static_property_set_unknown_types'][$class_key][$property_name] = true;
            }
            return;
        }
        $this->bumpStateVersion();
        $class_key = $class_fqsen->__toString();
        if (!isset($this->rare_state['static_property_set_types'][$class_key])) {
            $this->rare_state['static_property_set_types'][$class_key] = [
                'class' => $class_fqsen,
                'properties' => [],
            ];
        }
        $property_map = &$this->rare_state['static_property_set_types'][$class_key]['properties'];
        if (isset($property_map[$property_name])) {
            $entry = $property_map[$property_name];
            $entry_type = $entry['type'] ?? null;
            if ($entry_type !== null) {
                $entry['type'] = $entry_type->withUnionType($union_type);
            } else {
                $entry['type'] = $union_type;
            }
            $entry['is_late_static'] = $entry['is_late_static'] || $is_late_static;
            $property_map[$property_name] = $entry;
            return;
        }
        $property_map[$property_name] = [
            'type' => $union_type,
            'is_late_static' => $is_late_static,
        ];
    }

    /**
     * Returns the metadata for static properties modified within this method.
     *
     * @return array<string,array{class:FullyQualifiedClassName,properties:array<string,array{type:UnionType,is_late_static:bool}>}>
     */
    public function getStaticPropertyModifications(): array
    {
        return $this->rare_state['static_property_set_types'] ?? [];
    }

    /**
     * @return bool whether this method assigns a value of an unknown type to the static property.
     * The types of getStaticPropertyModifications() are then not all the types that it assigns.
     */
    public function hasStaticPropertyModificationOfUnknownType(FullyQualifiedClassName $class_fqsen, string $property_name): bool
    {
        return isset($this->rare_state['static_property_set_unknown_types'][$class_fqsen->__toString()][$property_name]);
    }
}
