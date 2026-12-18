<?php

declare(strict_types=1);

namespace Phan\Language\Element;

use ArithmeticError;
use ast;
use ast\Node;
use Closure;
use Error;
use LogicException;
use Phan\Analysis\AbstractMethodAnalyzer;
use Phan\Analysis\ClassConstantTypesAnalyzer;
use Phan\Analysis\ClassInheritanceAnalyzer;
use Phan\Analysis\CompositionAnalyzer;
use Phan\Analysis\DuplicateClassAnalyzer;
use Phan\Analysis\LazyInheritedMethodsEligibility;
use Phan\Analysis\ParentConstructorCalledAnalyzer;
use Phan\Analysis\PostOrderAnalysisVisitor;
use Phan\Analysis\PropertyHookAnalyzer;
use Phan\Analysis\PropertyTypesAnalyzer;
use Phan\Analysis\ReferenceCountsAnalyzer;
use Phan\AST\ASTReverter;
use Phan\AST\ASTSimplifier;
use Phan\AST\InferValue;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\CodeBase\InheritedMethodLink;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Exception\FQSENException;
use Phan\Exception\IssueException;
use Phan\Exception\NodeException;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\Comment\CustomAnnotation;
use Phan\Language\Element\Comment\Property as CommentProperty;
use Phan\Language\ElementContext;
use Phan\Language\FileRef;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\FQSEN\FullyQualifiedPropertyName;
use Phan\Language\Scope\ClassScope;
use Phan\Language\Scope\GlobalScope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\StaticType;
use Phan\Language\Type\StringType;
use Phan\Language\Template\TemplateVarianceUtil;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;
use Phan\Library\None;
use Phan\Library\Option;
use Phan\Library\Some;
use Phan\Memoize;
use Phan\Phan;
use Phan\Plugin\ConfigPluginSet;
use Phan\Suggestion;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use function array_key_exists;
use function array_merge;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function strtolower;

/**
 * Clazz represents the information Phan knows about a class, trait, or interface,
 * the state of Phan populating that information (hydration),
 * and methods to access that information.
 *
 * @see CodeBase for the data structures used for looking up classes or elements of classes (properties, methods, constants, etc)
 *
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 * @phan-file-suppress PhanPluginNoCommentOnPublicMethod TODO: Add comments
 * @phan-file-suppress UnusedPluginSuppression,UnusedPluginFileSuppression For the PhanUndeclaredMethod suppression below needed in PHP < 8.3 only
 * @property FullyQualifiedClassName $fqsen
 */
class Clazz extends AddressableElement
{
    use Memoize;
    use ClosedScopeElement;
    use HasAttributesTrait;

    /**
     * @var Type|null
     * The type of the parent of this class if it extends
     * anything, else null.
     */
    private $parent_type = null;

    /**
     * @var int
     * The line number of the parent of this class if it extends
     * anything, else 0 if unknown/missing.
     */
    private $parent_type_lineno = 0;

    /**
     * @var list<FullyQualifiedClassName>
     * A possibly empty list of interfaces implemented
     * by this class
     */
    private $interface_fqsen_list = [];

    /**
     * @var list<int>
     * Line numbers for indices of interface_fqsen_list.
     */
    private $interface_fqsen_lineno = [];

    /**
     * @var array<string,Type>
     * Map from interface FQSEN string to Type with template parameters.
     * Populated from @implements annotations.
     */
    private $interface_type_map = [];

    /**
     * @var array<string,Type>
     * Map from trait FQSEN string to Type with template parameters.
     * Populated from @use annotations.
     */
    private $trait_type_map = [];

    /**
     * @var list<FullyQualifiedClassName>
     * A possibly empty list of traits used by this class
     */
    private $trait_fqsen_list = [];

    /**
     * @var list<int>
     * Line numbers for indices of trait_fqsen_list
     */
    private $trait_fqsen_lineno = [];

    /**
     * @var list<FullyQualifiedClassName>
     * Trait requirements specifying that the consuming class must extend the given classes.
     */
    private $required_extends_fqsen_list = [];

    /**
     * @var list<FullyQualifiedClassName>
     * Trait requirements specifying that the consuming class must implement the given interfaces.
     */
    private $required_implements_fqsen_list = [];

    /**
     * @var array<string,TraitAdaptations>
     * Maps lowercase fqsen of a method to the trait names which are hidden
     * and the trait aliasing info
     */
    private $trait_adaptations_map = [];

    /**
     * @var bool - hydrate() will check for this to avoid prematurely hydrating while looking for values of class constants.
     */
    private $did_finish_parsing = true;

    /**
     * @var bool true while hydrateOnce() runs (it imports the constants, properties and methods of the ancestors)
     */
    private $is_hydrating = false;

    /**
     * @var int the number of times that classes were hydrated (for PHAN_VERIFY_SKIPPED_CHECKS=1)
     */
    private static $hydration_count = 0;

    /**
     * @var ?UnionType for Type->asExpandedTypes()
     *
     * TODO: This won't reverse in daemon mode?
     */
    private $additional_union_types = null;

    /**
     * An additional id to disambiguate classes on the same line
     * https://github.com/phan/phan/issues/1988
     */
    private $decl_id = 0;

    /**
     * @var list<array{0:int,1:int}> for a class-like declared in branches of `if` statements outside of functions,
     * the ids of those `if` statements and the indexes of the branches (see ParseVisitor::markIfBranchDeclarations())
     */
    private $if_branches = [];

    /**
     * @var Context
     */
    private $internal_context;

    /**
     * @var list<Type>
     */
    private $mixin_types = [];

    /**
     * @var list<CustomAnnotation> the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of this class
     */
    private $custom_annotations = [];

    /**
     * @var array<string,non-empty-list<CustomAnnotation>> maps the names of the properties declared in this class
     * to the annotations that plugins declared in their doc comments (see Property::getCustomAnnotations())
     */
    private $property_custom_annotations = [];

    /**
     * @var array<mixed,string> maps value to the name of the case declaring that value
     * (for backed enums)
     */
    private $enum_case_map = [];

    /**
     * @var list<string> list of enum case names with values that could not be determined
     */
    private $enum_case_map_unknown = [];

    /**
     * @var list<string> list of enum case names
     * (for unit enums)
     */
    private $enum_case_list = [];

    /**
     * @var ?UnionType backing type of enum. Null if enum cases have no value.
     */
    private $enum_type = null;

    /**
     * @var array<string,string> maps the lowercase names to the names of the magic methods declared as `(at)method static name(...)`
     * without a return type, in this class or an ancestor (a parent class, an interface or a trait).
     * These are added as instance methods returning `static`, and the copy in a class with a static `__callStatic`
     * is changed to a static method with an unknown return type.
     */
    private $magic_methods_with_static_keyword_without_return_type = [];

    /**
     * @var array<string,true> the names of the magic methods that this class declares, or gets from a trait,
     * with template types (`(at)method T pick<T>(T $value)`).
     * (The return types of calls are inferred once the class is hydrated, see addTemplateTypeClosuresOfMagicMethods())
     */
    private $magic_methods_with_template_types = [];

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
     * @param FullyQualifiedClassName $fqsen
     * A fully qualified name for this class
     *
     * @param Type|null $parent_type
     * @param list<FullyQualifiedClassName> $interface_fqsen_list
     * @param list<FullyQualifiedClassName> $trait_fqsen_list
     */
    public function __construct(
        Context $context,
        string $name,
        UnionType $type,
        int $flags,
        FullyQualifiedClassName $fqsen,
        ?Type $parent_type = null,
        array $interface_fqsen_list = [],
        array $trait_fqsen_list = []
    ) {
        parent::__construct(
            $context,
            $name,
            $type,
            $flags,
            $fqsen
        );

        $this->parent_type = $parent_type;
        $this->interface_fqsen_list = $interface_fqsen_list;
        $this->trait_fqsen_list = $trait_fqsen_list;

        $internal_scope = new ClassScope(
            $context->getScope(),
            $fqsen,
            $flags
        );
        $this->setInternalScope($internal_scope);
        $this->internal_context = $context->withScope($internal_scope);
    }

    private static function getASTFlagsForReflectionProperty(ReflectionProperty $prop): int
    {
        if ($prop->isPrivate()) {
            return \ast\flags\MODIFIER_PRIVATE;
        } elseif ($prop->isProtected()) {
            return \ast\flags\MODIFIER_PROTECTED;
        }
        return 0;
    }

    /**
     * @param CodeBase $code_base
     * A reference to the entire code base in which this
     * context exists
     *
     * @param ReflectionClass $class
     * A reflection class representing a builtin class.
     *
     * @return Clazz
     * A Class structural element representing the given named
     * builtin.
     */
    public static function fromReflectionClass(
        CodeBase $code_base,
        ReflectionClass $class
    ): Clazz {
        // Build a set of flags based on the constitution
        // of the built-in class
        $flags = 0;
        if ($class->isFinal()) {
            $flags = \ast\flags\CLASS_FINAL;
        } elseif ($class->isInterface()) {
            $flags = \ast\flags\CLASS_INTERFACE;
        } elseif ($class->isTrait()) {
            $flags = \ast\flags\CLASS_TRAIT;
        }
        // @phan-suppress-next-line PhanUndeclaredMethod reflection API added in PHP 8.2
        if (method_exists($class, 'isReadonly') && $class->isReadonly()) {
            $flags |= \ast\flags\CLASS_READONLY;
        }
        if ($class->isAbstract()) {
            $flags |= \ast\flags\CLASS_ABSTRACT;
        }
        if ($class->isEnum()) {
            $flags |= \ast\flags\CLASS_ENUM;
        }

        $context = new Context();

        // ReflectionClass->getName() will include the namespace prefix (e.g. 'ast\Node'), unlike Phan\Language\Element\Clazz.
        $class_name = $class->getName();
        // @phan-suppress-next-line PhanThrowTypeAbsentForCall should be valid if extension is valid
        $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class_name);

        // Build a base class element
        $clazz = new Clazz(
            $context,
            $class_name,
            UnionType::fromFullyQualifiedRealString('\\' . $class_name),
            $flags,
            $class_fqsen
        );

        // If this class has a parent class, add it to the
        // class info
        if (($parent_class = $class->getParentClass())) {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall should be valid if extension is valid
            $parent_class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString(
                '\\' . $parent_class->getName()
            );

            $parent_type = $parent_class_fqsen->asType();

            $clazz->setParentType($parent_type);
        }

        if ($class_name === "Traversable") {
            // Make sure that canCastToExpandedUnionType() works as expected for Traversable and its subclasses
            $clazz->addAdditionalType(IterableType::instance(false));
        }

        $class_scope = new ClassScope(new GlobalScope(), $class_fqsen, $flags);

        // Note: If there are multiple calls to Clazz->addProperty(),
        // the UnionType from the first one will be used, subsequent calls to addProperty()
        // will have no effect.
        // As a result, we set the types from Phan's documented internal property types first,
        // preferring them over the default values (which may be null, etc.).
        foreach (UnionType::internalPropertyMapForClassName(
            $class_name
        ) as $property_name => $property_type_string) {
            // An asterisk indicates that the class supports
            // dynamic properties
            if ($property_name === '*') {
                $clazz->setHasDynamicProperties(true);
                continue;
            }

            $property_context = $context->withScope($class_scope);

            $property_type =
                UnionType::fromStringInContext(
                    $property_type_string,
                    new Context(),
                    Type::FROM_TYPE
                );

            $property_fqsen = FullyQualifiedPropertyName::make(
                $clazz->getFQSEN(),
                $property_name
            );

            if ($class->hasProperty($property_name)) {
                $reflection_property = $class->getProperty($property_name);
                $flags = self::getASTFlagsForReflectionProperty($reflection_property);
                $real_type = self::getRealTypeForReflectionProperty($reflection_property);
            } else {
                $flags = 0;
                $real_type = UnionType::empty();
            }

            $property = new Property(
                $property_context,
                $property_name,
                $property_type->withRealTypeSet($real_type->getTypeSet()),
                $flags,
                $property_fqsen,
                $real_type
            );
            // Record that Phan has known union types for this internal property,
            // so that analysis of assignments to the property can account for it.
            $property->setPHPDocUnionType($property_type);
            if (in_array(strtolower($class_name), ['backedenum', 'unitenum'], true)) {
                $property->setPhanFlags(Flags::IS_READ_ONLY | Flags::IS_ENUM_PROPERTY);
            }

            $clazz->addProperty($code_base, $property, None::instance());
        }

        if (in_array(strtolower($class_name), ['backedenum', 'unitenum'], true)) {
            $clazz->setPhanFlags($clazz->getPhanFlags() | Flags::IS_READ_ONLY);
        }
        // n.b.: public properties on internal classes don't get
        //       listed via reflection until they're set unless
        //       they have a default value. Therefore, we don't
        //       bother iterating over `$class->getProperties()`
        //       `$class->getStaticProperties()`.

        foreach ($class->getDefaultProperties() as $name => $default_value) {
            $property_context = $context->withScope($class_scope);

            $property_fqsen = FullyQualifiedPropertyName::make(
                $clazz->getFQSEN(),
                $name
            );

            if ($clazz->hasPropertyWithName($code_base, $name)) {
                continue;
            }
            if ($class->hasProperty($name)) {
                $reflection_property = $class->getProperty($name);
                $flags = self::getASTFlagsForReflectionProperty($reflection_property);
                $real_type = self::getRealTypeForReflectionProperty($reflection_property);
            } else {
                $flags = 0;
                $real_type = UnionType::empty();
            }
            $property = new Property(
                $property_context,
                $name,
                // (A property with a type and no value yet is of its type: `?string $faultcode = null` is not only null)
                $default_value === null && !$real_type->isEmpty()
                    ? $real_type->asRealUnionType()
                    : Type::fromObject($default_value)->asPHPDocUnionType()->withRealTypeSet($real_type->getTypeSet()),
                $flags,
                $property_fqsen,
                $real_type
            );

            $clazz->addProperty($code_base, $property, None::instance());
        }
        foreach ($class->getProperties() as $reflection_property) {
            // It's possible for internal classes to have properties without defaults if they're uninitialized.
            $name = $reflection_property->name;
            if ($clazz->hasPropertyWithName($code_base, $name)) {
                continue;
            }
            $property_context = $context->withScope($class_scope);

            $property_fqsen = FullyQualifiedPropertyName::make(
                $clazz->getFQSEN(),
                $name
            );

            $real_type = self::getRealTypeForReflectionProperty($reflection_property);
            $property = new Property(
                $property_context,
                $name,
                $real_type->asRealUnionType(),
                self::getASTFlagsForReflectionProperty($reflection_property),
                $property_fqsen,
                $real_type
            );

            $clazz->addProperty($code_base, $property, None::instance());
        }

        foreach ($class->getInterfaceNames() as $name) {
            $clazz->addInterfaceClassFQSEN(
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall should be valid if extension is valid
                FullyQualifiedClassName::fromFullyQualifiedString(
                    '\\' . $name
                )
            );
        }

        foreach ($class->getTraitNames() as $name) {
            // TODO: optionally, support getTraitAliases()? This is low importance for internal PHP modules,
            // it would be uncommon to see traits in internal PHP modules.
            $clazz->addTraitFQSEN(
                // @phan-suppress-next-line PhanThrowTypeAbsentForCall should be valid if extension is valid
                FullyQualifiedClassName::fromFullyQualifiedString(
                    '\\' . $name
                )
            );
        }

        foreach ($class->getConstants() as $name => $value) {
            $constant_fqsen = FullyQualifiedClassConstantName::make(
                $clazz->getFQSEN(),
                $name
            );

            $value_type = Type::fromObject($value);

            $reflection_constant = method_exists($class, 'getReflectionConstant')
                ? $class->getReflectionConstant($name)
                : null;

            // Create EnumCase for enum cases, ClassConstant for regular constants
            // @phan-suppress-next-line PhanUndeclaredMethod reflection APIs added in PHP 8.1+
            if ($reflection_constant instanceof \ReflectionClassConstant && method_exists($reflection_constant, 'isEnumCase') && $reflection_constant->isEnumCase()) {
                $constant = new EnumCase(
                    $context,
                    $name,
                    $value_type->asRealUnionType(),
                    0,
                    $constant_fqsen
                );
                // Store the enum case value if it's a backed enum
                if ($value instanceof \BackedEnum) {
                    $constant->setEnumCaseValue($value->value);
                    $constant->setNodeForValue($value->value);
                }
                // For unit enums, don't set a node value - they have no backing value
            } else {
                $constant = new ClassConstant(
                    $context,
                    $name,
                    $value_type->asRealUnionType(),  // TODO: These can vary based on OS/build flags
                    0,
                    $constant_fqsen
                );
                $constant->setNodeForValue($value);
            }

            // @phan-suppress-next-line PhanUndeclaredMethod reflection APIs added in PHP 8.3+
            if ($reflection_constant instanceof \ReflectionClassConstant && method_exists($reflection_constant, 'hasType') && $reflection_constant->hasType()) {
                // @phan-suppress-next-line PhanUndeclaredMethod reflection APIs added in PHP 8.3+
                $declared_type = UnionType::fromReflectionType($reflection_constant->getType())->asNormalizedTypes();
                $constant->setUnionType(
                    $value_type->asPHPDocUnionType()->withRealTypeSet($declared_type->getTypeSet())
                );
                $constant->setHasDeclaredType(true);
            } else {
                $constant->setHasDeclaredType(false);
            }

            $clazz->addConstant($code_base, $constant);
        }

        foreach ($class->getMethods() as $reflection_method) {
            if ($reflection_method->getDeclaringClass()->name !== $class_name) {
                continue;
            }
            $method_context = $context->withScope($class_scope);

            $method_list =
                FunctionFactory::methodListFromReflectionClassAndMethod(
                    $method_context,
                    $class,
                    $reflection_method
                );

            foreach ($method_list as $method) {
                $clazz->addMethod($code_base, $method, None::instance());
            }
        }

        return $clazz;
    }

    private static function getRealTypeForReflectionProperty(ReflectionProperty $property): UnionType
    {
        if ($property->hasType()) {
            return UnionType::fromReflectionType($property->getType());
        }
        return UnionType::empty();
    }

    /**
     * @param Type $parent_type
     * The type of the parent (extended) class of this class.
     */
    public function setParentType(Type $parent_type, int $lineno = 0): void
    {
        $this->parent_type = $parent_type;
        $this->parent_type_lineno = $lineno;
    }

    /**
     * @return bool
     * True if this class has a parent class
     */
    public function hasParentType(): bool
    {
        return $this->parent_type !== null;
    }

    /**
     * @return Option<Type>
     * If a parent type is defined, get Some<Type>, else None.
     */
    public function getParentTypeOption(): Option
    {
        if ($this->parent_type !== null) {
            return new Some($this->parent_type);
        }

        return None::instance();
    }

    /**
     * @return FullyQualifiedClassName
     * The parent class of this class if one exists
     *
     * @throws LogicException
     * An exception is thrown if this class has no parent
     */
    public function getParentClassFQSEN(): FullyQualifiedClassName
    {
        if (!$this->parent_type) {
            throw new LogicException("Class $this has no parent");
        }

        return FullyQualifiedClassName::fromType($this->parent_type);
    }

    /**
     * @return Clazz
     * The parent class of this class if defined
     *
     * @throws LogicException|RuntimeException
     * An exception is thrown if this class has no parent
     */
    public function getParentClass(CodeBase $code_base): Clazz
    {
        if (!$this->parent_type) {
            throw new LogicException("Class $this has no parent");
        }

        $parent_fqsen = FullyQualifiedClassName::fromType($this->parent_type);

        // invoking hasClassWithFQSEN also has the side effect of lazily loading the parent class definition.
        if (!$code_base->hasClassWithFQSEN($parent_fqsen)) {
            throw new RuntimeException("Failed to load parent Class $parent_fqsen of Class $this");
        }

        return $code_base->getClassByFQSEN(
            $parent_fqsen
        );
    }

    /**
     * @return Clazz
     * The parent class of this class if defined (does not trigger class hydration of the parent class, unlike getParentClass)
     *
     * @throws LogicException|RuntimeException
     * An exception is thrown if this class has no parent
     */
    private function getParentClassWithoutHydrating(CodeBase $code_base): Clazz
    {
        if (!$this->parent_type) {
            throw new LogicException("Class $this has no parent");
        }

        $parent_fqsen = FullyQualifiedClassName::fromType($this->parent_type);

        // invoking hasClassWithFQSEN also has the side effect of lazily loading the parent class definition.
        if (!$code_base->hasClassWithFQSEN($parent_fqsen)) {
            throw new RuntimeException("Failed to load parent Class $parent_fqsen of Class $this");
        }

        return $code_base->getClassByFQSENWithoutHydrating(
            $parent_fqsen
        );
    }

    /**
     * @param list<Type> $mixin_types
     */
    public function setMixinTypes(array $mixin_types): void
    {
        $this->mixin_types = $mixin_types;
    }

    /**
     * @return list<Type> the class types this class was declared to mix in with `@mixin`
     */
    public function getMixinTypes(): array
    {
        return $this->mixin_types;
    }

    /**
     * Sets the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of this class.
     * Called in the parse phase.
     *
     * @param list<CustomAnnotation> $custom_annotations
     * @internal
     */
    public function setCustomAnnotations(array $custom_annotations): void
    {
        $this->custom_annotations = $custom_annotations;
    }

    /**
     * Returns the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of this class.
     *
     * @return list<CustomAnnotation>
     * @unused-param $code_base
     */
    public function getCustomAnnotations(CodeBase $code_base): array
    {
        return $this->custom_annotations;
    }

    /**
     * Records the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of the property
     * $property_name, which this class declares. Called in the parse phase.
     *
     * @param non-empty-list<CustomAnnotation> $custom_annotations
     * @internal
     */
    public function setCustomAnnotationsOfProperty(string $property_name, array $custom_annotations): void
    {
        $this->property_custom_annotations[$property_name] = $custom_annotations;
    }

    /**
     * Returns the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of the property
     * $property_name that this class declares (not of an inherited property: see Property::getCustomAnnotations()).
     *
     * @return list<CustomAnnotation>
     */
    public function getCustomAnnotationsOfProperty(string $property_name): array
    {
        return $this->property_custom_annotations[$property_name] ?? [];
    }

    /**
     * Is this a subclass of $other?
     *
     * This only checks parent classes.
     * It should not be used for traits or interfaces.
     *
     * This returns false if $this === $other
     *
     * @deprecated This may lead to infinite recursion when analyzing invalid code. asExpandedTypes should be used instead.
     * @suppress PhanUnreferencedPublicMethod
     * @suppress PhanDeprecatedFunction
     */
    public function isSubclassOf(CodeBase $code_base, Clazz $other): bool
    {
        if (!$this->hasParentType()) {
            return false;
        }

        if (!$code_base->hasClassWithFQSEN(
            $this->getParentClassFQSEN()
        )) {
            // Let this emit an issue elsewhere for the
            // parent not existing
            return false;
        }

        // Get the parent class
        $parent = $this->getParentClass($code_base);

        if ($parent === $other) {
            return true;
        }

        return $parent->isSubclassOf($code_base, $other);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return int
     * This class's depth in the class hierarchy
     */
    public function getHierarchyDepth(CodeBase $code_base): int
    {
        $depth = 0;
        $visited = [];
        for ($current = $this; $current->hasParentType(); $current = $parent) {
            if (!$code_base->hasClassWithFQSEN(
                $current->getParentClassFQSEN()
            )) {
                // Let this emit an issue elsewhere for the
                // parent not existing
                break;
            }
            $visited[\spl_object_id($current)] = true;

            // Get the parent class
            $parent = $current->getParentClass($code_base);

            // Prevent infinite loops on circular inheritance (`class A extends B {} class B extends A {}`)
            if (isset($visited[\spl_object_id($parent)])) {
                break;
            }
            $depth++;
        }
        return $depth;
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return FullyQualifiedClassName
     * The FQSEN of the root class on this class's hierarchy
     */
    public function getHierarchyRootFQSEN(
        CodeBase $code_base
    ): FullyQualifiedClassName {
        $visited = [];
        for ($current = $this; $current->hasParentType(); $current = $parent) {
            $fqsen = $current->getFQSEN();

            if (!$code_base->hasClassWithFQSEN(
                $current->getParentClassFQSEN()
            )) {
                // Let this emit an issue elsewhere for the
                // parent not existing
                return $fqsen;
            }

            // Get the parent class
            $parent = $current->getParentClass($code_base);
            $visited[$fqsen->__toString()] = true;

            // Prevent infinite loops
            if (\array_key_exists($parent->getFQSEN()->__toString(), $visited)) {
                return $fqsen;
            }
        }
        return $current->getFQSEN();
    }

    /**
     * Add the given FQSEN to the list of implemented
     * interfaces for this class.
     */
    public function addInterfaceClassFQSEN(FullyQualifiedClassName $fqsen, int $lineno = 0): void
    {
        $this->interface_fqsen_lineno[count($this->interface_fqsen_list)] = $lineno;
        $this->interface_fqsen_list[] = $fqsen;

        // Add the interface to the union type of this
        // class
        $this->addAdditionalType($fqsen->asType());
    }

    /**
     * Set the type with template parameters for an interface.
     * Called when processing @implements Interface<T> annotations.
     *
     * @param FullyQualifiedClassName $fqsen The interface FQSEN
     * @param Type $type The type with template parameters
     */
    public function setInterfaceType(FullyQualifiedClassName $fqsen, Type $type): void
    {
        $this->interface_type_map[(string)$fqsen] = $type;
    }

    /**
     * Get the type with template parameters for an interface, if specified.
     *
     * @param FullyQualifiedClassName $fqsen The interface FQSEN
     * @return Option<Type> The type option
     */
    public function getInterfaceType(FullyQualifiedClassName $fqsen): Option
    {
        $type = $this->interface_type_map[(string)$fqsen] ?? null;
        return $type !== null ? new Some($type) : None::instance();
    }

    /**
     * Set the type with template parameters for a trait.
     * Called when processing @use Trait<T> annotations.
     *
     * @param FullyQualifiedClassName $fqsen The trait FQSEN
     * @param Type $type The type with template parameters
     */
    public function setTraitType(FullyQualifiedClassName $fqsen, Type $type): void
    {
        $this->trait_type_map[(string)$fqsen] = $type;
    }

    /**
     * Get the type with template parameters for a trait, if specified.
     *
     * @param FullyQualifiedClassName $fqsen The trait FQSEN
     * @return Option<Type> The type option
     */
    public function getTraitType(FullyQualifiedClassName $fqsen): Option
    {
        $type = $this->trait_type_map[(string)$fqsen] ?? null;
        return $type !== null ? new Some($type) : None::instance();
    }

    public function addRequiredExtendsFQSEN(FullyQualifiedClassName $fqsen): void
    {
        $this->required_extends_fqsen_list[] = $fqsen;
    }

    public function addRequiredImplementsFQSEN(FullyQualifiedClassName $fqsen): void
    {
        $this->required_implements_fqsen_list[] = $fqsen;
    }

    /**
     * @return list<FullyQualifiedClassName>
     */
    public function getRequiredExtendsFQSENList(): array
    {
        return $this->required_extends_fqsen_list;
    }

    /**
     * @return list<FullyQualifiedClassName>
     */
    public function getRequiredImplementsFQSENList(): array
    {
        return $this->required_implements_fqsen_list;
    }

    /**
     * Get the list of interfaces implemented by this class
     * @return list<FullyQualifiedClassName>
     */
    public function getInterfaceFQSENList(): array
    {
        return $this->interface_fqsen_list;
    }

    /**
     * Add a property to this class
     *
     * @param CodeBase $code_base
     * A reference to the code base in which the ancestor exists
     *
     * @param Property $property
     * The property to copy onto this class
     *
     * @param Option<Type> $type_option
     * A possibly defined type used to define template
     * parameter types when importing the property
     *
     * @param bool $from_trait
     *
     * @param bool $replace_copy
     * If true, $property (a copy for a `@mixin` of this class) replaces an existing copy for `@mixin` or `@require-*`
     * that this class inherited.
     */
    public function addProperty(
        CodeBase $code_base,
        Property $property,
        Option $type_option,
        bool $from_trait = false,
        bool $replace_copy = false
    ): void {
        // Ignore properties we already have
        // TODO: warn about private properties in subclass overriding ancestor private property.
        $property_name = $property->getName();
        // A magic property declared with (at)property(-read|-write) in the doc comment of a class (or of an ancestor class)
        // for a real, non-public property that the class declares stands for that property only in scopes where the real property
        // is inaccessible (through __get()/__set()). The real property is used where it is accessible, e.g. within the class itself.
        // (A magic property that a subclass declares for an inherited property, e.g. to narrow its type, still replaces it,
        // but it can be read and written where the real property is accessible.)
        $magic_property_for_inaccessible_scope = null;
        if ($this->hasPropertyWithName($code_base, $property_name)) {
            $existing_property = $this->getPropertyByName($code_base, $property_name);
            if ($existing_property->isMagicPropertyFromClassDocComment() && $property->canHaveMagicPropertyForInaccessibleScope()) {
                if ($from_trait || $property->getFQSEN()->getFullyQualifiedClassName() === $this->fqsen) {
                    // Replace the magic property with the real property that this class declares
                    $magic_property_for_inaccessible_scope = $existing_property;
                } else {
                    // The magic property of this class replaces the inherited real property (below)
                    $existing_property->setRealPropertyForAccessibleScope($property);
                }
            } elseif ($existing_property->canHaveMagicPropertyForInaccessibleScope() && !$existing_property->getMagicPropertyForInaccessibleScope()) {
                // A real property of this class, and an inherited magic property (or an inherited real property with one) of the same name:
                // the magic property stands for the real property of this class where that is inaccessible.
                $inherited_magic_property = $property->isMagicPropertyFromClassDocComment() ? $property : $property->getMagicPropertyForInaccessibleScope();
                if ($inherited_magic_property) {
                    $existing_property->setMagicPropertyForInaccessibleScope(
                        self::copyInheritedMagicProperty($code_base, $inherited_magic_property, $type_option, $existing_property->getFQSEN())
                    );
                    if ($property === $inherited_magic_property) {
                        self::checkPropertyCompatibility($code_base, $property, $existing_property);
                        return;
                    }
                }
            } elseif ($existing_property->isMagicPropertyFromClassDocComment() && $property->isMagicPropertyFromClassDocComment()) {
                // The magic property of this class replaces an inherited magic property that replaced a real property of an ancestor:
                // keep the link to that real property (and the type of the nearer annotation).
                $inherited_real_property = $property->getRealPropertyForAccessibleScope();
                if ($inherited_real_property && !$existing_property->getRealPropertyForAccessibleScope()) {
                    $existing_property->setRealPropertyForAccessibleScope($inherited_real_property);
                }
            } elseif ($property->isMagicPropertyFromClassDocComment() && $existing_property->canHaveMagicPropertyForInaccessibleScope()) {
                // This class already has a magic property for its real property
                self::checkPropertyCompatibility($code_base, $property, $existing_property);
                return;
            }
        }
        if (!$magic_property_for_inaccessible_scope && $this->hasPropertyWithName($code_base, $property_name)) {
            $existing_property = $this->getPropertyByName($code_base, $property_name);
            // A copy made for `@mixin` or `@require-extends`/`@require-implements` (see importMixin()) only stands for
            // a property that the class gets elsewhere (or forwards to with __get()): a real declaration of this class
            // or inherited by this class takes precedence, whichever is inherited first.
            $existing_is_copy = ($existing_property->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION) !== 0;
            $property_is_copy = ($property->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION) !== 0;
            if ($property_is_copy && !$existing_is_copy) {
                return;
            }
            if ($replace_copy && $existing_is_copy) {
                // Replace the inherited copy with the copy for the `@mixin` of this class
            } elseif (!$existing_is_copy || $property_is_copy) {
                // TODO: Check if trait properties would be inherited first.
                // TODO: Figure out semantics and use $from_trait?
                self::checkPropertyCompatibility(
                    $code_base,
                    $property,
                    $existing_property
                );
                return;
            }
            // Replace the copy with the real declaration
        }

        $property_fqsen = FullyQualifiedPropertyName::make(
            $this->fqsen,
            $property_name
        );

        // TODO: defer template properties until the analysis phase? They might not be parsed or resolved yet.
        $original_property_fqsen = $property->getFQSEN();
        if ($original_property_fqsen !== $property_fqsen) {
            // If we have a parent type defined, map the property's
            // type through it
            if ($type_option->isDefined()) {
                $property = $property->cloneWithTemplateParameterTypeMap(
                    $type_option->get()->getTemplateParameterTypeMap($code_base)
                );
            } else {
                $property = clone($property);
            }

            $property->setFQSEN($property_fqsen);
            if ($property->hasStaticInUnionType()) {
                $property->inheritStaticUnionType($original_property_fqsen->getFullyQualifiedClassName(), $this->fqsen);
            }

            // Private properties of traits are accessible from the class that used that trait
            // (as well as from within the trait itself).
            // Also, for inheritance purposes, treat protected properties the same way.
            if ($from_trait) {
                $property->setDefiningFQSEN($property_fqsen);
            }
            $inherited_magic_property = $property->getMagicPropertyForInaccessibleScope();
            if ($inherited_magic_property && !$magic_property_for_inaccessible_scope) {
                // Copy the magic property for the real property in the same way.
                $magic_property_for_inaccessible_scope = self::copyInheritedMagicProperty($code_base, $inherited_magic_property, $type_option, $property_fqsen);
            }
        }
        if ($magic_property_for_inaccessible_scope) {
            $property->setMagicPropertyForInaccessibleScope($magic_property_for_inaccessible_scope);
        }

        $code_base->addProperty($property);
    }

    /**
     * Returns a copy of the magic property $magic_property of an ancestor (declared with (at)property, (at)property-read or (at)property-write)
     * for the real property $property_fqsen of this class, with the template types of the ancestor mapped.
     * @param Option<Type> $type_option
     */
    private static function copyInheritedMagicProperty(CodeBase $code_base, Property $magic_property, Option $type_option, FullyQualifiedPropertyName $property_fqsen): Property
    {
        if ($magic_property->getFQSEN() === $property_fqsen) {
            return $magic_property;
        }
        $copy = $type_option->isDefined()
            ? $magic_property->cloneWithTemplateParameterTypeMap($type_option->get()->getTemplateParameterTypeMap($code_base))
            : clone($magic_property);
        $copy->setFQSEN($property_fqsen);
        if ($copy->hasStaticInUnionType()) {
            // As for the inherited property itself: `static` in the type is the class of the object.
            $copy->inheritStaticUnionType($magic_property->getFQSEN()->getFullyQualifiedClassName(), $property_fqsen->getFullyQualifiedClassName());
        }
        return $copy;
    }

    private static function checkPropertyCompatibility(
        CodeBase $code_base,
        Property $inherited_property,
        Property $overriding_property
    ): void {
        $overriding_property->setIsOverride(true);
        if ($inherited_property->isFromPHPDoc() || $inherited_property->isDynamicProperty() ||
            $overriding_property->isFromPHPDoc() || $overriding_property->isDynamicProperty()) {
            return;
        }

        if ($inherited_property->isStrictlyMoreVisibleThan($overriding_property)) {
            if ($inherited_property->isPHPInternal()) {
                if (!$overriding_property->checkHasSuppressIssueAndIncrementCount(Issue::PropertyAccessSignatureMismatchInternal)) {
                    Issue::maybeEmit(
                        $code_base,
                        new ElementContext($overriding_property),
                        Issue::PropertyAccessSignatureMismatchInternal,
                        $overriding_property->getFileRef()->getLineNumberStart(),
                        $overriding_property->asVisibilityAndFQSENString(),
                        $inherited_property->asVisibilityAndFQSENString()
                    );
                }
            } else {
                if (!$overriding_property->checkHasSuppressIssueAndIncrementCount(Issue::PropertyAccessSignatureMismatchInternal)) {
                    Issue::maybeEmit(
                        $code_base,
                        new ElementContext($overriding_property),
                        Issue::PropertyAccessSignatureMismatch,
                        $overriding_property->getFileRef()->getLineNumberStart(),
                        $overriding_property,
                        $inherited_property,
                        $inherited_property->getFileRef()->getFile(),
                        $inherited_property->getFileRef()->getLineNumberStart()
                    );
                }
            }
        }
        // original_property is the one that the class is using.
        // We added $property after that (so it likely in a base class, or a trait's property added after this property was added)
        // Private properties from parent classes are not inherited, so if the parent class's property is private,
        // it's invisible to the child and the child can declare any property with the same name without conflict.
        // However, trait properties are merged into the class, not inherited, so they must remain compatible.
        $is_private_from_ancestor_class = $inherited_property->isPrivate() &&
            !$code_base->getClassByFQSEN($inherited_property->getDefiningFQSEN()->getFullyQualifiedClassName())->isTrait();
        // Record the overridden ancestor property so that, when the overriding property
        // declares no type of its own (e.g. it only widens visibility, or uses @inheritDoc),
        // it can inherit the ancestor's declared/inferred type.
        // A private property in a (non-trait) ancestor class is not actually overridden in
        // PHP -- the child declares an independent property -- so do not link to it.
        // Use the inherited property's own FQSEN (its instance in the ancestor class) rather
        // than getRealDefiningFQSEN(), which would point at a trait and lose the ancestor
        // class's accumulated/inferred type.
        if (!$is_private_from_ancestor_class &&
            !$overriding_property->isStatic() && !$inherited_property->isStatic()) {
            $overriding_property->setOverriddenFQSEN($inherited_property->getFQSEN());
        }
        if ($overriding_property->isStatic() != $inherited_property->isStatic() &&
            !$is_private_from_ancestor_class) {
            Issue::maybeEmit(
                $code_base,
                new ElementContext($overriding_property),
                $overriding_property->isStatic() ? Issue::AccessNonStaticToStaticProperty : Issue::AccessStaticToNonStaticProperty,
                $overriding_property->getFileRef()->getLineNumberStart(),
                $inherited_property->asPropertyFQSENString(),
                $overriding_property->asPropertyFQSENString()
            );
        }
    }

    /**
     * @param array<string,CommentProperty> $magic_property_map mapping from property name to property
     * @param CodeBase $code_base
     * @return bool whether or not we defined the magic property map
     */
    public function setMagicPropertyMap(
        array $magic_property_map,
        CodeBase $code_base
    ): bool {
        if (count($magic_property_map) === 0) {
            return true;  // Vacuously true.
        }
        $class_fqsen = $this->fqsen;
        $context = $this->internal_context;
        foreach ($magic_property_map as $comment_parameter) {
            // $phan_flags can be used to indicate if something is property-read or property-write
            $phan_flags = $comment_parameter->getFlags();
            $property_name = $comment_parameter->getName();
            $property_fqsen = FullyQualifiedPropertyName::make(
                $class_fqsen,
                $property_name
            );
            $original_union_type = $comment_parameter->getUnionType();
            $union_type = $original_union_type->withStaticResolvedInContext($context);
            $property = new Property(
                (clone $context)->withLineNumberStart($comment_parameter->getLine()),
                $property_name,
                $union_type,
                0,
                $property_fqsen,
                UnionType::empty()
            );
            $property->setPHPDocUnionType($union_type);
            if ($original_union_type !== $union_type) {
                $phan_flags |= Flags::HAS_STATIC_UNION_TYPE;
            }
            $property->setPhanFlags($phan_flags | Flags::IS_FROM_PHPDOC);

            $this->addProperty($code_base, $property, None::instance());
        }
        return true;
    }

    /**
     * @param array<string,\Phan\Language\Element\Comment\Method> $magic_method_map mapping from method name to this.
     * @param CodeBase $code_base
     * @return bool whether or not we defined the magic method map
     */
    public function setMagicMethodMap(
        array $magic_method_map,
        CodeBase $code_base
    ): bool {
        if (count($magic_method_map) === 0) {
            return true;  // Vacuously true.
        }
        $class_fqsen = $this->fqsen;
        $context = $this->internal_context;
        $is_pure = $this->isPure();
        foreach ($magic_method_map as $comment_method) {
            // $flags is the same as the flags for `public` and non-internal?
            // Or \ast\flags\MODIFIER_PUBLIC.
            $flags = \ast\flags\MODIFIER_PUBLIC;
            if ($comment_method->isStatic()) {
                $flags |= \ast\flags\MODIFIER_STATIC;
            }
            if ($comment_method->returnsRef()) {
                $flags |= \ast\flags\FUNC_RETURNS_REF;
            }
            $method_name = $comment_method->getName();
            if ($this->hasMethodWithName($code_base, $method_name, true)) {
                // No point, and this would hurt inference accuracy.
                continue;
            }
            $method_fqsen = FullyQualifiedMethodName::make(
                $class_fqsen,
                $method_name
            );
            $method_context = (clone $context)->withLineNumberStart($comment_method->getLine());
            $real_parameter_list = \array_map(static function (\Phan\Language\Element\Comment\Parameter $parameter) use ($method_context): Parameter {
                return $parameter->asRealParameter($method_context);
            }, $comment_method->getParameterList());
            $method = new Method(
                $method_context,
                $method_name,
                $comment_method->getUnionType(),
                $flags,
                $method_fqsen,
                $real_parameter_list
            );

            $method->setRealParameterList($real_parameter_list);
            $method->setNumberOfRequiredParameters($comment_method->getNumberOfRequiredParameters());
            $method->setNumberOfOptionalParameters($comment_method->getNumberOfOptionalParameters());
            $method->setIsFromPHPDoc(true);
            if ($is_pure && !$comment_method->isStatic()) {
                $method->setIsPure();
            }
            // Inherit suppressions from the class doc comment
            $method->setSuppressIssueSet($this->getSuppressIssueList());

            if ($comment_method->hasStaticKeywordWithoutReturnType()) {
                $method->setHasStaticKeywordWithoutReturnType(true);
                $this->magic_methods_with_static_keyword_without_return_type[\strtolower($method_name)] = $method_name;
            }

            $template_type_list = $comment_method->getTemplateTypeList();
            if ($template_type_list) {
                $method->setMagicMethodTemplateTypeList($template_type_list);
                $this->magic_methods_with_template_types[$method_name] = true;
            }

            $this->addMethod($code_base, $method, None::instance());
        }
        return true;
    }

    /**
     * Infers the template types of the magic methods of this class (`(at)method T pick<T>(T $value)`)
     * from the arguments of a call, as for a method with `(at)template T`.
     * (This is done when the class is hydrated: the types of the parameters may refer to classes that are parsed later)
     */
    private function addTemplateTypeClosuresOfMagicMethods(CodeBase $code_base): void
    {
        foreach ($this->magic_methods_with_template_types as $method_name => $_) {
            $method_fqsen = FullyQualifiedMethodName::make($this->fqsen, (string)$method_name);
            if (!$code_base->hasMethodWithFQSEN($method_fqsen)) {
                continue;
            }
            $method = $code_base->getMethodByFQSEN($method_fqsen);
            if (!$method->isFromPHPDoc()) {
                // A real method of the class takes precedence
                continue;
            }
            $method->inferMagicMethodTemplateTypesAtCalls($code_base, $method->getContext());
        }
    }

    /**
     * `(at)method static name(...)` without a return type is parsed as an instance method returning `static` (phpDocumentor's reading).
     * In a class with `__callStatic` (e.g. a Laravel facade), it is much more likely to be a static method with an omitted return type,
     * so change those to static methods with an unknown return type.
     *
     * This is done after the ancestors were imported, because `__callStatic` may be declared in the class body, a parent class or a trait.
     */
    private function resolveMagicMethodsWithStaticKeywordWithoutReturnType(CodeBase $code_base): void
    {
        $method_names = $this->magic_methods_with_static_keyword_without_return_type;
        if (!$method_names) {
            return;
        }
        $call_static_fqsen = FullyQualifiedMethodName::make($this->fqsen, '__callStatic');
        if (!$code_base->hasMethodWithFQSEN($call_static_fqsen) || !$code_base->getMethodByFQSEN($call_static_fqsen)->isStatic()) {
            // (A non-static __callStatic is a compile error in php 8, and can't handle static calls)
            return;
        }
        foreach ($method_names as $method_name) {
            $method_fqsen = FullyQualifiedMethodName::make($this->fqsen, $method_name);
            if (!$code_base->hasMethodWithFQSEN($method_fqsen)) {
                continue;
            }
            // This is the copy of this class (a clone for a method of an ancestor), so the ancestor's method is unchanged.
            $method = $code_base->getMethodByFQSEN($method_fqsen);
            if (!$method->hasStaticKeywordWithoutReturnType()) {
                // This was replaced by another method, or was already changed in an ancestor
                continue;
            }
            $method->setHasStaticKeywordWithoutReturnType(false);
            $method->markAsStaticForCallStatic();
            $method->setFlags($method->getFlags() | \ast\flags\MODIFIER_STATIC);
            // An unknown return type. (Not empty, which would become `void` for a method that can't be overridden)
            $method->setUnionType(MixedType::instance(false)->asPHPDocUnionType());
            if ($method->isPure()) {
                $method->setPhanFlags($method->getPhanFlags() & ~Flags::IS_SIDE_EFFECT_FREE);
            }
        }
    }

    public function hasPropertyWithName(
        CodeBase $code_base,
        string $name
    ): bool {
        return $code_base->hasPropertyWithFQSEN(
            FullyQualifiedPropertyName::make(
                $this->fqsen,
                $name
            )
        );
    }

    /**
     * Returns the property of this class with this name that an instance access (`$obj->prop`) is for:
     * the same as getPropertyByName(), except that for a real static property and a magic property of this name
     * (declared with (at)property), it is the magic property (see getPropertyByNameInContext()).
     *
     * Precondition: hasPropertyWithName()
     */
    public function getInstancePropertyByName(CodeBase $code_base, string $name): Property
    {
        $property = $this->getPropertyByName($code_base, $name);
        if ($property->isStatic()) {
            return $property->getMagicPropertyForInaccessibleScope() ?? $property;
        }
        return $property;
    }

    /**
     * Returns the property $name of this class.
     * @see self::hasPropertyWithName()
     */
    public function getPropertyByName(
        CodeBase $code_base,
        string $name
    ): Property {
        return $code_base->getPropertyByFQSEN(
            FullyQualifiedPropertyName::make(
                $this->fqsen,
                $name
            )
        );
    }

    /**
     * @param CodeBase $code_base
     * A reference to the entire code base in which the
     * property exists.
     *
     * @param string $name
     * The name of the property
     *
     * @param Context $context
     * The context of the caller requesting the property
     *
     * @return Property
     * A property with the given name.
     * Callers can check if the property is read-only when writing,
     * or write-only when reading.
     *
     * @throws IssueException
     * An exception may be thrown if the caller does not
     * have access to the given property from the given
     * context
     */
    public function getPropertyByNameInContext(
        CodeBase $code_base,
        string $name,
        Context $context,
        bool $is_static,
        ?Node $node = null,
        bool $is_known_assignment = false
    ): Property {

        // Get the FQSEN of the property we're looking for
        $property_fqsen = FullyQualifiedPropertyName::make(
            $this->fqsen,
            $name
        );

        $property = null;
        $is_write = $is_known_assignment;

        $accessing_class = $context->getClassFQSENOrNull();

        // Figure out if we have the property and
        // figure out if the property is accessible.
        $is_property_accessible = false;
        if ($code_base->hasPropertyWithFQSEN($property_fqsen)) {
            $property = $code_base->getPropertyByFQSEN(
                $property_fqsen
            );
            if ($is_static !== $property->isStatic()) {
                // A real static property and a magic property of the same name (declared with (at)property(-read|-write)
                // and accessed through __get()/__set()) have separate storage: use the one that this access is for.
                if ($is_static) {
                    $real_property = $property->getRealPropertyForAccessibleScope();
                    if ($real_property && $real_property->isStatic()) {
                        $property = $real_property;
                    }
                } elseif ($property->isStatic()) {
                    $magic_property = $property->getMagicPropertyForInaccessibleScope();
                    if ($magic_property) {
                        return $magic_property;
                    }
                }
            }
            if ($is_static !== $property->isStatic()) {
                if ($is_static) {
                    throw new IssueException(
                        Issue::fromType(Issue::AccessPropertyNonStaticAsStatic)(
                            $context->getFile(),
                            $context->getLineNumberStart(),
                            [$property->asPropertyFQSENString()]
                        )
                    );
                } else {
                    throw new IssueException(
                        Issue::fromType(Issue::AccessPropertyStaticAsNonStatic)(
                            $context->getFile(),
                            $context->getLineNumberStart(),
                            [$property->asPropertyFQSENString()]
                        )
                    );
                }
            }

            $is_property_accessible = $property->isAccessibleFromClass(
                $code_base,
                $accessing_class,
                !$is_write
            );
        }
        if ($is_static && $property) {
            $access_class_fqsen = $property->getFQSEN()->getFullyQualifiedClassName();
            if ($node instanceof Node && !PostOrderAnalysisVisitor::isStaticNameNode($node->children['class'] ?? null, true)) {
                if ($code_base->hasClassWithFQSEN($access_class_fqsen) && $code_base->getClassByFQSEN($access_class_fqsen)->isTrait()) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::CompatibleAccessPropertyOnTraitDefinition,
                        $context->getLineNumberStart(),
                        $property->getRepresentationForIssue()
                    );
                }
            }
            // If the property is from a trait, the (different) defining FQSEN is the FQSEN of the class using the FQSEN, not the trait.
            $defining_fqsen = $property->getDefiningFQSEN();

            if ($defining_fqsen !== $property_fqsen) {
                if ($code_base->hasPropertyWithFQSEN($defining_fqsen)) {
                    $property = $code_base->getPropertyByFQSEN($defining_fqsen);
                }
            }
        }

        // If the property exists and is accessible, return it
        if ($is_property_accessible) {
            if (Config::get_track_references() && $property) {
                // A magic property that a subclass declares for an inherited real property: where the real property is accessible,
                // this accesses the real property, so count it as a reference to the real property for dead code detection.
                $real_property = $property->getRealPropertyAccessibleFrom($code_base, $context, !$is_write);
                if ($real_property) {
                    $real_property->addReference($context);
                    if ($is_write) {
                        $real_property->setHasWriteReference();
                    } else {
                        $real_property->setHasReadReference();
                    }
                }
            }
            // @phan-suppress-next-line PhanTypeMismatchReturnNullable is_property_accessible ensures that this is non-null
            return $property;
        }
        if ($property && !$is_static) {
            $magic_property = $property->getMagicPropertyForInaccessibleScope();
            if ($magic_property) {
                // The real property is inaccessible from this scope: the magic property declared with (at)property(-read|-write)
                // in the doc comment of the class is accessed instead (through __get()/__set()).
                // That accesses the value of the real property, so count it as a reference to the real property for dead code detection.
                if (Config::get_track_references()) {
                    $property->addReference($context);
                    if ($is_write) {
                        $property->setHasWriteReference();
                    } else {
                        $property->setHasReadReference();
                    }
                }
                return $magic_property;
            }
        }

        // Check to see if we can use a __get magic method
        // TODO: What about __set?
        if (!$is_static && $this->hasMethodWithName($code_base, '__get', true)) {
            $method = $this->getMethodByName($code_base, '__get');

            // Make sure the magic method is accessible
            if ($method->isPrivate()) {
                throw new IssueException(
                    Issue::fromType(Issue::AccessPropertyPrivate)(
                        $context->getFile(),
                        $context->getLineNumberStart(),
                        [
                            $property ? $property->asPropertyFQSENString() : $property_fqsen,
                            $method->getContext()->getFile(),
                            $method->getContext()->getLineNumberStart()
                        ]
                    )
                );
            } elseif ($method->isProtected()) {
                if (!self::isAccessToElementOfThis($node)) {
                    throw new IssueException(
                        Issue::fromType(Issue::AccessPropertyProtected)(
                            $context->getFile(),
                            $context->getLineNumberStart(),
                            [
                                $property ? $property->asPropertyFQSENString() : $property_fqsen,
                                $method->getContext()->getFile(),
                                $method->getContext()->getLineNumberStart()
                            ]
                        )
                    );
                }
            }

            $property = new Property(
                $context,
                $name,
                $method->getUnionType(),
                0,
                $property_fqsen,
                UnionType::empty()
            );
            $property->setIsDynamicProperty(true);

            $this->addProperty($code_base, $property, None::instance());

            return $property;
        } elseif ($property) {
            if (
                $is_write
                && $property->isPrivateSet()
                && $accessing_class !== $property->getDefiningClassFQSEN()
            ) {
                throw new IssueException(
                    Issue::fromType(Issue::AccessSetPropertyWrongContext)(
                        $context->getFile(),
                        $context->getLineNumberStart(),
                        [
                            'private(set)',
                            $property->asPropertyFQSENString(),
                            $property->getContext()->getFile(),
                            $property->getContext()->getLineNumberStart(),
                            $context->getFile(),
                            $context->getLineNumberStart()
                        ]
                    )
                );
            }
            if (
                $is_write
                && $property->isProtectedSet()
                && (
                    null === $accessing_class || $property->checkCanAccessProtectedElement($code_base, $accessing_class)
                )
            ) {
                throw new IssueException(
                    Issue::fromType(Issue::AccessSetPropertyWrongContext)(
                        $context->getFile(),
                        $context->getLineNumberStart(),
                        [
                            'protected(set)',
                            $property->asPropertyFQSENString(),
                            $property->getContext()->getFile(),
                            $property->getContext()->getLineNumberStart(),
                            $context->getFile(),
                            $context->getLineNumberStart()
                        ]
                    )
                );
            }

            // If we have a property, but it's inaccessible, emit
            // an issue
            if ($property->isPrivate()) {
                throw new IssueException(
                    Issue::fromType(Issue::AccessPropertyPrivate)(
                        $context->getFile(),
                        $context->getLineNumberStart(),
                        [$property->asPropertyFQSENString(), $property->getContext()->getFile(), $property->getContext()->getLineNumberStart() ],
                        $this->suggestGettersOrSetters($code_base, $context, $property, $is_known_assignment)
                    )
                );
            }
            if ($property->isProtected()) {
                if (self::isAccessToElementOfThis($node)) {
                    return $property;
                }
                throw new IssueException(
                    Issue::fromType(Issue::AccessPropertyProtected)(
                        $context->getFile(),
                        $context->getLineNumberStart(),
                        [$property->asPropertyFQSENString(), $property->getContext()->getFile(), $property->getContext()->getLineNumberStart() ],
                        $this->suggestGettersOrSetters($code_base, $context, $property, $is_known_assignment)
                    )
                );
            }
        }

        // Check to see if missing properties are allowed
        // or we're working with a class with dynamic
        // properties such as stdClass.
        if (!$is_static && (Config::getValue('allow_missing_properties')
            || $this->hasDynamicProperties($code_base))
        ) {
            $property = new Property(
                $context,
                $name,
                UnionType::empty(),
                0,
                $property_fqsen,
                UnionType::empty()
            );
            $property->setIsDynamicProperty(true);

            $this->addProperty($code_base, $property, None::instance());

            return $property;
        }

        throw new IssueException(
            Issue::fromType(Issue::UndeclaredProperty)(
                $context->getFile(),
                $context->getLineNumberStart(),
                [$this->fqsen . ($is_static ? '::$' : '->') . $name],
                IssueFixSuggester::suggestSimilarProperty($code_base, $context, $this, $name, $is_static)
            )
        );
    }

    private function suggestGettersOrSetters(CodeBase $code_base, Context $context, Property $property, bool $is_known_assignment): ?Suggestion
    {
        if ($is_known_assignment) {
            return $this->suggestSetters($code_base, $context, $property);
        } else {
            return $this->suggestGetters($code_base, $context, $property);
        }
    }

    private function suggestSetters(CodeBase $code_base, Context $context, Property $property): ?Suggestion
    {
        $getters = $this->getSettersMap($code_base)[$property->getName()] ?? [];
        if (!$getters) {
            return null;
        }
        $suggestions = [];
        $class_fqsen_in_current_scope = IssueFixSuggester::maybeGetClassInCurrentScope($context);
        foreach ($getters as $method) {
            if ($method->isAccessibleFromClass($code_base, $class_fqsen_in_current_scope)) {
                $suggestions[] = $method->getRepresentationForIssue();
            }
        }
        if (!$suggestions) {
            return null;
        }
        \sort($suggestions, \SORT_STRING);
        return Suggestion::fromString('Did you mean ' . \implode(' or ', $suggestions));
    }

    /**
     * @return array<string,list<Method>> maps property names to setters for that property
     */
    private function getSettersMap(CodeBase $code_base): array
    {
        return $this->memoize(
            __METHOD__,
            /**
             * @return array<string,list<Method>> maps property names to setters for that property (both instance and static properties)
             */
            function () use ($code_base): array {
                if ($this->isPHPInternal()) {
                    return [];
                }
                $setters = [];
                foreach ($this->getMethodEntryMap($code_base) as $lowercase_name => $entry) {
                    // A lazily inherited method (see LazyInheritedMethods) is checked on its template (the node and parameters
                    // are those of the copy), and created only if it is a setter.
                    $method = $entry instanceof Method ? $entry : $entry->registry->templateOf($entry, (string)$lowercase_name);
                    if ($method->isStatic()) {
                        continue;
                    }
                    if ($method->getNumberOfParameters() === 0) {
                        continue;
                    }
                    $node = $method->getNode()->children['stmts'] ?? null;
                    if (!$node instanceof Node) {
                        continue;
                    }
                    $first_parameter = $method->getParameterList()[0] ?? null;
                    if (!$first_parameter) {
                        // func_get
                        continue;
                    }
                    $fetched_property_name = self::computeSetPropertyName($node, $first_parameter->getName());
                    if (is_string($fetched_property_name)) {
                        $setters[$fetched_property_name][] = $entry instanceof Method ? $entry : $entry->registry->materialize($entry->class_map, (string)$lowercase_name, $entry, 'getters');
                    }
                }
                return $setters;
            }
        );
    }

    private function suggestGetters(CodeBase $code_base, Context $context, Property $property): ?Suggestion
    {
        $getters = $this->getGettersMap($code_base)[$property->getName()] ?? [];
        if (!$getters) {
            return null;
        }
        $suggestions = [];
        $class_fqsen_in_current_scope = IssueFixSuggester::maybeGetClassInCurrentScope($context);
        foreach ($getters as $method) {
            if ($method->isAccessibleFromClass($code_base, $class_fqsen_in_current_scope)) {
                $suggestions[] = $method->getRepresentationForIssue();
            }
        }
        if (!$suggestions) {
            return null;
        }
        return Suggestion::fromString('Did you mean ' . \implode(' or ', $suggestions));
    }

    /**
     * @return array<string,list<Method>> maps property names to getters for that property
     */
    public function getGettersMap(CodeBase $code_base): array
    {
        if ($this->isInterface()) {
            return [];
        }
        return $this->memoize(
            __METHOD__,
            /**
             * @return array<string,list<Method>> maps property names to getters for that property (for instance properties)
             */
            function () use ($code_base): array {
                if ($this->isPHPInternal()) {
                    return [];
                }

                // Hydrate the class so that getters from ancestor classes will also be accessible
                $this->hydrate($code_base);
                $getters = [];
                foreach ($this->getMethodEntryMap($code_base) as $lowercase_name => $entry) {
                    // A lazily inherited method (see LazyInheritedMethods) is checked on its template (the node is that of the copy),
                    // and created only if it is a getter.
                    $method = $entry instanceof Method ? $entry : $entry->registry->templateOf($entry, (string)$lowercase_name);
                    if ($method->isStatic()) {
                        // TODO support static getters for static properties
                        continue;
                    }
                    $node = $method->getNode()->children['stmts'] ?? null;
                    if (!$node instanceof Node) {
                        continue;
                    }
                    $fetched_property_name = self::computeFetchedPropertyName($node);
                    if (is_string($fetched_property_name)) {
                        $getters[$fetched_property_name][] = $entry instanceof Method ? $entry : $entry->registry->materialize($entry->class_map, (string)$lowercase_name, $entry, 'getters');
                    }
                }
                return $getters;
            }
        );
    }

    private static function computeFetchedPropertyName(Node $node): ?string
    {
        if (count($node->children) !== 1) {
            return null;
        }
        $stmt = $node->children[0];
        if (!$stmt instanceof Node || $stmt->kind !== ast\AST_RETURN) {
            return null;
        }
        return self::getPropName($stmt->children['expr']);
    }

    /**
     * Returns the name of the instance property set to the parameter with name $expected_parameter_name, if this is a setter
     */
    private static function computeSetPropertyName(Node $node, string $expected_parameter_name): ?string
    {
        if (count($node->children) !== 1) {
            return null;
        }
        $stmt = $node->children[0];
        if (!$stmt instanceof Node || $stmt->kind !== ast\AST_ASSIGN) {
            return null;
        }
        $prop_name = self::getPropName($stmt->children['var']);
        if (!is_string($prop_name)) {
            return null;
        }
        $expr = $stmt->children['expr'];
        if (!$expr instanceof Node || $expr->kind !== ast\AST_VAR) {
            return null;
        }
        if ($expr->children['name'] === $expected_parameter_name) {
            return $prop_name;
        }
        return null;
    }

    /**
     * @param Node|string|int|float|null $node
     */
    private static function getPropName(Node|float|int|null|string $node): ?string
    {
        if (!$node instanceof Node) {
            return null;
        }
        if ($node->kind !== ast\AST_PROP) {
            return null;
        }
        $obj = $node->children['expr'];
        if (!($obj instanceof Node && $obj->kind === ast\AST_VAR &&
                $obj->children['name'] === 'this')) {
            return null;
        }
        $prop = $node->children['prop'];
        return is_string($prop) ? $prop : null;
    }

    /**
     * Returns true if this is an access to a property or method of self/static/$this
     */
    public static function isAccessToElementOfThis(?Node $node): bool
    {
        if (!($node instanceof Node)) {
            return false;
        }
        $node = $node->children['expr'] ?? $node->children['class'];
        if (!($node instanceof Node)) {
            return false;
        }
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                return is_string($name) && $name === 'this';
            case ast\AST_CONST:
                $name = $node->children['name']->children['name'] ?? null;
                return is_string($name) && \strcasecmp($name, 'static') === 0;
            default:
                return false;
        }
    }

    /**
     * @return array<string,Property>
     * The list of properties on this class
     */
    public function getPropertyMap(CodeBase $code_base): array
    {
        return $code_base->getPropertyMapByFullyQualifiedClassName(
            $this->fqsen
        );
    }

    /**
     * @return bool whether this constant was declared by a trait (also for the copy of it in a class using the trait)
     */
    private static function isConstantOfTrait(CodeBase $code_base, ClassConstant $constant): bool
    {
        // NOTE: The defining FQSEN of the copy of a protected or private constant is the class using the trait,
        // so the FQSEN of the original declaration is used.
        $class_fqsen = $constant->getRealDefiningFQSEN()->getFullyQualifiedClassName();
        return $code_base->hasClassWithFQSEN($class_fqsen) && $code_base->getClassByFQSEN($class_fqsen)->isTrait();
    }

    /**
     * Inherit a class constant from an ancestor class
     */
    public function inheritConstant(
        CodeBase $code_base,
        ClassConstant $constant
    ): void {
        $constant_fqsen = FullyQualifiedClassConstantName::make(
            $this->fqsen,
            $constant->getName()
        );

        if ($code_base->hasClassConstantWithFQSEN($constant_fqsen)) {
            // If the constant with that name already exists, mark it as an override.
            $overriding_constant = $code_base->getClassConstantByFQSEN($constant_fqsen);
            $overriding_constant->setIsOverride(true);
            $this->checkConstantCompatibility(
                $code_base,
                $constant,
                $code_base->getClassConstantByFQSEN(
                    $constant_fqsen
                )
            );
            return;
        }
        // Warn if inheriting a class constant declared as @abstract without overriding it.
        // Optionally, could check if other interfaces declared class constants with the same value, but low priority.
        if ($constant->isPHPDocAbstract() && !$constant->isPrivate() && !$this->isAbstract() && $this->isClass()) {
            Issue::maybeEmit(
                $code_base,
                $this->getContext(),
                Issue::CommentAbstractOnInheritedConstant,
                $this->getContext()->getLineNumberStart(),
                $this->fqsen,
                $constant->getRealDefiningFQSEN(),
                $constant->getContext()->getFile(),
                $constant->getContext()->getLineNumberStart(),
                '@abstract'
            );
        }
        if ($constant->getClass($code_base)->isTrait()) {
            $constant = $constant->createUseAlias($this);
        } elseif ($constant->getFQSEN() !== $constant_fqsen) {
            // Update the FQSEN if it's not associated with this
            // class yet (always true)
            $constant = clone($constant);
            $constant->setFQSEN($constant_fqsen);
        }

        $code_base->addClassConstant($constant);
    }

    private function checkConstantCompatibility(
        CodeBase $code_base,
        ClassConstant $inherited_constant,
        ClassConstant $overriding_constant
    ): void {
        if ($inherited_constant->isFinal() && $inherited_constant->getRealDefiningFQSEN() !== $overriding_constant->getRealDefiningFQSEN()) {
            $issue_context = $this->getContextForOverridingConstantIssue($overriding_constant);
            Issue::maybeEmit(
                $code_base,
                $issue_context,
                Issue::AccessOverridesFinalConstant,
                $issue_context->getLineNumberStart(),
                $overriding_constant->getDefiningFQSEN(),
                $inherited_constant->getDefiningFQSEN(),
                $inherited_constant->getContext()->getFile(),
                $inherited_constant->getContext()->getLineNumberStart()
            );
        }
        // Traits don't have constants, thankfully, so the logic is simple.
        // FIXME now they do
        if ($inherited_constant->isStrictlyMoreVisibleThan($overriding_constant)) {
            $issue_context = $this->getContextForOverridingConstantIssue($overriding_constant);
            if ($inherited_constant->isPHPInternal()) {
                if (!$overriding_constant->checkHasSuppressIssueAndIncrementCount(Issue::ConstantAccessSignatureMismatchInternal)) {
                    Issue::maybeEmit(
                        $code_base,
                        $issue_context,
                        Issue::ConstantAccessSignatureMismatchInternal,
                        $issue_context->getLineNumberStart(),
                        $overriding_constant->asVisibilityAndFQSENString(),
                        $inherited_constant->asVisibilityAndFQSENString()
                    );
                }
            } else {
                if (!$overriding_constant->checkHasSuppressIssueAndIncrementCount(Issue::ConstantAccessSignatureMismatchInternal)) {
                    Issue::maybeEmit(
                        $code_base,
                        $issue_context,
                        Issue::ConstantAccessSignatureMismatch,
                        $issue_context->getLineNumberStart(),
                        $overriding_constant->asVisibilityAndFQSENString(),
                        $inherited_constant->asVisibilityAndFQSENString(),
                        $inherited_constant->getFileRef()->getFile(),
                        $inherited_constant->getFileRef()->getLineNumberStart()
                    );
                }
            }
        }
    }

    /**
     * Returns the context in which to report an issue with $overriding_constant, a constant of this class
     * that overrides an inherited constant.
     *
     * The copy of a constant imported from a trait has the context of its declaration in the trait,
     * so issues with it are reported at the declaration of this class, in the scope of this class:
     * they are reported in the file of this class and can be suppressed there.
     */
    private function getContextForOverridingConstantIssue(ClassConstant $overriding_constant): Context
    {
        if ($overriding_constant->getFQSEN() === $overriding_constant->getRealDefiningFQSEN()) {
            return $overriding_constant->getContext();
        }
        return $this->getContext()->withScope($this->getInternalScope());
    }

    /**
     * Add an enum case (this is a specialization of a class constant)
     */
    public function addEnumCase(CodeBase $code_base, EnumCase $enum_case): void
    {
        $this->addConstant($code_base, $enum_case);

        // TODO need to update minimum enum version to get enum's declared type
        $value = $enum_case->getNodeForValue();
        $name = $enum_case->getName();
        if (($value !== null) !== ($this->enum_type !== null)) {
            if ($this->enum_type) {
                Issue::maybeEmit(
                    $code_base,
                    $enum_case->getContext(),
                    Issue::SyntaxEnumCaseExpectedValue,
                    $enum_case->getContext()->getLineNumberStart(),
                    $name,
                    $this->getRepresentationForIssue(),
                    $this->enum_type
                );
            } else {
                Issue::maybeEmit(
                    $code_base,
                    $enum_case->getContext(),
                    Issue::SyntaxEnumCaseUnexpectedValue,
                    $enum_case->getContext()->getLineNumberStart(),
                    $name,
                    $this->getRepresentationForIssue()
                );
            }
        }
        if ($value !== null) {
            if ($value instanceof Node) {
                // TODO: Phan has a limit on how long of a string it will evaluate.
                // The default max_literal_string_type_length config settings will cause problems for case values longer than 200 bytes, which are hopefully rare
                $value = UnionTypeVisitor::unionTypeFromNode($code_base, $this->getContext(), $value)->asSingleScalarValueOrNullOrSelf();
            }
            if (is_int($value) || is_string($value)) {
                $enum_case->setEnumCaseValue($value);
                $old_name = $this->enum_case_map[$value] ?? null;
                if (is_string($old_name)) {
                    $old_enum_case_fqsen = FullyQualifiedClassConstantName::make($this->fqsen, $old_name);
                    $old_enum_case = $code_base->getClassConstantByFQSEN($old_enum_case_fqsen);
                    Issue::maybeEmit(
                        $code_base,
                        $enum_case->getContext(),
                        Issue::ReusedEnumCaseValue,
                        $enum_case->getContext()->getLineNumberStart(),
                        $name,
                        ASTReverter::toShortString($value),
                        $old_name,
                        $old_enum_case->getFileRef()->getFile(),
                        $old_enum_case->getFileRef()->getLineNumberStart()
                    );
                    return;
                }
                $this->enum_case_map[$value] = $name;
            } else {
                $this->enum_case_map_unknown[] = $name;
            }
            if ($this->enum_type !== null) {
                $actual_case_type = $value instanceof UnionType ? $value : Type::fromObject($value)->asPHPDocUnionType();
                if (!$actual_case_type->canStrictCastToUnionType($code_base, $this->enum_type)) {
                    Issue::maybeEmit(
                        $code_base,
                        $enum_case->getContext(),
                        Issue::TypeUnexpectedEnumCaseType,
                        $enum_case->getContext()->getLineNumberStart(),
                        $name,
                        $actual_case_type,
                        $this->enum_type
                    );
                }
            }
        } else {
            $this->enum_case_list[] = $name;
        }
    }

    /**
     * Add a class constant
     */
    public function addConstant(
        CodeBase $code_base,
        ClassConstant $constant
    ): void {
        $constant_fqsen = FullyQualifiedClassConstantName::make(
            $this->fqsen,
            $constant->getName()
        );

        // Update the FQSEN if it's not associated with this
        // class yet
        if ($constant->getFQSEN() !== $constant_fqsen) {
            $constant = clone($constant);
            $constant->setFQSEN($constant_fqsen);
        }

        $code_base->addClassConstant($constant);
    }

    /**
     * @return bool
     * True if a constant with the given name is defined
     * on this class.
     */
    public function hasConstantWithName(
        CodeBase $code_base,
        string $name
    ): bool {
        if ($code_base->hasClassConstantWithFQSEN(
            FullyQualifiedClassConstantName::make(
                $this->fqsen,
                $name
            )
        )) {
            return true;
        }
        if (!$this->hydrateConstantsIndicatingFirstTime($code_base)) {
            return false;
        }
        return $code_base->hasClassConstantWithFQSEN(
            FullyQualifiedClassConstantName::make(
                $this->fqsen,
                $name
            )
        );
    }

    /**
     * @param CodeBase $code_base
     * A reference to the entire code base in which the
     * property exists.
     *
     * @param string $name
     * The name of the class constant
     *
     * @param Context $context
     * The context of the caller requesting the property
     *
     * @return ClassConstant
     * A constant with the given name
     *
     * @throws IssueException
     * An exception may be thrown if the caller does not
     * have access to the given property from the given
     * context
     */
    public function getConstantByNameInContext(
        CodeBase $code_base,
        string $name,
        Context $context
    ): ClassConstant {

        $constant_fqsen = FullyQualifiedClassConstantName::make(
            $this->fqsen,
            $name
        );

        if (!$code_base->hasClassConstantWithFQSEN($constant_fqsen)) {
            throw new IssueException(
                Issue::fromType(Issue::UndeclaredConstantOfClass)(
                    $context->getFile(),
                    $context->getLineNumberStart(),
                    [
                        $this->fqsen . '::' . $constant_fqsen
                    ],
                    IssueFixSuggester::suggestSimilarClassConstant($code_base, $context, $constant_fqsen)
                )
            );
        }

        $constant = $code_base->getClassConstantByFQSEN($constant_fqsen);

        if ($constant->isPublic() && !$this->isTrait()) {
            // Most constants are public and declared outside of traits, check that after checking if the declaring class was a trait
            return $constant;
        }

        $accessing_class = $context->getClassFQSENOrNull();
        if ($accessing_class && $constant->isAccessibleFromClass($code_base, $accessing_class)) {
            return $constant;
        }
        // Visibility checks for private/protected class constants:
        if ($this->isTrait()) {
            throw new IssueException(
                Issue::fromType(Issue::AccessClassConstantOfTraitDirectly)(
                    $context->getFile(),
                    $context->getLineNumberStart(),
                    [
                        $constant_fqsen,
                        $this->fqsen,
                        $constant->getContext()->getFile(),
                        $constant->getContext()->getLineNumberStart()
                    ]
                )
            );
        }

        if ($constant->isPrivate()) {
            // This is attempting to access a private constant from outside of the class
            throw new IssueException(
                Issue::fromType(Issue::AccessClassConstantPrivate)(
                    $context->getFile(),
                    $context->getLineNumberStart(),
                    [
                        $constant_fqsen,
                        $constant->getContext()->getFile(),
                        $constant->getContext()->getLineNumberStart()
                    ]
                )
            );
        }

        // We now know that $constant is a protected constant
        throw new IssueException(
            Issue::fromType(Issue::AccessClassConstantProtected)(
                $context->getFile(),
                $context->getLineNumberStart(),
                [
                    $constant_fqsen,
                    $constant->getContext()->getFile(),
                    $constant->getContext()->getLineNumberStart()
                ]
            )
        );
    }

    /**
     * @return array<string,ClassConstant>
     * The constants associated with this class
     */
    public function getConstantMap(CodeBase $code_base): array
    {
        return $code_base->getClassConstantMapByFullyQualifiedClassName(
            $this->fqsen
        );
    }

    /**
     * Add a method to this class
     *
     * @param CodeBase $code_base
     * A reference to the code base in which the ancestor exists
     *
     * @param Method $method
     * The method to copy onto this class
     *
     * @param Option<Type> $type_option
     * A possibly defined type used to define template
     * parameter types when importing the method
     *
     * @param ?array<string,UnionType> $template_parameter_type_map
     * If non-null, the result of `$type_option->get()->getTemplateParameterTypeMap($code_base)`.
     * If null and that is needed, it is computed and stored here,
     * so that callers adding several methods with the same $type_option compute it once.
     *
     * @param bool $replace_copy
     * If true, $method (a copy for a `@mixin` of this class) replaces an existing copy for `@mixin` or `@require-*`
     * that this class inherited.
     */
    public function addMethod(
        CodeBase $code_base,
        Method $method,
        Option $type_option,
        ?array &$template_parameter_type_map = null,
        bool $replace_copy = false
    ): void {
        $method_fqsen = FullyQualifiedMethodName::make(
            $this->fqsen,
            $method->getName(),
            $method->getFQSEN()->getAlternateId()
        );

        $is_override = $code_base->hasMethodWithFQSEN($method_fqsen);
        // Don't overwrite overridden methods with
        // parent methods
        if ($is_override) {
            // Note that we're overriding something
            // (but only do this if it's abstract)
            // TODO: Consider all permutations of abstract and real methods on classes, interfaces, and traits.
            $existing_method =
                $code_base->getMethodByFQSEN($method_fqsen);
            // A copy made for `@mixin` or `@require-extends`/`@require-implements` (see importMixin()) only stands for
            // a method that the class gets elsewhere (or forwards to with __call()): a real declaration of this class
            // or inherited by this class takes precedence, whichever is inherited first.
            $existing_is_copy = ($existing_method->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION) !== 0;
            $method_is_copy = ($method->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION) !== 0;
            if ($method_is_copy && !$existing_is_copy) {
                if (($method->getPhanFlags() & Flags::IS_FROM_MIXIN) && $existing_method->getRealDefiningFQSEN() === $method_fqsen) {
                    // A method declared in this class overrides the `@mixin` method of a parent class or trait,
                    // and its signature is checked against it as for an `@method` tag.
                    $existing_method->setIsOverride(true);
                }
                return;
            }
            if ($existing_is_copy && (!$method_is_copy || $replace_copy)) {
                // Replace the copy with the real declaration (or with the copy for a `@mixin` of this class)
                $is_override = false;
            } else {
                if ($existing_method->getRealDefiningFQSEN() === $method->getRealDefiningFQSEN()) {
                    return;
                }
                $existing_method_defining_fqsen = $existing_method->getDefiningFQSEN();
                // Note: For private/protected methods, the defining FQSEN is set to the FQSEN of the inheriting class.
                // So, when multiple traits are inherited, they may have identical defining FQSENs, but some may be abstract, and others may be implemented.
                if ($method->getDefiningFQSEN() === $existing_method_defining_fqsen) {
                    if ($method->isAbstract() === $existing_method->isAbstract()) {
                        return;
                    }
                }

                if ($existing_method->getRealDefiningFQSEN() === $method_fqsen || $method->isAbstract() || !$existing_method->isAbstract() || $existing_method->isNewConstructor()) {
                    // TODO: What if both of these are abstract, and those get combined into an abstract class?
                    //       Should phan check compatibility of the abstract methods it inherits?
                    $existing_method->setIsOverride(true);
                    // TODO: What happens for protected methods and traits with getDefiningFQSEN
                    self::markMethodAsOverridden($code_base, $method->getDefiningFQSEN(), $method_fqsen);

                    // Don't add the method since it was already added
                    return;
                } elseif ($method->getRealDefiningFQSEN() === $method_fqsen) {
                    $method->setIsOverride(true);
                    // TODO: What happens for traits with getDefiningFQSEN
                    self::markMethodAsOverridden($code_base, $existing_method->getDefiningFQSEN(), $method_fqsen);
                }
            }
        }

        if ($method->getFQSEN() !== $method_fqsen) {
            $original_method = $method;

            // If we have a parent type defined, map the method's
            // return type and parameter types through it
            if ($type_option->isDefined()) {
                $method = $method->cloneWithTemplateParameterTypeMap(
                    $template_parameter_type_map ??= $type_option->get()->getTemplateParameterTypeMap($code_base)
                );
            } else {
                $method = clone($method);
            }

            $method->setFQSEN($method_fqsen);
            // `self` in the signature of a method of a trait is the class that uses the trait (this class).
            // A method inherited from a parent class keeps what `self` is there.
            $original_class_fqsen = $original_method->getFQSEN()->getFullyQualifiedClassName();
            if (!$this->isTrait() && $code_base->hasClassWithFQSEN($original_class_fqsen) && $code_base->getClassByFQSEN($original_class_fqsen)->isTrait()) {
                $method->setSelfClassFQSEN($this->fqsen);
            }
            // When we inherit it from the ancestor class, it may be an override in the ancestor class,
            // but that doesn't imply it's an override in *this* class.
            $method->setIsOverride($is_override);
            $method->setIsOverriddenByAnother(false);

            // Make inferred return type for a method affect inherited methods
            $method->ensureClonesReturnType($original_method);
            if ($template_parameter_type_map && $method->getReturnTypeLink()) {
                $method->addReturnTypeLinkTemplateParameterTypeMap($template_parameter_type_map);
            }
            // Analysis\CloneReplay may replay the declaration analysis of $original_method for this clone
            $method->setCloneSource($original_method);
        }
        if ($method->hasYield()) {
            // There's no phpdoc standard for template types of Generators at the moment.
            $new_type = UnionType::fromFullyQualifiedRealString('\\Generator');
            if (!$new_type->canCastToUnionType($method->getUnionType(), $code_base)) {
                $method->setUnionType($new_type);
            }
        }

        // Methods defined on interfaces are always abstract, but don't have that flag set.
        // NOTE: __construct is special for the following reasons:
        // 1. We automatically add __construct to class-like definitions (Not sure why it's done for interfaces)
        // 2. If it's abstract, then PHP would enforce that signatures are compatible
        // A copy for `@mixin` or `@require-*` (see importMixin()) keeps what it has: the object gets the implementation elsewhere.
        if ($this->isInterface() && !$method->isNewConstructor() && !($method->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION)) {
            $method->setFlags(Flags::bitVectorWithState($method->getFlags(), \ast\flags\MODIFIER_ABSTRACT, true));
        }

        if ($this->hasNoNamedArguments()) {
            // Add another check for trait inheritance, method inheritance, etc.
            $method->setHasNoNamedArguments();
        }

        if ($is_override) {
            $method->setIsOverride(true);
        }

        $code_base->addMethod($method);
    }

    /**
     * @param array<string,UnionType> $template_parameter_type_map the types the template types of this class are instantiated with
     * @param ?array<string,true> $visited the instantiated ancestor types already searched (`\I<int>`): the ancestors of an
     * interface or class reached through several paths (a diamond) are searched once per instantiation, not once per path.
     * @return ?Type the type of the ancestor $ancestor_fqsen of this class with the template parameter types it is instantiated with:
     * `@extends Ancestor<string>` or `@implements Ancestor<string>` on this class, or on a parent class or interface of this class
     * with the template types of that class mapped (`@extends Parent<string>` on this class and `@implements Ancestor<T>` on Parent).
     * null if $ancestor_fqsen is not found among the ancestors of this class.
     * @param bool $only_through_user_defined_classes if true, the ancestors of internal classes are not searched
     * (e.g. `Iterator<int, TObject>` of `SplObjectStorage`, whose methods a subclass may override with other types)
     */
    public function getInstantiatedAncestorType(
        CodeBase $code_base,
        FullyQualifiedClassName $ancestor_fqsen,
        array $template_parameter_type_map,
        ?array &$visited = null,
        bool $only_through_user_defined_classes = false,
        bool $missing_as_bound = false
    ): ?Type {
        $visited ??= [];
        if (\count($visited) > 1000) {
            // Invalid code: a cycle of generic class declarations instantiating each other.
            return null;
        }
        $types = [];
        $parent_type_option = $this->getParentTypeOption();
        if ($parent_type_option->isDefined()) {
            $types[] = $parent_type_option->get();
        }
        foreach ($this->interface_fqsen_list as $interface_fqsen) {
            $interface_type_option = $this->getInterfaceType($interface_fqsen);
            $types[] = $interface_type_option->isDefined() ? $interface_type_option->get() : $interface_fqsen->asType();
        }
        $ancestors = [];
        foreach ($types as $type) {
            if ($template_parameter_type_map) {
                // The template types of this class in `@extends Parent<T>` are the types $class is instantiated with.
                foreach ($type->withTemplateParameterTypeMap($template_parameter_type_map)->getTypeSet() as $mapped_type) {
                    $type = $mapped_type;
                    break;
                }
            }
            $fqsen = FullyQualifiedClassName::fromType($type);
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                continue;
            }
            // The class, also for a class alias (enable_class_alias_support) in `@extends Alias<int>`.
            $ancestor_class = $code_base->getClassByFQSEN($fqsen);
            if ($ancestor_class->getFQSEN() === $ancestor_fqsen) {
                // Usually the parent class or an interface of this class itself.
                return $type;
            }
            if ($only_through_user_defined_classes && $ancestor_class->isPHPInternal()) {
                continue;
            }
            $ancestors[] = [$type, $ancestor_class];
        }
        foreach ($ancestors as [$type, $ancestor_class]) {
            $key = $type->__toString();
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;
            $ancestor_type = $ancestor_class->getInstantiatedAncestorType(
                $code_base,
                $ancestor_fqsen,
                $missing_as_bound ? $type->getTemplateParameterTypeMapWithBounds($code_base) : $type->getTemplateParameterTypeMap($code_base),
                $visited,
                $only_through_user_defined_classes,
                $missing_as_bound
            );
            if ($ancestor_type) {
                return $ancestor_type;
            }
        }
        return null;
    }

    /**
     * @param bool $is_direct_invocation @phan-mandatory-param
     * @return bool
     * True if this class has a method with the given name
     */
    public function hasMethodWithName(
        CodeBase $code_base,
        string $name,
        bool $is_direct_invocation = false
    ): bool {
        // All classes have a constructor even if it hasn't
        // been declared yet
        if (!$is_direct_invocation && ('__construct' === \strtolower($name) && !$this->isTrait())) {
            return true;
        }

        $method_fqsen = FullyQualifiedMethodName::make(
            $this->fqsen,
            $name
        );

        if ($code_base->hasMethodWithFQSEN($method_fqsen)) {
            return true;
        }
        if (!$this->hydrateIndicatingFirstTime($code_base)) {
            return false;
        }
        return $code_base->hasMethodWithFQSEN($method_fqsen);
    }

    /**
     * @return Method
     * The method with the given name
     *
     * @throws CodeBaseException if the method (or a placeholder) could not be found (or created)
     */
    public function getMethodByName(
        CodeBase $code_base,
        string $name
    ): Method {
        $method_fqsen = FullyQualifiedMethodName::make(
            $this->fqsen,
            $name
        );

        if (!$code_base->hasMethodWithFQSEN($method_fqsen)) {
            if ('__construct' === $name) {
                // Create a default constructor if it's requested
                // but doesn't exist yet
                $default_constructor = Method::defaultConstructorForClass($this);

                $this->addMethod($code_base, $default_constructor, $this->getParentTypeOption());

                return $default_constructor;
            }

            throw new CodeBaseException(
                $method_fqsen,
                "Method with name $name does not exist for class {$this->fqsen}."
            );
        }

        return $code_base->getMethodByFQSEN($method_fqsen);
    }

    /**
     * @return array<string,Method>
     * A list of methods on this class
     */
    public function getMethodMap(CodeBase $code_base): array
    {
        return $code_base->getMethodMapByFullyQualifiedClassName(
            $this->fqsen
        );
    }

    /**
     * Returns the entries of the methods of this class, by lowercase name (including any alternate id suffix).
     *
     * An entry is a Method, or an InheritedMethodLink for an inherited method whose copy is created on the first lookup
     * by name (lazy_inherited_methods, see LazyInheritedMethods); this accessor never creates those copies.
     *
     * @return array<string,Method|InheritedMethodLink>
     * @internal
     */
    public function getMethodEntryMap(CodeBase $code_base): array
    {
        return $code_base->getMethodEntryMapByFullyQualifiedClassName(
            $this->fqsen
        );
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__call' method
     */
    public function hasCallMethod(CodeBase $code_base): bool
    {
        return $this->hasMethodWithName($code_base, '__call', true);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__call' method,
     * and (at)phan-forbid-undeclared-magic-methods doesn't exist on this class or ancestors
     */
    public function allowsCallingUndeclaredInstanceMethod(CodeBase $code_base): bool
    {
        return $this->hasCallMethod($code_base) &&
            !$this->getForbidUndeclaredMagicMethods($code_base);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return Method
     * The magic `__call` method
     */
    public function getCallMethod(CodeBase $code_base): Method
    {
        return self::makeCallMethodCloneForCaller($this->getMethodByName($code_base, '__call'));
    }

    private static function makeCallMethodCloneForCaller(Method $method): Method
    {
        $clone = new Method(
            $method->getContext(),
            $method->getName(),
            $method->getUnionType(),
            $method->getFlags(),
            $method->getFQSEN(),
            [
                new VariadicParameter($method->getContext(), 'args', UnionType::empty(), 0)
            ]
        );
        $clone->setPhanFlags($method->getPhanFlags());
        return $clone;
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__callStatic' method
     */
    public function hasCallStaticMethod(CodeBase $code_base): bool
    {
        return $this->hasMethodWithName($code_base, '__callStatic', true);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__callStatic' method,
     * and (at)phan-forbid-undeclared-magic-methods doesn't exist on this class or ancestors.
     */
    public function allowsCallingUndeclaredStaticMethod(CodeBase $code_base): bool
    {
        return $this->hasCallStaticMethod($code_base) &&
            !$this->getForbidUndeclaredMagicMethods($code_base);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return Method
     * The magic `__callStatic` method
     */
    public function getCallStaticMethod(CodeBase $code_base): Method
    {
        return self::makeCallMethodCloneForCaller($this->getMethodByName($code_base, '__callStatic'));
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__get' method
     */
    public function hasGetMethod(CodeBase $code_base): bool
    {
        return $this->hasMethodWithName($code_base, '__get', true);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__set' method
     */
    public function hasSetMethod(CodeBase $code_base): bool
    {
        return $this->hasMethodWithName($code_base, '__set', true);
    }

    /**
     * @return ?string the name of the method of the trait $trait_fqsen that this class takes under the name $alias_name (`as`), or null
     */
    public function getTraitAliasSourceName(FullyQualifiedClassName $trait_fqsen, string $alias_name): ?string
    {
        $adaptations = $this->trait_adaptations_map[\strtolower($trait_fqsen->__toString())] ?? null;
        if ($adaptations === null) {
            return null;
        }
        foreach ($adaptations->alias_methods as $name => $source) {
            if (\strcasecmp((string)$name, $alias_name) === 0) {
                return $source->getSourceMethodName();
            }
        }
        return null;
    }

    /**
     * @return bool true if this class leaves out the method $method_name of the trait $trait_fqsen (`insteadof`)
     */
    public function isTraitMethodHidden(FullyQualifiedClassName $trait_fqsen, string $method_name): bool
    {
        $adaptations = $this->trait_adaptations_map[\strtolower($trait_fqsen->__toString())] ?? null;
        return $adaptations !== null && isset($adaptations->hidden_methods[\strtolower($method_name)]);
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return bool
     * True if this class has a magic '__get' or '__set'
     * method
     * @suppress PhanUnreferencedPublicMethod
     */
    public function hasGetOrSetMethod(CodeBase $code_base): bool
    {
        return (
            $this->hasGetMethod($code_base)
            || $this->hasSetMethod($code_base)
        );
    }

    public function addTraitFQSEN(FullyQualifiedClassName $fqsen, int $lineno = 0): void
    {
        $this->trait_fqsen_lineno[count($this->trait_fqsen_list)] = $lineno;
        $this->trait_fqsen_list[] = $fqsen;

        // Add the trait to the union type of this class
        $this->addAdditionalType($fqsen->asType());
    }

    public function addTraitAdaptations(TraitAdaptations $trait_adaptations): void
    {
        $key = \strtolower($trait_adaptations->getTraitFQSEN()->__toString());
        $old_adaptations = $this->trait_adaptations_map[$key] ?? null;
        if ($old_adaptations) {
            $old_adaptations->alias_methods += $trait_adaptations->alias_methods;
            $old_adaptations->hidden_methods += $trait_adaptations->hidden_methods;
            $old_adaptations->alias_methods_without_source_trait += $trait_adaptations->alias_methods_without_source_trait;
        } else {
            $this->trait_adaptations_map[$key] = $trait_adaptations;
        }
    }

    /**
     * @return list<FullyQualifiedClassName>
     * A list of FQSENs for included traits
     */
    public function getTraitFQSENList(): array
    {
        return $this->trait_fqsen_list;
    }

    /**
     * True if this class calls its parent constructor
     */
    public function isParentConstructorCalled(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_PARENT_CONSTRUCTOR_CALLED);
    }

    public function setIsParentConstructorCalled(
        bool $is_parent_constructor_called
    ): void {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::IS_PARENT_CONSTRUCTOR_CALLED,
            $is_parent_constructor_called
        ));
    }

    /**
     * Check if this class or its ancestors forbids undeclared magic properties.
     */
    public function getForbidUndeclaredMagicProperties(CodeBase $code_base): bool
    {
        return $this->hasFlagsRecursive($code_base, Flags::CLASS_FORBID_UNDECLARED_MAGIC_PROPERTIES);
    }

    /**
     * Set whether undeclared magic properties are forbidden
     * (properties accessed through __get or __set, with no (at)property annotation on parent class)
     * @param bool $forbid_undeclared_dynamic_properties - set to true to forbid.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function setForbidUndeclaredMagicProperties(
        bool $forbid_undeclared_dynamic_properties
    ): void {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::CLASS_FORBID_UNDECLARED_MAGIC_PROPERTIES,
            $forbid_undeclared_dynamic_properties
        ));
    }

    /**
     * Check if this class or its ancestors forbids undeclared magic methods.
     */
    public function getForbidUndeclaredMagicMethods(CodeBase $code_base): bool
    {
        return $this->hasFlagsRecursive($code_base, Flags::CLASS_FORBID_UNDECLARED_MAGIC_METHODS);
    }

    /**
     * Set whether undeclared magic methods are forbidden
     * (methods accessed through __call or __callStatic, with no (at)method annotation on class)
     * @param bool $forbid_undeclared_magic_methods - set to true to forbid.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function setForbidUndeclaredMagicMethods(
        bool $forbid_undeclared_magic_methods
    ): void {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::CLASS_FORBID_UNDECLARED_MAGIC_METHODS,
            $forbid_undeclared_magic_methods
        ));
    }

    /**
     * Returns whether this class is `(at)immutable` in phpdoc
     *
     * This will warn if instance properties of instances of the class will not change after the object is constructed.
     * - Methods of (at)immutable classes may change external state (e.g. perform I/O, modify other objects)
     */
    public function isImmutable(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_READ_ONLY);
    }

    /**
     * Returns whether this class is `(at)pure`
     *
     * This will warn if instance properties of instances of the class will not change after the object is constructed.
     * - Methods of (at)immutable classes may change external state (e.g. perform I/O, modify other objects)
     */
    public function isPure(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_SIDE_EFFECT_FREE);
    }

    /**
     * @return bool
     * True if this class has dynamic properties. (e.g. stdClass)
     */
    public function hasDynamicProperties(CodeBase $code_base): bool
    {
        foreach($this->attribute_list as $attr) {
            if ((string)$attr === '\AllowDynamicProperties') {
                return true;
            }
        }
        return $this->hasFlagsRecursive($code_base, Flags::CLASS_HAS_DYNAMIC_PROPERTIES);
    }

    private function hasFlagsRecursive(CodeBase $code_base, int $flags): bool
    {
        $current = $this;
        $checked = [];
        while (true) {
            if ($current->getPhanFlagsHasState($flags)) {
                return true;
            }
            if (!$current->hasParentType() || !$code_base->hasClassWithFQSEN($current->getParentClassFQSEN())) {
                return false;
            }
            $checked[$current->getFQSEN()->__toString()] = true;
            $current = $current->getParentClass($code_base);
            if (\array_key_exists($current->getFQSEN()->__toString(), $checked)) {
                // Prevent infinite recursion.
                return false;
            }
        }
    }

    public function setHasDynamicProperties(
        bool $has_dynamic_properties
    ): void {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::CLASS_HAS_DYNAMIC_PROPERTIES,
            $has_dynamic_properties
        ));
    }

    /**
     * @return bool
     * True if this is a final class
     */
    public function isFinal(): bool
    {
        return $this->getFlagsHasState(\ast\flags\CLASS_FINAL);
    }

    /**
     * @return bool
     * True if this is an abstract class
     */
    public function isAbstract(): bool
    {
        return $this->getFlagsHasState(\ast\flags\CLASS_ABSTRACT);
    }

    /**
     * @return bool
     * True if this is a php 8.1 enum
     */
    public function isEnum(): bool
    {
        return $this->getFlagsHasState(\ast\flags\CLASS_ENUM);
    }

    /**
     * @return bool
     * True if this is a php 8.2 readonly class
     */
    public function isReadonly(): bool
    {
        return $this->getFlagsHasState(\ast\flags\CLASS_READONLY);
    }

    private const IMMUTABLE_CLASS_SET = [
        '\addressinfo' => true,
        '\closure' => true,
        '\curlhandle' => true,
        '\curlmultihandle' => true,
        '\curlsharehandle' => true,
        '\deflatecontext' => true,
        '\enchantbroker' => true,
        '\enchantdictionary' => true,
        '\fiber' => true,
        '\ftp\connection' => true,
        '\gdfont' => true,
        '\gdimage' => true,
        '\generator' => true,
        '\imap\connection' => true,
        '\inflatecontext' => true,
        '\ldap\connection' => true,
        '\ldap\resultentry' => true,
        '\ldap\result' => true,
        '\opensslasymmetrickey' => true,
        '\opensslcertificatesigningrequest' => true,
        '\opensslcertificate' => true,
        '\pgsql\connection' => true,
        '\pgsql\lob' => true,
        '\pgsql\result' => true,
        '\pspell\config' => true,
        '\pspell\dictionary' => true,
        '\shmop' => true,
        '\socket' => true,
        '\sysvmessagequeue' => true,
        '\sysvsemaphore' => true,
        '\sysvsharedmemory' => true,
        '\weakmap' => true,
        '\weakreference' => true,
        '\xmlparser' => true,
    ];

    private const READONLY_CLASS_FLAGS = ast\flags\CLASS_ENUM | ast\flags\CLASS_READONLY;

    /**
     * @return bool
     * True if this is an object with immutable properties such as an enum or closure
     * (for non-enums, this corresponds loosely to `ZEND_ACC_NO_DYNAMIC_PROPERTIES` in php-src or PECLs,
     * which is typically set on classes with no accessible properties at all)
     */
    public function isImmutableAtRuntime(): bool
    {
        if ($this->getFlags() & self::READONLY_CLASS_FLAGS) {
            return true;
        }
        return array_key_exists(strtolower($this->fqsen->__toString()), self::IMMUTABLE_CLASS_SET);
    }

    /**
     * Check if $prop_name of this class can't be mutated from the given Context $context.
     * @unused-param $context
     */
    public function isPropertyImmutableFromContext(CodeBase $code_base, Context $context, string $prop_name): bool
    {
        if (!$this->hasPropertyWithName($code_base, $prop_name)) {
            // Cannot add undeclared properties to a readonly class or enum or internal readonly class.
            return $this->isImmutableAtRuntime();
        }
        if ($this->isImmutableAtRuntime()) {
            if (!$this->isReadonly()) {
                // This is an enum or an internal class where properties can't be mutated at runtime.
                return true;
            }
        }
        $property = $this->getPropertyByName($code_base, $prop_name);
        if ($property->getMagicPropertyForInaccessibleScope() && !$property->isAccessibleFromClass($code_base, $context->getClassFQSENOrNull(), false)) {
            // Where the real property is inaccessible, the magic property that the doc comment of the class declares for it is
            // modified instead (through __set() or __unset()).
            return false;
        }
        if ($property->isReadOnlyReal()) {
            // A `readonly` property can only be mutated from within the declaration's own class scope.
            // (even public properties)
            return $context->getClassFQSENOrNull() !== $property->getDefiningClassFQSEN();
        }
        // Declared Properties of readonly classes can be initialized once, inside or outside of the class.
        //
        // TODO: Make this stricter, e.g. forbid writes if a property would be set in the constructor.
        // - For now, the existing logic for PhanAccessReadOnlyProperty on phpdoc `@readonly` or real `readonly`
        //   will continue to be used.
        //
        return false;
    }

    /**
     * @return bool
     * True if this is an interface
     */
    public function isInterface(): bool
    {
        return $this->getFlagsHasState(\ast\flags\CLASS_INTERFACE);
    }

    /**
     * @return bool
     * True if this is a class (i.e. neither a trait nor an interface)
     *
     * This also returns true for classes - enums are a specialization of a class.
     */
    public function isClass(): bool
    {
        return ($this->getFlags() & (ast\flags\CLASS_INTERFACE | ast\flags\CLASS_TRAIT)) === 0;
    }

    /**
     * @return bool
     * True if this class is a trait
     */
    public function isTrait(): bool
    {
        return $this->getFlagsHasState(\ast\flags\CLASS_TRAIT);
    }

    /**
     * Returns a string representing which type of classlike type this is, for issue messages
     */
    public function getClasslikeType(): string
    {
        $flags = $this->getFlags();
        if ($flags & ast\flags\CLASS_TRAIT) {
            return 'trait';
        } elseif ($flags & ast\flags\CLASS_INTERFACE) {
            return 'interface';
        } elseif ($flags & ast\flags\CLASS_ENUM) {
            return 'enum';
        }
        return 'class';
    }

    /**
     * @return bool
     * True if this class is anonymous
     */
    public function isAnonymous(): bool
    {
        return ($this->getFlags() & \ast\flags\CLASS_ANONYMOUS) > 0;
    }

    /**
     * @return FullyQualifiedClassName
     */
    public function getFQSEN()
    {
        return $this->fqsen;
    }

    /**
     * @return list<FullyQualifiedClassName>
     */
    public function getNonParentAncestorFQSENList(): array
    {
        return \array_merge(
            $this->interface_fqsen_list,
            $this->trait_fqsen_list
        );
    }

    /**
     * @return list<FullyQualifiedClassName>
     */
    public function getAncestorFQSENList(): array
    {
        $ancestor_list = $this->getNonParentAncestorFQSENList();

        if ($this->hasParentType()) {
            $ancestor_list[] = $this->getParentClassFQSEN();
        }

        return $ancestor_list;
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @param list<FullyQualifiedClassName> $fqsen_list
     * A list of class FQSENs to turn into a list of
     * Clazz objects
     *
     * @return list<Clazz>
     */
    private static function getClassListFromFQSENList(
        CodeBase $code_base,
        array $fqsen_list
    ): array {
        $class_list = [];
        foreach ($fqsen_list as $fqsen) {
            if ($code_base->hasClassWithFQSEN($fqsen)) {
                $class_list[] = $code_base->getClassByFQSEN($fqsen);
            }
        }
        return $class_list;
    }

    /**
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     *
     * @return list<Clazz>
     */
    public function getAncestorClassList(CodeBase $code_base): array
    {
        return self::getClassListFromFQSENList(
            $code_base,
            $this->getAncestorFQSENList()
        );
    }

    /**
     * Get all ancestors recursively (including grandparents, great-grandparents, etc.)
     * This includes the parent chain, traits, and interfaces from all ancestors.
     *
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor details
     *
     * @return list<Clazz> all ancestors in order: immediate ancestors first, then their ancestors, etc.
     */
    public function getAncestorClassListRecursive(CodeBase $code_base): array
    {
        // Same as memoize(), without allocating a closure on every call (this is called for every method in getOverriddenMethods())
        if (\array_key_exists(__METHOD__, $this->memoized_data)) {
            return $this->memoized_data[__METHOD__];
        }
        $result = [];
        $seen = [];
        $queue = [$this];

        while ($queue) {
            $current = \array_shift($queue);

            // Get immediate ancestors of current class
            foreach ($current->getAncestorClassList($code_base) as $ancestor) {
                $ancestor_fqsen = $ancestor->getFQSEN()->__toString();
                if (isset($seen[$ancestor_fqsen])) {
                    continue;
                }
                $seen[$ancestor_fqsen] = true;
                $result[] = $ancestor;
                $queue[] = $ancestor;
            }
        }

        return $this->memoized_data[__METHOD__] = $result;
    }

    /**
     * Used by PropertyHookAnalyzer to skip classes that cannot have issues for property hooks or final properties.
     *
     * @return bool whether a property in the property map of this class (which contains at least the properties that it declares)
     * has a hook, or is final or private(set)
     */
    public function hasPropertyWithHookOrFinal(CodeBase $code_base): bool
    {
        if (\array_key_exists(__METHOD__, $this->memoized_data)) {
            return $this->memoized_data[__METHOD__];
        }
        $result = false;
        foreach ($this->getPropertyMap($code_base) as $property) {
            if ($property->hasHooks() || ($property->getFlags() & (ast\flags\MODIFIER_FINAL | ast\flags\MODIFIER_PRIVATE_SET))) {
                $result = true;
                break;
            }
        }
        return $this->memoized_data[__METHOD__] = $result;
    }

    /**
     * Add class constants from all ancestors (parents, traits, ...)
     * to this class
     *
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     */
    public function importConstantsFromAncestorClasses(CodeBase $code_base): void
    {
        if (!$this->isFirstExecution(__METHOD__)) {
            return;
        }

        // Trait constants take precedence over implemented interface constants.
        // Import traits first so their aliases occupy the class constant map.
        foreach ($this->trait_fqsen_list as $fqsen) {
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                continue;
            }

            $ancestor = $code_base->getClassByFQSENWithoutHydrating($fqsen);
            $this->importConstantsFromAncestorClass(
                $code_base,
                $ancestor
            );
        }

        foreach ($this->interface_fqsen_list as $fqsen) {
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                continue;
            }

            $ancestor = $code_base->getClassByFQSENWithoutHydrating($fqsen);
            $this->importConstantsFromAncestorClass(
                $code_base,
                $ancestor
            );
        }

        // Copy information from the parent(s)
        $this->importConstantsFromParentClass($code_base);
    }

    /**
     * Add properties, constants and methods from all
     * ancestors (parents, traits, ...) to this class
     *
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     */
    public function importAncestorClasses(CodeBase $code_base): void
    {
        if (!$this->isFirstExecution(__METHOD__)) {
            return;
        }
        $this->importConstantsFromAncestorClasses($code_base);

        foreach ($this->interface_fqsen_list as $i => $fqsen) {
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                continue;
            }

            $ancestor = $code_base->getClassByFQSEN($fqsen);

            if (!$ancestor->isInterface()) {
                $this->emitWrongInheritanceCategoryWarning($code_base, $ancestor, 'Interface', $this->interface_fqsen_lineno[$i] ?? 0);
            }

            // Get the type with template parameters if specified via @implements
            $interface_type = $this->getInterfaceType($fqsen);

            // Validate template parameter count for generic interfaces
            if ($ancestor->isGeneric()) {
                $expected_count = count($ancestor->getTemplateTypeMap());
                if ($expected_count > 0) {
                    $actual_count = 0;
                    if ($interface_type->isDefined()) {
                        $actual_count = count($interface_type->get()->getTemplateParameterTypeList());
                    }
                    if (!$ancestor->hasTemplateTypesForTemplateParameterCount($actual_count)) {
                        $lineno = $this->interface_fqsen_lineno[$i] ?? $this->getContext()->getLineNumberStart();
                        $this->emitGenericMissingParametersWarning(
                            $code_base,
                            $ancestor,
                            $expected_count,
                            $actual_count,
                            $lineno
                        );
                    } elseif ($interface_type->isDefined()) {
                        $this->enforceTemplateConstraintForAncestor(
                            $code_base,
                            $ancestor,
                            $interface_type->get(),
                            $this->interface_fqsen_lineno[$i] ?? $this->getContext()->getLineNumberStart()
                        );
                    }
                }
            }

            $this->importAncestorClass(
                $code_base,
                $ancestor,
                self::withTemplateTypeDefaultsOfAncestor($ancestor, $interface_type)
            );
        }

        $this->resolveTraitAliasesWithoutSourceTrait($code_base);

        foreach ($this->trait_fqsen_list as $i => $fqsen) {
            if (!$code_base->hasClassWithFQSEN($fqsen)) {
                continue;
            }

            $ancestor = $code_base->getClassByFQSEN($fqsen);
            if (!$ancestor->isTrait()) {
                $this->emitWrongInheritanceCategoryWarning($code_base, $ancestor, 'Trait', $this->trait_fqsen_lineno[$i] ?? 0);
            }

            // Get the type with template parameters if specified via @use
            $trait_type = $this->getTraitType($fqsen);

            // Validate template parameter count for generic traits
            if ($ancestor->isGeneric()) {
                $expected_count = count($ancestor->getTemplateTypeMap());
                if ($expected_count > 0) {
                    $actual_count = 0;
                    if ($trait_type->isDefined()) {
                        $actual_count = count($trait_type->get()->getTemplateParameterTypeList());
                    }
                    if (!$ancestor->hasTemplateTypesForTemplateParameterCount($actual_count)) {
                        $lineno = $this->trait_fqsen_lineno[$i] ?? $this->getContext()->getLineNumberStart();
                        $this->emitGenericMissingParametersWarning(
                            $code_base,
                            $ancestor,
                            $expected_count,
                            $actual_count,
                            $lineno
                        );
                    } elseif ($trait_type->isDefined()) {
                        $this->enforceTemplateConstraintForAncestor(
                            $code_base,
                            $ancestor,
                            $trait_type->get(),
                            $this->trait_fqsen_lineno[$i] ?? $this->getContext()->getLineNumberStart()
                        );
                    }
                }
            }

            $this->importAncestorClass(
                $code_base,
                $ancestor,
                self::withTemplateTypeDefaultsOfAncestor($ancestor, $trait_type)
            );
        }

        // Copy information from the parent(s)
        $this->importParentClass($code_base);

        // The lowercase names of the methods and properties copied for the `@mixin` annotations of this class:
        // the first `@mixin` that has a member takes precedence.
        $mixin_member_set = [];
        foreach ($this->mixin_types as $type) {
            $this->importMixin($code_base, FullyQualifiedClassName::fromType($type), true, $type, $mixin_member_set);
        }
        foreach ($this->required_extends_fqsen_list as $fqsen) {
            $this->importMixin($code_base, $fqsen, false);
        }
        foreach ($this->required_implements_fqsen_list as $fqsen) {
            $this->importMixin($code_base, $fqsen, false);
        }
    }

    /**
     * Resolves the aliases that do not name the trait of their method (`use A, B { foo as bar; }`)
     * to the one trait of the `use` statement that has the method (or a trait it uses), as PHP does.
     * PHP refuses the class when several of the traits or none of them have the method.
     */
    private function resolveTraitAliasesWithoutSourceTrait(CodeBase $code_base): void
    {
        /** @var array<string,list<TraitAdaptations>> $candidates_by_alias */
        $candidates_by_alias = [];
        /** @var array<string,TraitAliasSource> $source_by_alias */
        $source_by_alias = [];
        foreach ($this->trait_adaptations_map as $adaptations) {
            foreach ($adaptations->alias_methods_without_source_trait as $alias_method_name => $source) {
                $candidates_by_alias[$alias_method_name][] = $adaptations;
                $source_by_alias[$alias_method_name] = $source;
            }
        }
        foreach ($candidates_by_alias as $alias_method_name => $candidates) {
            $alias_method_name = (string)$alias_method_name;
            $source = $source_by_alias[$alias_method_name];
            $source_method_name = $source->getSourceMethodName();
            $declaring_candidates = [];
            $has_unknown_trait = false;
            foreach ($candidates as $adaptations) {
                $trait_fqsen = $adaptations->getTraitFQSEN();
                if (!$code_base->hasClassWithFQSEN($trait_fqsen)) {
                    $has_unknown_trait = true;
                    continue;
                }
                $trait = $code_base->getClassByFQSEN($trait_fqsen);
                if ($trait->hasMethodWithName($code_base, $source_method_name, true) &&
                    !$trait->getMethodByName($code_base, $source_method_name)->isFromPHPDoc()) {
                    $declaring_candidates[] = $adaptations;
                }
            }
            if (count($declaring_candidates) === 1) {
                $adaptations = $declaring_candidates[0];
                $adaptations->alias_methods[$alias_method_name] = $source;
                // Handle `use A, B { myMethod as private; }` by skipping the original method.
                if (\strcasecmp($alias_method_name, $source_method_name) === 0) {
                    $adaptations->hidden_methods[\strtolower($source_method_name)] = true;
                }
                continue;
            }
            if (!$declaring_candidates && $has_unknown_trait) {
                // The method may be in a trait that is not declared, which is reported elsewhere
                continue;
            }
            Issue::maybeEmit(
                $code_base,
                $this->getContext(),
                Issue::AmbiguousTraitAliasSource,
                $source->getAliasLineno(),
                $alias_method_name,
                $source_method_name,
                '[' . \implode(', ', \array_map(static function (TraitAdaptations $t): string {
                    return (string) $t->getTraitFQSEN();
                }, $declaring_candidates ?: $candidates)) . ']'
            );
        }
    }

    public function getLinenoOfAncestorReference(FullyQualifiedClassName $fqsen): int
    {
        $class_line = $this->getFileRef()->getLineNumberStart();
        foreach ($this->interface_fqsen_list as $i => $interface_fqsen) {
            if ($interface_fqsen === $fqsen) {
                return $this->interface_fqsen_lineno[$i] ?? $class_line;
            }
        }
        foreach ($this->trait_fqsen_list as $i => $trait_fqsen) {
            if ($trait_fqsen === $fqsen) {
                return $this->trait_fqsen_lineno[$i] ?? $class_line;
            }
        }
        return $class_line;
    }

    /**
     * Import all methods of the other type as magic methods.
     *
     * @param ?Type $mixin_type the type in the `@mixin` annotation (with its template arguments)
     * @param array<string,true> $mixin_member_set the lowercase method names and the property names (prefixed with `$`)
     * that the `@mixin` annotations of this class copied so far
     */
    private function importMixin(
        CodeBase $code_base,
        FullyQualifiedClassName $fqsen,
        bool $mixin = true,
        ?Type $mixin_type = null,
        array &$mixin_member_set = []
    ): void {
        if (!$code_base->hasClassWithFQSEN($fqsen) || $fqsen === $this->fqsen) {
            if ($mixin) {
                Issue::maybeEmit(
                    $code_base,
                    $this->internal_context,
                    Issue::InvalidMixin,
                    $this->internal_context->getLineNumberStart(),
                    (string)$fqsen
                );
            }
            return;
        }
        $class = $code_base->getClassByFQSEN($fqsen);
        // For `@mixin Builder<TModel>`, the copies use the template arguments in place of the template types of the mixin class.
        // (For `@mixin Builder` of a generic class, the template types of the mixin class become mixed:
        // they would otherwise be unrelated to the template types of this class.)
        $template_parameter_type_map = $mixin && $mixin_type ? $mixin_type->getTemplateParameterTypeMap($code_base) : [];
        // `static` in the parameter types of a method of the mixin class is the object of the mixin class,
        // written with its own template types (`Builder<TModel>`), which the template arguments then replace.
        $mixin_self_type = null;
        if ($mixin) {
            $mixin_self_type = $fqsen->asType();
            $class_template_types = $class->getTemplateTypeMap();
            if ($class_template_types) {
                $mixin_self_type = Type::fromType($mixin_self_type, \array_map(
                    static fn (TemplateType $template_type): UnionType => $template_type->asPHPDocUnionType(),
                    \array_values($class_template_types)
                ));
            }
        }
        foreach ($class->getMethodEntryMap($code_base) as $name => $entry) {
            // A lazily inherited method (see LazyInheritedMethods) is checked on its template, and created only if it is used:
            // asPHPDocMethod() shares the parameters of the copy.
            $method = $entry instanceof Method ? $entry : $entry->registry->templateOf($entry, (string)$name);
            if ($mixin) {
                if ($method->isMagic() || !$method->isPublic()) {
                    // Skip __invoke, and private/protected methods
                    continue;
                }
            }
            $replace_copy = false;
            if ($this->hasMethodWithName($code_base, $name, true)) {
                // A copy for a `@mixin` of this class replaces a copy that this class inherited
                // (from a parent class or trait with `@mixin`, or an interface with `@mixin` or `@require-*` that this interface extends),
                // but not a real declaration or a copy for an earlier `@mixin` of this class.
                if (!$mixin || isset($mixin_member_set[$name]) ||
                    !($this->getMethodByName($code_base, (string)$name)->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION)) {
                    continue;
                }
                $replace_copy = true;
            }
            if ($entry instanceof InheritedMethodLink) {
                $method = $entry->registry->materialize($entry->class_map, (string)$name, $entry, $mixin ? 'mixin' : 'require');
            }
            // Treat it as if all of the methods were added, with their real and phpdoc union types.
            if ($mixin) {
                $mixin_member_set[$name] = true;
                if ($mixin_self_type) {
                    // Before the template arguments are substituted: a `static` in them (`@mixin Builder<static>`) is this class.
                    $method = self::withStaticResolvedInMixinParameters($method, $mixin_self_type);
                }
                if ($template_parameter_type_map) {
                    $method_template_parameter_type_map = $template_parameter_type_map;
                    // A template type that the method declares itself (`@template T` on a method of `Builder<T>`) is not the class's
                    foreach ($method->getOwnTemplateTypeList() as $method_template_type) {
                        unset($method_template_parameter_type_map[$method_template_type->getName()]);
                    }
                    if ($method_template_parameter_type_map) {
                        $method = $method->cloneWithTemplateParameterTypeMap($method_template_parameter_type_map);
                    }
                }
                $copy = $method->asPHPDocMethod($this);
                $copy->setPhanFlags($copy->getPhanFlags() | Flags::IS_FROM_MIXIN);
                if ($this->isInterface() && $copy->isStatic()) {
                    // `TheInterface::method()` is a call to an undefined method
                    // (the check for abstract static calls allows calls through an object or a class-string).
                    // A copy of a non-static method is not abstract: the class of the object has the method or forwards it.
                    $copy->setFlags(Flags::bitVectorWithState($copy->getFlags(), \ast\flags\MODIFIER_ABSTRACT, true));
                }
                $unused_template_parameter_type_map = null;
                $this->addMethod($code_base, $copy, None::instance(), $unused_template_parameter_type_map, $replace_copy);
                continue;
            }
            $this->addMethod($code_base, $method, None::instance());
            // Mark the copy that addMethod() added to this class, not $method, which belongs to the required class.
            // (Cloning $method before addMethod() would make the copy take its inferred return type from that clone.)
            $copy_fqsen = FullyQualifiedMethodName::make($this->fqsen, $method->getName(), $method->getFQSEN()->getAlternateId());
            if ($code_base->hasMethodWithFQSEN($copy_fqsen)) {
                $copy = $code_base->getMethodByFQSEN($copy_fqsen);
                $copy->setPhanFlags($copy->getPhanFlags() | Flags::IS_FROM_REQUIRE_ANNOTATION);
                if ($this->isInterface() && !$method->isAbstract() && !$method->isStatic()) {
                    // addMethod() made the copy abstract, as for any method of an interface, but the class that implements
                    // this interface inherits the implementation from the required class.
                    // (A static copy stays abstract: `TheInterface::method()` is a call to an undefined method,
                    // and the check for abstract static calls allows calls through an object or a class-string.)
                    $copy->setFlags(Flags::bitVectorWithState($copy->getFlags(), \ast\flags\MODIFIER_ABSTRACT, false));
                }
            }
        }
        foreach ($class->getPropertyMap($code_base) as $name => $property) {
            if ($mixin) {
                // A real non-public property is accessed from outside through the magic property that the doc comment declares for it.
                $property = $property->getMagicPropertyForInaccessibleScope() ?? $property;
                if (!$property->isPublic() || $property->isStatic()) {
                    // Skip private/protected/static properties. There's no __getStatic().
                    continue;
                }
            }
            if ($property->isDynamicProperty()) {
                continue;
            }
            $replace_copy = false;
            if ($this->hasPropertyWithName($code_base, $name)) {
                // As for methods above
                if (!$mixin || isset($mixin_member_set['$' . $name]) ||
                    !($this->getPropertyByName($code_base, $name)->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION)) {
                    continue;
                }
                $replace_copy = true;
            }
            // Treat it as if all of the properties were added, with their real and phpdoc union types.
            // TODO: Finalize behavior for edge cases such as `static` in union types
            if ($mixin) {
                $mixin_member_set['$' . $name] = true;
                $new_property = $template_parameter_type_map ? $property->cloneWithTemplateParameterTypeMap($template_parameter_type_map) : clone($property);
                $new_property->setPhanFlags($new_property->getPhanFlags() | Flags::IS_FROM_PHPDOC | Flags::IS_FROM_MIXIN);
            } else {
                $new_property = clone($property);
                $new_property->setPhanFlags($new_property->getPhanFlags() | Flags::IS_FROM_REQUIRE_ANNOTATION);
            }
            $new_property->setFQSEN(FullyQualifiedPropertyName::make($this->fqsen, $name));
            $this->addProperty($code_base, $new_property, None::instance(), false, $replace_copy);
        }
    }

    /**
     * In the parameters of the copy of a method of a `@mixin` class, `static` (and `$this`) is the object of the mixin class
     * that the call is forwarded to, not this class: `@param Closure(static): mixed $column` of `Builder::where()`
     * is called with a `Builder`. Returns $method if it has no such parameter, or a clone of it.
     * (In the return type, `static` stays this class: a method that returns the object it was called on
     * returns the object that forwarded the call.)
     */
    private static function withStaticResolvedInMixinParameters(Method $method, Type $mixin_type): Method
    {
        $copy = clone($method);
        // The parameter types of the doc comment are set on the parameters when the scope of the method is initialized
        $comment = $copy->getComment();
        $new_comment = null;
        if ($comment !== null) {
            foreach ($comment->getParameterMap() as $comment_parameter) {
                $type = $comment_parameter->getUnionType();
                if (!$type->isStaticResolutionNoOp() && $type->withStaticResolvedTo($mixin_type) !== $type) {
                    $new_comment = clone($comment);
                    break;
                }
            }
        }
        if ($new_comment !== null) {
            foreach ($new_comment->getAndMutateParameters() as &$comment_parameter) {
                $type = $comment_parameter->getUnionType();
                if ($type->isStaticResolutionNoOp()) {
                    continue;
                }
                $comment_parameter = clone($comment_parameter);
                $comment_parameter->setUnionType($type->withStaticResolvedTo($mixin_type));
            }
            unset($comment_parameter);
            $copy->setComment($new_comment);
        }
        $changed = $new_comment !== null;
        $parameter_list = $copy->getParameterList();
        foreach ($parameter_list as $parameter) {
            $type = $parameter->getNonVariadicUnionType();
            if (!$type->isStaticResolutionNoOp() && $type->withStaticResolvedTo($mixin_type) !== $type) {
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return $method;
        }
        // The parameters are shared with the method of the mixin class (see Method::asPHPDocMethod()),
        // and initializing the scope of the copy sets the types of the new doc comment on them.
        $copy->cloneParameterList();
        foreach ($copy->getParameterList() as $parameter) {
            $type = $parameter->getNonVariadicUnionType();
            if (!$type->isStaticResolutionNoOp()) {
                $parameter->setUnionType($type->withStaticResolvedTo($mixin_type));
            }
        }
        return $copy;
    }

    /**
     * Add constants from the parent of this class
     *
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     */
    private function importConstantsFromParentClass(CodeBase $code_base): void
    {
        if (!$this->isFirstExecution(__METHOD__)) {
            return;
        }

        if (!$this->hasParentType()) {
            return;
        }

        if ($this->getParentClassFQSEN() === $this->fqsen) {
            return;
        }

        // Let the parent class finder worry about this
        if (!$code_base->hasClassWithFQSEN(
            $this->getParentClassFQSEN()
        )) {
            return;
        }

        // Get the parent class
        $parent = $this->getParentClassWithoutHydrating($code_base);

        // import constants from that class
        $this->importConstantsFromAncestorClass($code_base, $parent);
    }

    /**
     * Add properties, constants and methods from the
     * parent of this class
     *
     * @param CodeBase $code_base
     * The entire code base from which we'll find ancestor
     * details
     */
    private function importParentClass(CodeBase $code_base): void
    {
        if (!$this->isFirstExecution(__METHOD__)) {
            return;
        }

        if (!$this->hasParentType()) {
            return;
        }

        if ($this->getParentClassFQSEN() === $this->fqsen) {
            return;
        }

        // Let the parent class finder worry about this
        if (!$code_base->hasClassWithFQSEN(
            $this->getParentClassFQSEN()
        )) {
            return;
        }

        // Get the parent class
        $parent = $this->getParentClass($code_base);

        if (!$parent->isClass()) {
            $this->emitWrongInheritanceCategoryWarning($code_base, $parent, 'Class', $this->parent_type_lineno);
        }
        if ($parent->isFinal()) {
            $this->emitExtendsFinalClassWarning($code_base, $parent);
        }
        if ($parent->isGeneric() ) {
            // Should have @extends/@inherits substituting all type parameters, otherwise they will
            // be substituted with the empty union type, which is almost never what you want.
            $expected_count = count($parent->getTemplateTypeMap());
            if ($expected_count > 0) {
                $parent_type = $this->getParentTypeOption();
                $actual_count = 0;
                if ($parent_type->isDefined()) {
                    $actual_count = count($parent_type->get()->getTemplateParameterTypeList());
                }
                if (!$parent->hasTemplateTypesForTemplateParameterCount($actual_count)) {
                    $lineno = $this->parent_type_lineno ?: $this->getContext()->getLineNumberStart();
                    $this->emitGenericMissingParametersWarning(
                        $code_base,
                        $parent,
                        $expected_count,
                        $actual_count,
                        $lineno
                    );
                } elseif ($parent_type->isDefined()) {
                    $this->enforceTemplateConstraintForAncestor(
                        $code_base,
                        $parent,
                        $parent_type->get(),
                        $this->parent_type_lineno ?: $this->getContext()->getLineNumberStart()
                    );
                }
            }
        }

        // Tell the parent to import its own parents first

        // Import elements from the parent
        $this->importAncestorClass(
            $code_base,
            $parent,
            $this->getParentTypeOption(),
            true
        );
    }

    /**
     * Emits PhanAccessWrongInheritanceCategory (or the Internal variant) for an ancestor of the wrong kind,
     * such as an interface that this class extends, or that this trait names with `@require-extends`.
     *
     * @param string $expected_inheritance_category 'Class', 'Interface' or 'Trait'
     * @param int $lineno the line to report, or 0 for the line of this class
     */
    public function emitWrongInheritanceCategoryWarning(
        CodeBase $code_base,
        Clazz $ancestor,
        string $expected_inheritance_category,
        int $lineno
    ): void {
        $context = $this->getContext();
        if ($ancestor->isPHPInternal()) {
            if (!$this->checkHasSuppressIssueAndIncrementCount(Issue::AccessWrongInheritanceCategoryInternal)) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::AccessWrongInheritanceCategoryInternal,
                    $lineno ?: $context->getLineNumberStart(),
                    (string)$ancestor,
                    $expected_inheritance_category
                );
            }
        } else {
            if (!$this->checkHasSuppressIssueAndIncrementCount(Issue::AccessWrongInheritanceCategory)) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::AccessWrongInheritanceCategory,
                    $lineno ?: $context->getLineNumberStart(),
                    (string)$ancestor,
                    $ancestor->getFileRef()->getFile(),
                    $ancestor->getFileRef()->getLineNumberStart(),
                    $expected_inheritance_category
                );
            }
        }
    }

    private function emitExtendsFinalClassWarning(
        CodeBase $code_base,
        Clazz $ancestor
    ): void {
        $context = $this->getContext();
        if ($ancestor->isPHPInternal()) {
            if (!$this->checkHasSuppressIssueAndIncrementCount(Issue::AccessExtendsFinalClassInternal)) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::AccessExtendsFinalClassInternal,
                    $this->parent_type_lineno ?: $context->getLineNumberStart(),
                    (string)$ancestor->getFQSEN()
                );
            }
        } else {
            if (!$this->checkHasSuppressIssueAndIncrementCount(Issue::AccessExtendsFinalClass)) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::AccessExtendsFinalClass,
                    $this->parent_type_lineno ?: $context->getLineNumberStart(),
                    (string)$ancestor->getFQSEN(),
                    $ancestor->getFileRef()->getFile(),
                    $ancestor->getFileRef()->getLineNumberStart()
                );
            }
        }
    }

    private function emitGenericMissingParametersWarning(
        CodeBase $code_base,
        Clazz $ancestor,
        int $expected_count,
        int $actual_count,
        int $lineno
    ): void {
        $context = $this->getContext();
        if (!$this->checkHasSuppressIssueAndIncrementCount(Issue::GenericMissingParameters)) {
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::GenericMissingParameters,
                $lineno ?: $context->getLineNumberStart(),
                (string)$this->fqsen,
                $expected_count,
                (string)$ancestor->getFQSEN(),
                $actual_count,
                $ancestor->getFileRef()->getFile(),
                $ancestor->getFileRef()->getLineNumberStart()
            );
        }
    }

    /**
     * Checks that the properties and methods that this class declares only use its templates
     * in the positions that their declared variance allows (`@template-covariant`, `@template-contravariant`).
     *
     * This runs after all classes were parsed: the variance of the templates of other classes is needed (`Consumer<T>`).
     */
    private function analyzeTemplateVariance(CodeBase $code_base): void
    {
        $has_variance = false;
        foreach ($this->getTemplateTypeMap() as $template_type) {
            if ($template_type instanceof TemplateType && ($template_type->isCovariant() || $template_type->isContravariant())) {
                $has_variance = true;
                break;
            }
        }
        if ($has_variance) {
            foreach ($this->getPropertyMap($code_base) as $property) {
                // An inherited property is checked too: its type can use the templates of this class (`@extends Base<T>`).
                // (Not if the class that declares it already reports the property for its own templates.)
                if ($property->getRealDefiningFQSEN()->getFullyQualifiedClassName() === $this->fqsen || !self::isVarianceReportedByDeclaringClass($code_base, $property)) {
                    $this->enforceTemplateVarianceForProperty($code_base, $property);
                }
            }
        }
        foreach ($this->getMethodEntryMap($code_base) as $method) {
            // (A lazily inherited method is declared by another class)
            if (!($method instanceof Method)) {
                continue;
            }
            if ($method->isPHPInternal()) {
                continue;
            }
            if ($method->getRealDefiningFQSEN()->getFullyQualifiedClassName() !== $this->fqsen) {
                // The trait or class that declares the method checks it, unless the method is private there
                // and this class makes it accessible: `use Writer { set as public; }`
                if (!$has_variance || $method->isPrivate() || !self::isPrivateInDeclaringTrait($code_base, $method)) {
                    continue;
                }
            }
            // A method is also checked for the templates that it declares itself.
            if ($has_variance || $method->hasTemplateType()) {
                $method->enforceTemplateVarianceForSignature($code_base, $this);
            }
        }
    }

    /**
     * @return bool whether the method is a private method of a trait, which was not checked for variance in the trait
     */
    private static function isPrivateInDeclaringTrait(CodeBase $code_base, Method $method): bool
    {
        $real_fqsen = $method->getRealDefiningFQSEN();
        $class_fqsen = $real_fqsen->getFullyQualifiedClassName();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return false;
        }
        $trait = $code_base->getClassByFQSEN($class_fqsen);
        if (!$trait->isTrait() || !$trait->hasMethodWithName($code_base, $real_fqsen->getName(), true)) {
            return false;
        }
        return $trait->getMethodByName($code_base, $real_fqsen->getName())->isPrivate();
    }

    /**
     * @return bool whether the class that declares the inherited property reports a variance violation for it
     */
    private static function isVarianceReportedByDeclaringClass(CodeBase $code_base, Property $property): bool
    {
        $class_fqsen = $property->getRealDefiningFQSEN()->getFullyQualifiedClassName();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return false;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        $property_name = $property->getName();
        if (!$class->hasPropertyWithName($code_base, $property_name)) {
            return false;
        }
        return $class->getTemplateVarianceViolationsOfProperty($code_base, $class->getPropertyByName($code_base, $property_name)) !== [];
    }

    private function enforceTemplateVarianceForProperty(CodeBase $code_base, Property $property): void
    {
        $violations = $this->getTemplateVarianceViolationsOfProperty($code_base, $property);
        if (!$violations) {
            return;
        }

        $context = $property->getContext();
        $line = $property->getFileRef()->getLineNumberStart();
        if ($property->getRealDefiningFQSEN()->getFullyQualifiedClassName() !== $this->fqsen) {
            // An inherited property is reported at the class that inherits it: that class declares the variance,
            // and the class that declares the property may be in a file that is not analyzed.
            if ($this->checkHasSuppressIssueAndIncrementCount(Issue::TemplateTypeVarianceViolation)) {
                return;
            }
            $context = $this->getContext();
            $line = $context->getLineNumberStart();
        }
        $position = 'property ' . $property->asPropertyFQSENString();
        foreach ($violations as $violation) {
            $template_type = $violation['template'];
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::TemplateTypeVarianceViolation,
                $line,
                $template_type->getName(),
                $template_type->isContravariant() ? 'contravariant' : 'covariant',
                $violation['context'] !== null ? $violation['context'] . ' of ' . $position : $position,
                (string)$this->fqsen
            );
        }
    }

    /**
     * @return bool whether an assignment to the property always throws because the property is virtual and has no set hook.
     * False for an abstract property and a property of an interface: the class of the object can declare the set hook.
     */
    public static function isAssignmentToGetOnlyVirtualProperty(CodeBase $code_base, Property $property): bool
    {
        if ($property->getGetHook() === null || $property->getSetHook() !== null || ($property->getFlags() & \ast\flags\MODIFIER_ABSTRACT)) {
            return false;
        }
        if ($property->isFromPHPDoc()) {
            // The copy of a property of a `@mixin` class: the class may handle the assignment with `__set`
            return false;
        }
        $class_fqsen = $property->getDefiningFQSEN()->getFullyQualifiedClassName();
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return false;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        if ($class->isInterface() || !self::isGetOnlyVirtualProperty($code_base, $class, $property, true)) {
            return false;
        }
        if ($property->isPrivate()) {
            // A property that a subclass declares with this name is another property
            return true;
        }
        // The subclasses of the class of the object: $property is the copy of the class that the property was fetched from,
        // which may inherit it. (A sibling class with a set hook does not make it writable.)
        $receiver_class_fqsen = $property->getClassFQSEN();
        if ($code_base->hasClassWithFQSEN($receiver_class_fqsen)) {
            $class = $code_base->getClassByFQSEN($receiver_class_fqsen);
        }
        return !self::isPropertyWritableInSubclass($code_base, $class, $property->getName());
    }

    /**
     * @return bool whether a known subclass of $class redeclares the get-only virtual property with a set hook or with backing storage,
     * so that an assignment to the property of an object declared as $class may succeed.
     */
    private static function isPropertyWritableInSubclass(CodeBase $code_base, Clazz $class, string $name): bool
    {
        $child_class_index = $code_base->getDirectChildClassIndex();
        $seen = [];
        $queue = [$class];
        while ($queue) {
            $parent_fqsen = \array_pop($queue)->getFQSEN();
            // (The keys of the index are the names of the classes themselves, not of their aliases)
            $class_fqsen_string = $parent_fqsen->__toString();
            if (isset($seen[$class_fqsen_string])) {
                continue;
            }
            $seen[$class_fqsen_string] = true;
            foreach ($child_class_index[$class_fqsen_string] ?? [] as $child_fqsen) {
                if (!$code_base->hasClassWithFQSEN($child_fqsen)) {
                    continue;
                }
                $child_class = $code_base->getClassByFQSEN($child_fqsen);
                if (!self::isDirectParentOrTrait($code_base, $child_class, $parent_fqsen)) {
                    // The index also has the classes with `@mixin`, which are not subclasses
                    continue;
                }
                if (!$child_class->hasPropertyWithName($code_base, $name)) {
                    continue;
                }
                $child_property = $child_class->getPropertyByName($code_base, $name);
                if ($child_property->isFromPHPDoc()) {
                    if ($child_property->hidesRealDeclaration()
                        && $child_property->getDefiningFQSEN()->getFullyQualifiedClassName() === $child_class->getFQSEN()) {
                        // The annotation hides a real declaration of the subclass, which may be writable (e.g. with a set hook):
                        // assume that it is.
                        return true;
                    }
                    // A magic property that the doc comment of the subclass declares (e.g. with (at)property-read) does not redeclare
                    // the inherited property: the subclass still has the get-only property, and so may its subclasses.
                    $queue[] = $child_class;
                    continue;
                }
                if ($child_property->getDefiningFQSEN()->getFullyQualifiedClassName() === $child_class->getFQSEN()
                    && !self::isGetOnlyVirtualProperty($code_base, $child_class, $child_property, true)) {
                    return true;
                }
                $queue[] = $child_class;
            }
        }
        return false;
    }

    /**
     * @return bool whether $class extends, implements or uses $parent_fqsen (or an alias of it)
     */
    private static function isDirectParentOrTrait(CodeBase $code_base, Clazz $class, FullyQualifiedClassName $parent_fqsen): bool
    {
        $fqsen_list = \array_merge($class->getInterfaceFQSENList(), $class->getTraitFQSENList());
        if ($class->hasParentType()) {
            $fqsen_list[] = $class->getParentClassFQSEN();
        }
        foreach ($fqsen_list as $fqsen) {
            if ($fqsen === $parent_fqsen || ($code_base->hasClassWithFQSEN($fqsen) && $code_base->getClassByFQSEN($fqsen)->getFQSEN() === $parent_fqsen)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks whether code outside of the class cannot write to the property because it only has a get hook and no backing storage.
     *
     * A hook or the backing storage that a class does not redeclare is inherited: a property that redeclares
     * only `get` can still be written if a parent class declares `set` for it, or declares it without hooks.
     *
     * @param Clazz $class the class that declares $property
     * @param bool $is_direct_write true to check an assignment to the property itself. A get hook that returns by reference
     * only allows indirect writes (`$o->p[] = 1`, `$r = &$o->p`), which matters for variance, but not `$o->p = 1`.
     */
    private static function isGetOnlyVirtualProperty(CodeBase $code_base, Clazz $class, Property $property, bool $is_direct_write = false): bool
    {
        $name = $property->getName();
        for ($depth = 0; $depth < 50; $depth++) {
            $get_hook = $property->getGetHook();
            if ($get_hook === null || $property->getSetHook() !== null) {
                return false;
            }
            if (!$is_direct_write && ($get_hook->getFlags() & \ast\flags\FUNC_RETURNS_REF)) {
                // A get hook that returns by reference lets the caller write: `&get => $this->stored;`
                return false;
            }
            // (An abstract declaration and a declaration in an interface only require the hook: they have no backing storage,
            // although a hook without a body is not marked as virtual.)
            $is_abstract = $class->isInterface() || ($property->getFlags() & \ast\flags\MODIFIER_ABSTRACT);
            if (!$is_abstract && !$property->isVirtual()) {
                return false;
            }
            // The declaration of the parent class, if there is one.
            // (For a property from a trait, this is the class that uses the trait)
            $declaring_fqsen = $property->getDefiningFQSEN()->getFullyQualifiedClassName();
            if (!$code_base->hasClassWithFQSEN($declaring_fqsen)) {
                return true;
            }
            $declaring_class = $code_base->getClassByFQSEN($declaring_fqsen);
            if (!$declaring_class->hasParentType() || !$code_base->hasClassWithFQSEN($declaring_class->getParentClassFQSEN())) {
                return true;
            }
            $parent_class = $declaring_class->getParentClass($code_base);
            if (!$parent_class->hasPropertyWithName($code_base, $name)) {
                return true;
            }
            $property = $parent_class->getPropertyByName($code_base, $name);
            if ($property->isPrivate()) {
                // A private property of the parent class is another property
                return true;
            }
            $parent_declaring_fqsen = $property->getDefiningFQSEN()->getFullyQualifiedClassName();
            if (!$code_base->hasClassWithFQSEN($parent_declaring_fqsen)) {
                return true;
            }
            $class = $code_base->getClassByFQSEN($parent_declaring_fqsen);
        }
        return true;
    }

    /**
     * @return array<string,array{template:TemplateType,context:?string}> the uses of the templates of this class
     * in the type of the property that violate their declared variance
     */
    private function getTemplateVarianceViolationsOfProperty(CodeBase $code_base, Property $property): array
    {
        $template_types = $this->getTemplateTypeMap();
        if (!$template_types) {
            return [];
        }
        $template_lookup = [];
        foreach ($template_types as $template_type) {
            if ($template_type instanceof TemplateType) {
                $template_lookup[$template_type->getName()] = $template_type;
            }
        }
        if (!$template_lookup) {
            return [];
        }

        // (A property with a real type can have a phpdoc type with the templates: `/** @var Box<T> */ public Box $box;`)
        $union_type = $property->getUnionType()->withUnionType($property->getPHPDocUnionType());
        if ($union_type->isEmpty()) {
            return [];
        }

        if ($property->isPrivate() || $property->isStatic()) {
            // A private property can only be accessed from the class itself, where the template is the same type.
            return [];
        }
        // A property that can be written both produces and consumes its value. A property that is only read produces it.
        // Code outside of the class cannot write to a property that is readonly or `private(set)`
        // (`protected(set)` can be written by subclasses), or to a property that only has `get` and no backing storage.
        $is_read_only = $property->isReadOnlyReal() || $property->isReadOnly() || $property->isPrivateSet() ||
            // (a virtual property without a set hook cannot be written)
            self::isGetOnlyVirtualProperty($code_base, $this, $property);
        return TemplateVarianceUtil::collectVarianceViolations(
            $code_base,
            $union_type,
            $template_lookup,
            $is_read_only
                ? TemplateVarianceUtil::POSITION_COVARIANT
                // A property with `@phan-write-only` only consumes its value.
                : ($property->isWriteOnly() ? TemplateVarianceUtil::POSITION_CONTRAVARIANT : TemplateVarianceUtil::POSITION_INVARIANT)
        );
    }

    private function enforceTemplateConstraintForAncestor(
        CodeBase $code_base,
        Clazz $ancestor,
        Type $instantiated_type,
        int $lineno
    ): void {
        $template_types = \array_values($ancestor->getTemplateTypeMap());
        if (!$template_types) {
            return;
        }
        $actual_type_list = $instantiated_type->getTemplateParameterTypeList();
        $max = \min(count($template_types), count($actual_type_list));
        if ($max === 0) {
            return;
        }
        // The types given for the template types, for a bound that refers to another template type of the ancestor
        // (`(at)template TCollection of EntityCollection<TEntity>`)
        $template_parameter_type_map = [];
        for ($i = 0; $i < $max; $i++) {
            $template_type = $template_types[$i];
            if ($template_type instanceof TemplateType) {
                $template_parameter_type_map[$template_type->getName()] = $actual_type_list[$i];
            }
        }
        for ($i = 0; $i < $max; $i++) {
            $template_type = $template_types[$i];
            if (!($template_type instanceof TemplateType) || !$template_type->hasBound()) {
                continue;
            }
            $constraint = $template_type->getBoundUnionType();
            if (!$constraint) {
                continue;
            }
            if ($constraint->hasTemplateTypeRecursive()) {
                $constraint = $constraint->withTemplateParameterTypeMap($template_parameter_type_map);
            }
            $actual = $actual_type_list[$i] ?? null;
            if ($actual === null) {
                continue;
            }
            if (!TemplateType::unionTypeSatisfiesBound($code_base, $actual, $constraint)) {
                $context = $this->getContext();
                if ($this->checkHasSuppressIssueAndIncrementCount(Issue::TemplateTypeConstraintViolation)) {
                    continue;
                }
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TemplateTypeConstraintViolation,
                    $lineno ?: $context->getLineNumberStart(),
                    $template_type->getName(),
                    (string)$ancestor->getFQSEN(),
                    (string)$constraint,
                    (string)$actual,
                    (string)$this->fqsen
                );
            }
        }
    }

    /**
     * Add constants from the given class to this.
     *
     * @param CodeBase $code_base
     * A reference to the code base in which the ancestor exists
     *
     * @param Clazz $class
     * A class to import from
     */
    public function importConstantsFromAncestorClass(
        CodeBase $code_base,
        Clazz $class
    ): void {
        $key = \strtolower((string)$class->getFQSEN());
        if (!$this->isFirstExecution(
            __METHOD__ . ':' . $key
        )) {
            return;
        }

        $class->addReference($this->getContext());

        // Make sure that the class imports its parents' constants first
        // (And **only** the constants)
        $class->hydrateConstants($code_base);

        // Copy constants
        foreach ($class->getConstantMap($code_base) as $constant) {
            $this->inheritConstant($code_base, $constant);
        }
    }

    /**
     * @param FileRef $file_ref
     * A reference to a location in which this typed structural
     * element is referenced.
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
            if ($file_ref instanceof Context) {
                if ($file_ref->getClassFQSENOrNull() === $this->fqsen) {
                    // Don't count references declared within MyClass as references to MyClass for dead code detection
                    return;
                }
            }
            $this->reference_list[$file_ref->__toString()] = $file_ref;
        }
    }

    /**
     * @param Option<Type> $type_option the type of $ancestor in the `(at)implements` or `(at)use` annotation of this class, if any
     * @return Option<Type> $type_option, or the type of $ancestor without template parameter types if $ancestor has template types
     * with defaults (`(at)template T = int`), so that the inherited members use the defaults instead of the template types
     */
    private static function withTemplateTypeDefaultsOfAncestor(Clazz $ancestor, Option $type_option): Option
    {
        if ($type_option->isDefined() || !$ancestor->getTemplateTypeDefaultMap()) {
            return $type_option;
        }
        return new Some($ancestor->getFQSEN()->asType());
    }

    /**
     * Add properties, constants and methods from the given
     * class to this.
     *
     * @param CodeBase $code_base
     * A reference to the code base in which the ancestor exists
     *
     * @param Clazz $class
     * A class to import from
     *
     * @param Option<Type> $type_option
     * A possibly defined ancestor type used to define template
     * parameter types when importing ancestor properties and
     * methods
     *
     * @param bool $is_parent_import
     * True if $class is the parent class of this class (only passed by importParentClass())
     */
    public function importAncestorClass(
        CodeBase $code_base,
        Clazz $class,
        Option $type_option,
        bool $is_parent_import = false
    ): void {
        $class_fqsen = $class->getFQSEN();
        $key = \strtolower($class_fqsen->__toString());
        if (!$this->isFirstExecution(
            __METHOD__ . ':' . $key
        )) {
            return;
        }
        if ($class->magic_methods_with_static_keyword_without_return_type) {
            $this->magic_methods_with_static_keyword_without_return_type += $class->magic_methods_with_static_keyword_without_return_type;
        }
        if (!$this->isPHPInternal() && $code_base->mayHaveAlternatesOfClass($class_fqsen)) {
            $next_class_fqsen = $class_fqsen->withAlternateId($class_fqsen->getAlternateId() + 1);
            if ($code_base->hasClassWithFQSEN($next_class_fqsen)) {
                $this->warnAboutAmbiguousInheritance($code_base, $class, $next_class_fqsen);
            }
        }

        if ($attribute_list = $class->getAttributeList()) {
            foreach($attribute_list as $attr) {
                if ((string)$attr === "\AllowDynamicProperties") {
                    $new_attribute_list = $this->getAttributeList();
                    $new_attribute_list[] = $attr;
                    $this->setAttributeList($new_attribute_list);
                    break;
                }
            }
        }
        // Constants should have been imported earlier, but call it again just in case
        $this->importConstantsFromAncestorClass($code_base, $class);

        // Make sure that the class imports its parents first
        // NOTE: We already imported constants from $class in importConstantsFromAncestorClass
        $class->hydrate($code_base);
        $is_trait = $class->isTrait();
        $trait_adaptations = $is_trait ? ($this->trait_adaptations_map[$key] ?? null) : null;
        // Members copied from the class or interface named in `@phpstan-require-extends`/`@phpstan-require-implements`
        // describe what the class using the trait (or implementing the interface) must already have.
        // An interface extending such an interface inherits them, so that calls through that interface resolve.
        // A class implementing the interface does not: it gets the real members from the required class,
        // and inheriting the copies would make it contain abstract methods.
        $skip_require_members = $is_trait || ($class->isInterface() && !$this->isInterface());
        // Likewise, the members copied from the class named in `@mixin` on an interface describe the objects
        // of that interface type (the class of the object has them, or forwards them with __call()/__get()),
        // and a class implementing the interface does not inherit them.
        // (The copies for `@mixin` on a trait or a parent class are inherited: a real member takes precedence over them in addMethod())
        $skip_flags = $skip_require_members ? Flags::IS_FROM_REQUIRE_ANNOTATION : 0;
        if ($class->isInterface() && !$this->isInterface()) {
            $skip_flags |= Flags::IS_FROM_MIXIN;
        }

        // Copy properties
        foreach ($class->getPropertyMap($code_base) as $property) {
            if ($property->isPHPDocAbstract() && !$property->isPrivate() &&
                $this->isClass() && !$this->isAbstract() && !$this->hasPropertyWithName($code_base, $property->getName())) {
                Issue::maybeEmit(
                    $code_base,
                    $this->getContext(),
                    Issue::CommentAbstractOnInheritedProperty,
                    $this->getContext()->getLineNumberStart(),
                    $this->fqsen,
                    $property->getRealDefiningFQSEN(),
                    $property->getContext()->getFile(),
                    $property->getContext()->getLineNumberStart(),
                    '@abstract'
                );
            }
            if ($property->getPhanFlags() & $skip_flags) {
                // Do not copy this fake property to children
                continue;
            }

            // TODO: check for conflicts in visibility and default values for traits.
            // TODO: Check for ancestor classes with the same private property?
            $this->addProperty(
                $code_base,
                $property,
                $type_option,
                $is_trait
            );
        }

        // Copy methods.
        // The template parameter type map of $type_option is computed when first needed, then reused for the remaining methods.
        $template_parameter_type_map = null;
        // With PHAN_COUNT_LAZY_INHERITED_METHODS=1 and --dump-phase-timings, count the inherited copies that could be
        // created lazily (LazyInheritedMethodsEligibility).
        $lazy = $code_base->getLazyInherited();
        $count_lazy_eligibility = $is_parent_import && $lazy === null && LazyInheritedMethodsEligibility::isCountingEnabled();
        $lazy_import_reason = $count_lazy_eligibility ? LazyInheritedMethodsEligibility::getReasonForImport($code_base, $this, $class) : null;
        $method_entries = $class->getMethodEntryMap($code_base);
        // With lazy_inherited_methods, the copies that a class inherits from its parent class may be created
        // when they are first looked up (see LazyInheritedMethods): this adds a lazy entry instead.
        $lazy_link = null;
        $lazy_seq = 0;
        $this_class_map = null;
        $parent_class_map = null;
        if ($lazy !== null && $is_parent_import && $lazy->canCreateLinksFor($this, $class, count($method_entries))) {
            $this_class_map = $code_base->getClassMapForLazyInheritance($this->fqsen);
            $parent_class_map = $code_base->getClassMapForLazyInheritance($class->getFQSEN());
            $lazy_seq = $code_base->nextLazySeq();
        } else {
            $lazy = null;
        }
        foreach ($method_entries as $lowercase_name => $method) {
            if ($lazy !== null && $this_class_map !== null && $parent_class_map !== null) {
                if ($lazy->eligibility($this_class_map, $parent_class_map, (string)$lowercase_name, $method, $lazy_seq) === null) {
                    $lazy_link ??= $lazy->newLink($this, $this_class_map, $parent_class_map, $class, $lazy_seq);
                    if ($type_option->isDefined()) {
                        // As Clazz::addMethod() would (this is memoized by the type)
                        $template_parameter_type_map ??= $type_option->get()->getTemplateParameterTypeMap($code_base);
                    }
                    $lazy->addLazySlot($lazy_link, (string)$lowercase_name, $method);
                    continue;
                }
            }
            if ($method instanceof InheritedMethodLink) {
                // The ancestor inherited this method lazily, but this import is eager: create the ancestor's copy first.
                $method = $method->registry->materialize($method->class_map, (string)$lowercase_name, $method, 'pin');
            }
            if ($count_lazy_eligibility) {
                LazyInheritedMethodsEligibility::countParentImportEntry($code_base, $this, $class, $lazy_import_reason, (string)$lowercase_name, $method);
            }
            if (!\is_null($trait_adaptations) && count($trait_adaptations->hidden_methods) > 0) {
                $method_name_key = \strtolower($method->getName());
                if (isset($trait_adaptations->hidden_methods[$method_name_key])) {
                    // TODO: Record that the method was hidden, and check later on that all method that were hidden were actually defined?
                    continue;
                }
            }
            if ($method->getPhanFlags() & $skip_flags) {
                // Do not copy this fake method to children
                continue;
            }
            // Workaround: For private methods, copy the method with a new defining class.
            // If you import a trait's private method, it becomes private **to the class which used the trait** in PHP code.
            // (But preserving the defining FQSEN is fine for this)
            if ($is_trait) {
                // Apply template resolution BEFORE adapting the method from the trait
                // This is necessary because adaptInheritedMethodFromTrait changes the FQSEN,
                // which would prevent template resolution in addMethod
                if ($type_option->isDefined()) {
                    $method = $method->cloneWithTemplateParameterTypeMap(
                        $template_parameter_type_map ??= $type_option->get()->getTemplateParameterTypeMap($code_base)
                    );
                }
                $method = $this->adaptInheritedMethodFromTrait($method);
                if ($method->isFromPHPDoc() && $method->getOwnTemplateTypeList()) {
                    // A magic method of the trait with template types (`(at)method T pick<T>(T $value)`)
                    $this->magic_methods_with_template_types[$method->getName()] = true;
                }
            }
            $this->addMethod(
                $code_base,
                $method,
                $is_trait ? None::instance() : $type_option,
                $template_parameter_type_map
            );
        }

        if (!\is_null($trait_adaptations)) {
            $this->importTraitAdaptations($code_base, $class, $trait_adaptations, $type_option);
        }
    }

    private function adaptInheritedMethodFromTrait(Method $method): Method
    {
        $method_flags = $method->getFlags();
        if (Flags::bitVectorHasState($method_flags, \ast\flags\MODIFIER_PRIVATE)) {
            $method = $method->createUseAlias($this, $method->getName(), \ast\flags\MODIFIER_PRIVATE);
        } elseif (Flags::bitVectorHasState($method_flags, \ast\flags\MODIFIER_PROTECTED)) {
            $method = $method->createUseAlias($this, $method->getName(), \ast\flags\MODIFIER_PROTECTED);
        } else {
            $method = $method->createUseAlias($this, $method->getName(), \ast\flags\MODIFIER_PUBLIC);
        }
        if ($this->isTrait()) {
            // A trait that uses another trait: `self` is the class that uses this trait, which is not known yet.
            return $method;
        }
        $context = $this->getContext()->withScope($this->internal_scope);
        $method->setUnionType(
            $method->getUnionTypeWithUnmodifiedStatic()->withSelfResolvedInContext($context)
        );
        $method->setRealReturnType(
            $method->getRealReturnType()->withSelfResolvedInContext($context)
        );
        $conditional_return_type = $method->getConditionalReturnType();
        if ($conditional_return_type) {
            $method->setConditionalReturnType($conditional_return_type->mapTypes(static function (UnionType $type) use ($context): UnionType {
                return $type->withSelfResolvedInContext($context);
            }));
        }
        $parameter_list = $method->getParameterList();
        $changed = false;
        foreach ($parameter_list as $i => $parameter) {
            $old_type = $parameter->getNonVariadicUnionType();
            $type = $old_type->withSelfResolvedInContext($context);
            if ($type->hasStaticType()) {
                $type = $type->withType($this->fqsen->asType());
            }
            if ($old_type !== $type) {
                $changed = true;
                $parameter = clone($parameter);
                $parameter->setUnionType($type);
                $parameter_list[$i] = $parameter;
            }
        }
        if ($changed) {
            $method->setParameterList($parameter_list);
        }

        $real_parameter_list = $method->getRealParameterList();
        $changed = false;
        foreach ($real_parameter_list as $i => $parameter) {
            $old_type = $parameter->getNonVariadicUnionType();
            $type = $old_type->withSelfResolvedInContext($context);
            if ($type->hasStaticType()) {
                $type = $type->withType($this->fqsen->asType());
            }
            if ($old_type !== $type) {
                $changed = true;
                $parameter = clone($parameter);
                $parameter->setUnionType($type);
                $real_parameter_list[$i] = $parameter;
            }
        }
        if ($changed) {
            $method->setRealParameterList($parameter_list);
        }

        return $method;
    }

    /**
     * @param CodeBase $code_base
     * @param Clazz $class
     * @param TraitAdaptations $trait_adaptations
     * @param Option<Type> $type_option
     * A possibly defined ancestor type used to define template
     * parameter types when importing ancestor properties and
     * methods
     */
    private function importTraitAdaptations(
        CodeBase $code_base,
        Clazz $class,
        TraitAdaptations $trait_adaptations,
        Option $type_option
    ): void {
        foreach ($trait_adaptations->alias_methods ?? [] as $alias_method_name => $original_trait_alias_source) {
            $source_method_name = $original_trait_alias_source->getSourceMethodName();
            if ($class->hasMethodWithName($code_base, $source_method_name, true)) {
                $source_method = $class->getMethodByName($code_base, $source_method_name);
            } else {
                $source_method = null;
            }
            if (!$source_method || $source_method->isFromPHPDoc()) {
                Issue::maybeEmit(
                    $code_base,
                    $this->getContext(),
                    Issue::UndeclaredAliasedMethodOfTrait,
                    $original_trait_alias_source->getAliasLineno(),  // TODO: Track line number in TraitAdaptation
                    \sprintf('%s::%s', (string)$this->fqsen, $alias_method_name),
                    \sprintf('%s::%s', (string)$class->getFQSEN(), $source_method_name),
                    $class->getName()
                );
                continue;
            }
            $alias_method = $source_method->createUseAlias(
                $this,
                $alias_method_name,
                $original_trait_alias_source->getAliasVisibilityFlags()
            );
            $this->addMethod($code_base, $alias_method, $type_option);
        }
    }

    /**
     * @return ?array{0:Clazz,1:Clazz} two declarations of the class-like $fqsen (with any alternate id)
     * that are not in different branches of the same `if` statement, or null if there are none.
     */
    private static function findAmbiguousPairOfAlternates(CodeBase $code_base, FullyQualifiedClassName $fqsen): ?array
    {
        $canonical_fqsen = $fqsen->withAlternateId(0);
        $classes = [];
        for ($alternate_id = 0; $code_base->hasClassWithFQSEN($canonical_fqsen->withAlternateId($alternate_id)); $alternate_id++) {
            $classes[] = $code_base->getClassByFQSEN($canonical_fqsen->withAlternateId($alternate_id));
        }
        $class_count = count($classes);
        for ($i = 1; $i < $class_count; $i++) {
            for ($j = 0; $j < $i; $j++) {
                if (!$classes[$j]->isInOtherBranchOfSameIfAs($classes[$i])) {
                    return [$classes[$j], $classes[$i]];
                }
            }
        }
        return null;
    }

    private function warnAboutAmbiguousInheritance(
        CodeBase $code_base,
        Clazz $inherited_class,
        FullyQualifiedClassName $alternate_class_fqsen
    ): void {
        $alternate_class = $code_base->getClassByFQSEN($alternate_class_fqsen);
        if ($inherited_class->isInOtherBranchOfSameIfAs($alternate_class)) {
            // `if (cond) { trait T {...} } else { trait T {...} }`: only one of the two is declared.
            // Warn about another pair of the declarations if one of them can be declared along with the other.
            $conflicting_pair = self::findAmbiguousPairOfAlternates($code_base, $alternate_class_fqsen);
            if (!$conflicting_pair) {
                return;
            }
            [$inherited_class, $alternate_class] = $conflicting_pair;
        }
        if ($inherited_class->isTrait()) {
            $issue_type = Issue::RedefinedUsedTrait;
        } elseif ($inherited_class->isInterface()) {
            $issue_type = Issue::RedefinedInheritedInterface;
        } else {
            $issue_type = Issue::RedefinedExtendedClass;
        }
        if ($this->checkHasSuppressIssueAndIncrementCount($issue_type)) {
            return;
        }
        $first_context = $inherited_class->getContext();
        $second_context = $alternate_class->getContext();

        Issue::maybeEmit(
            $code_base,
            $this->getContext(),
            $issue_type,
            $this->getContext()->getLineNumberStart(),
            $this->fqsen,
            $inherited_class->__toString(),
            $first_context->getFile(),
            $first_context->getLineNumberStart(),
            $second_context->getFile(),
            $second_context->getLineNumberStart()
        );
    }

    /**
     * @return int
     * The number of references to this typed structural element
     */
    public function getReferenceCount(
        CodeBase $code_base
    ): int {
        $count = parent::getReferenceCount($code_base);

        // A reference from the body of a trait that this class uses (also through another trait) is a reference from the class itself.
        $own_fqsens = \array_merge([$this->fqsen], ReferenceCountsAnalyzer::getTraitFQSENListRecursively($code_base, $this));

        /**
         * A function that maps a list of elements to the
         * total reference count for all elements
         * @param array<string,AddressableElement> $list
         */
        $list_count = static function (array $list) use ($own_fqsens): int {
            return \array_reduce($list, static function (
                int $count,
                ClassElement $element
            ) use ($own_fqsens): int {
                foreach ($element->reference_list as $reference) {
                    if ($reference instanceof Context && \in_array($reference->getClassFQSENOrNull(), $own_fqsens, true)) {
                        continue;
                    }
                    $count++;
                }
                return $count;
            }, 0);
        };

        // Sum up counts for all dependent elements
        $count += $list_count($this->getPropertyMap($code_base));
        $count += $list_count($this->getMethodMap($code_base));
        $count += $list_count($this->getConstantMap($code_base));

        return $count;
    }

    /**
     * @return bool
     * True if this class contains generic types
     */
    public function isGeneric(): bool
    {
        return $this->getInternalScope()->hasAnyTemplateType();
    }

    /**
     * @return array<string,TemplateType>
     * The set of all template types parameterizing this generic
     * class
     */
    public function getTemplateTypeMap(): array
    {
        return $this->getInternalScope()->getTemplateTypeMap();
    }

    /**
     * @var array<string,UnionType> the defaults of the template types of this class that have one (`(at)template T of Base = Impl`)
     */
    private $template_type_default_map = [];

    /**
     * @param array<string,UnionType> $template_type_default_map the defaults of the template types of this class that have one
     */
    public function setTemplateTypeDefaultMap(array $template_type_default_map): void
    {
        $this->template_type_default_map = $template_type_default_map;
    }

    /**
     * @return array<string,UnionType> the defaults of the template types of this class that have one (`(at)template T of Base = Impl`),
     * used where a type of this class does not give that template type (`Base<A>` for a class with two template types)
     */
    public function getTemplateTypeDefaultMap(): array
    {
        return $this->template_type_default_map;
    }

    /**
     * Returns true if a type of this class with $count template parameter types gives each template type of this class a type:
     * the template types after the first $count have defaults.
     */
    public function hasTemplateTypesForTemplateParameterCount(int $count): bool
    {
        $template_names = \array_keys($this->getTemplateTypeMap());
        $expected_count = \count($template_names);
        if ($count >= $expected_count) {
            return $count === $expected_count;
        }
        for ($i = $count; $i < $expected_count; $i++) {
            if (!isset($this->template_type_default_map[$template_names[$i]])) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return string
     * A string describing this class
     */
    public function __toString(): string
    {
        $string = '';

        if ($this->isFinal()) {
            $string .= 'final ';
        }

        if ($this->isAbstract()) {
            $string .= 'abstract ';
        }

        if ($this->isInterface()) {
            $string .= 'Interface ';
        } elseif ($this->isTrait()) {
            $string .= 'Trait ';
        } elseif ($this->isEnum()) {
            // Remove the 'final' qualifier.
            $string = 'Enum ';
        } else {
            $string .= 'Class ';
        }

        $string .= (string)$this->fqsen->getCanonicalFQSEN();

        return $string;
    }

    private function toStubSignature(CodeBase $code_base): string
    {
        $string = '';

        if ($this->isFinal()) {
            $string .= 'final ';
        }

        if ($this->isAbstract() && !$this->isInterface()) {
            $string .= 'abstract ';
        }

        if ($this->isInterface()) {
            $string .= 'interface ';
        } elseif ($this->isTrait()) {
            $string .= 'trait ';
        } elseif ($this->isEnum()) {
            // Remove the 'final' qualifier
            $string = 'enum ';
        } else {
            $string .= 'class ';
        }

        $string .= $this->fqsen->getName();

        // Add backing type for backed enums
        if ($this->isEnum()) {
            try {
                $reflection_class = new \ReflectionEnum((string)$this->fqsen);
                if ($reflection_class->isBacked()) {
                    $backing_type = $reflection_class->getBackingType();
                    if ($backing_type !== null) {
                        $string .= ': ' . $backing_type->getName();
                    }
                }
            } catch (\Exception) {
                // If reflection fails, continue without backing type
            }
        }

        $extend_types = [];
        $implements_types = [];
        $parent_implements_types = [];

        if ($this->parent_type) {
            $extend_types[] = FullyQualifiedClassName::fromType($this->parent_type);
            $parent_class = $this->getParentClass($code_base);
            $parent_implements_types = $parent_class->interface_fqsen_list;
        }

        if (count($this->interface_fqsen_list) > 0) {
            if ($this->isInterface()) {
                $extend_types = \array_merge($extend_types, $this->interface_fqsen_list);
            } else {
                $implements_types = $this->interface_fqsen_list;

                // For enums, filter out the built-in UnitEnum/BackedEnum interfaces
                // but keep user-defined interfaces (e.g., JsonSerializable)
                if ($this->isEnum()) {
                    $implements_types = \array_filter($implements_types, static function (FullyQualifiedClassName $fqsen): bool {
                        $name = $fqsen->__toString();
                        return $name !== '\\UnitEnum' && $name !== '\\BackedEnum';
                    });
                }

                // Remove interfaces that are already implemented by parent class
                if (count($parent_implements_types) > 0) {
                    $implements_types = \array_diff($implements_types, $parent_implements_types);
                }

                // Remove interfaces that are already extended by other interfaces in the list
                // For example, if implementing OuterIterator, don't also list Iterator and Traversable
                $redundant_interfaces = [];
                foreach ($implements_types as $interface_fqsen) {
                    if ($code_base->hasClassWithFQSEN($interface_fqsen)) {
                        $interface_class = $code_base->getClassByFQSEN($interface_fqsen);
                        foreach ($interface_class->interface_fqsen_list as $parent_interface_fqsen) {
                            $redundant_interfaces[] = $parent_interface_fqsen;
                        }
                    }
                }
                if (count($redundant_interfaces) > 0) {
                    $implements_types = \array_diff($implements_types, $redundant_interfaces);
                }
            }
        }
        if (count($extend_types) > 0) {
            $string .= ' extends ' . \implode(', ', $extend_types);
        }
        if (count($implements_types) > 0) {
            $string .= ' implements ' . \implode(', ', $implements_types);
        }
        return $string;
    }

    public function getMarkupDescription(): string
    {
        $fqsen = $this->fqsen;
        $string = '';
        $namespace = \ltrim($fqsen->getNamespace(), '\\');
        if ($namespace !== '') {
            // Render the namespace one line above the class
            $string .= "namespace $namespace;\n";
        }

        if ($this->isFinal()) {
            $string .= 'final ';
        }

        if ($this->isAbstract() && !$this->isInterface()) {
            $string .= 'abstract ';
        }

        if ($this->isInterface()) {
            $string .= 'interface ';
        } elseif ($this->isTrait()) {
            $string .= 'trait ';
        } else {
            $string .= 'class ';
        }

        if ($this->isAnonymous()) {
            $string .= 'anonymous_class';
        } else {
            $string .= $fqsen->getName();
        }
        return $string;
    }


    /**
     * @suppress PhanUnreferencedPublicMethod (toStubInfo is used by callers for more flexibility)
     */
    public function toStub(CodeBase $code_base): string
    {
        [$namespace, $string] = $this->toStubInfo($code_base);
        $namespace_text = $namespace === '' ? '' : "$namespace ";
        $string = \sprintf("namespace %s{\n%s}\n", $namespace_text, $string);
        return $string;
    }

    /** @return array{0:string,1:string} [string $namespace, string $text] */
    public function toStubInfo(CodeBase $code_base): array
    {
        $signature = $this->toStubSignature($code_base);

        $stub = '';
        if (self::shouldAddDescriptionsToStubs()) {
            $description = (string)MarkupDescription::extractDescriptionFromDocComment($this);
            $stub .= MarkupDescription::convertStringToDocComment($description);
        }
        $stub .= $signature;

        $stub .= " {";

        $constant_map = $this->getConstantMap($code_base);
        if (count($constant_map) > 0) {
            $stub .= "\n\n    // constants\n";
            $stub .= \implode("\n", \array_map(static function (ClassConstant $constant): string {
                return $constant->toStub();
            }, $constant_map));
        }

        $property_map = $this->getPropertyMap($code_base);
        if (count($property_map) > 0) {
            $stub .= "\n\n    // properties\n";

            $stub .= \implode("\n", \array_map(static function (Property $property): string {
                return $property->toStub();
            }, $property_map));
        }
        $reflection_class = new \ReflectionClass((string)$this->fqsen);
        $method_map = \array_filter($this->getMethodMap($code_base), static function (Method $method) use ($reflection_class): bool {
            if ($method->getFQSEN()->isAlternate()) {
                return false;
            }
            $reflection_method = $reflection_class->getMethod($method->getName());
            return $reflection_method->class === $reflection_class->name;
        });
        if (count($method_map) > 0) {
            $stub .= "\n\n    // methods\n";

            $is_interface = $this->isInterface();
            $stub .= \implode("\n", \array_map(static function (Method $method) use ($is_interface): string {
                return $method->toStub($is_interface);
            }, $method_map));
        }

        $stub .= "\n}\n\n";
        $namespace = \ltrim($this->fqsen->getNamespace(), '\\');
        return [$namespace, $stub];
    }

    protected function hydrateConstantsOnce(CodeBase $code_base): void
    {
        foreach ($this->getAncestorFQSENList() as $fqsen) {
            if ($code_base->hasClassWithFQSEN($fqsen)) {
                $code_base->getClassByFQSENWithoutHydrating(
                    $fqsen
                )->hydrateConstants($code_base);
            }
        }

        // Create the 'class' constant
        $class_constant_value = \ltrim($this->fqsen->__toString(), '\\');
        $class_constant = new ClassConstant(
            $this->getContext(),
            'class',
            LiteralStringType::instanceForValue(
                $class_constant_value,
                false
            )->asRealUnionType(),
            0,
            FullyQualifiedClassConstantName::make(
                $this->fqsen,
                'class'
            )
        );
        $class_constant->setNodeForValue($class_constant_value);
        $this->addConstant($code_base, $class_constant);

        // Add variable '$this' to the scope
        $this->getInternalScope()->addVariable(
            new Variable(
                $this->getContext(),
                'this',
                StaticType::instance(false)->asRealUnionType(),
                0
            )
        );

        // Fetch the constants declared within the class, to check if they have override annotations later.
        $original_declared_class_constants = $this->getConstantMap($code_base);

        // Load parent methods, properties, constants
        $this->importConstantsFromAncestorClasses($code_base);

        if (!$this->isTrait()) {
            // The constants of a trait override the constants of the classes using the trait, which are not known here.
            // (php ignores #[Override] on the constant of the trait itself, and checks it for each class using the trait)
            $this->analyzeClassConstantOverrides($code_base, $original_declared_class_constants);
            $this->analyzeTraitConstantOverrides($code_base);
        }
    }

    /**
     * Check the constants that this class gets from the traits it uses and that are marked with (at)override or #[Override]:
     * they have to override a constant of the parent class or of an interface of this class.
     * (php checks #[Override] on the constant of a trait for each class using the trait, and reports it for the class)
     */
    private function analyzeTraitConstantOverrides(CodeBase $code_base): void
    {
        $checked_names = [];
        foreach ($this->trait_fqsen_list as $trait_fqsen) {
            if (!$code_base->hasClassWithFQSEN($trait_fqsen)) {
                continue;
            }
            // The trait is hydrated, so that this also sees the constants it gets from the traits it uses.
            $trait = $code_base->getClassByFQSEN($trait_fqsen);
            foreach ($trait->getConstantMap($code_base) as $name => $constant) {
                if (!$constant->isOverrideIntended() || isset($checked_names[$name]) || !self::isConstantOfTrait($code_base, $constant)) {
                    continue;
                }
                $constant_fqsen = FullyQualifiedClassConstantName::make($this->fqsen, (string)$name);
                if (!$code_base->hasClassConstantWithFQSEN($constant_fqsen)
                    || $code_base->getClassConstantByFQSEN($constant_fqsen)->getRealDefiningFQSEN() !== $constant->getRealDefiningFQSEN()) {
                    // The constant of this class with this name is not this declaration: the class declares the constant itself,
                    // or it got a compatible constant with the same name from a trait it uses earlier.
                    // php keeps that constant, and does not check the attribute of this one for the class.
                    continue;
                }
                $checked_names[$name] = true;
                if ($this->hasConstantToOverrideWithName($code_base, (string)$name)) {
                    continue;
                }
                if ($constant->checkHasSuppressIssueAndIncrementCount(Issue::CommentOverrideOnNonOverrideConstant)) {
                    continue;
                }
                Issue::maybeEmit(
                    $code_base,
                    $this->internal_context,
                    Issue::CommentOverrideOnNonOverrideConstant,
                    $this->internal_context->getLineNumberStart(),
                    $this->fqsen . '::' . $name
                );
            }
        }
    }

    /**
     * @return bool whether the parent class has a constant with this name that is not private, or an interface of this class has one
     */
    private function hasConstantToOverrideWithName(CodeBase $code_base, string $name): bool
    {
        if ($this->hasParentType()) {
            $parent_fqsen = $this->getParentClassFQSEN();
            if ($code_base->hasClassWithFQSEN($parent_fqsen)) {
                $parent = $code_base->getClassByFQSEN($parent_fqsen);
                $constant_fqsen = FullyQualifiedClassConstantName::make($parent_fqsen, $name);
                if ($parent->hasConstantWithName($code_base, $name)
                    && !$code_base->getClassConstantByFQSEN($constant_fqsen)->isPrivate()) {
                    return true;
                }
            }
        }
        foreach ($this->interface_fqsen_list as $interface_fqsen) {
            if ($code_base->hasClassWithFQSEN($interface_fqsen)
                && $code_base->getClassByFQSEN($interface_fqsen)->hasConstantWithName($code_base, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * This method must be called before analysis
     * begins.
     */
    protected function hydrateOnce(CodeBase $code_base): void
    {
        // Ensure that we hydrate constants before hydrating properties and methods
        $this->hydrateConstants($code_base);

        foreach ($this->getAncestorFQSENList() as $fqsen) {
            if ($code_base->hasClassWithFQSEN($fqsen)) {
                $ancestor = $code_base->getClassByFQSENWithoutHydrating($fqsen);
                $ancestor->hydrate($code_base);
                if ($ancestor->is_hydrating) {
                    // The hydration of this ancestor is not finished (an inheritance cycle, or this class is hydrated
                    // as a side effect of hydrating the ancestor), so the ancestor may add methods to its class map
                    // after this class imported its methods.
                    $code_base->recordClassHydratedBeforeAncestor();
                }
            }
        }

        if ($this->isEnum()) {
            $this->addEnumProperties($code_base);
        }

        // Fetch the properties declared within the class, to check if they have override annotations later.
        $original_declared_properties = $this->getPropertyMap($code_base);

        $this->importAncestorClasses($code_base);
        $this->resolveMagicMethodsWithStaticKeywordWithoutReturnType($code_base);
        $this->addTemplateTypeClosuresOfMagicMethods($code_base);

        self::analyzePropertyOverrides($code_base, $original_declared_properties);

        // Make sure there are no abstract methods on non-abstract classes
        AbstractMethodAnalyzer::analyzeAbstractMethodsAreImplemented(
            $code_base,
            $this
        );
    }

    /**
     * @param ClassConstant[] $original_declared_class_constants
     */
    private function analyzeClassConstantOverrides(CodeBase $code_base, array $original_declared_class_constants): void
    {
        foreach ($original_declared_class_constants as $constant) {
            // NOTE: $constant->isOverride() is not used here: it is also set for a constant with the same name in a trait
            // used by this class, which is not a constant of a parent class or interface.
            if ($constant->isOverrideIntended() && !$this->hasConstantToOverrideWithName($code_base, $constant->getName())) {
                if ($constant->checkHasSuppressIssueAndIncrementCount(Issue::CommentOverrideOnNonOverrideConstant)) {
                    continue;
                }
                $context = $constant->getContext();
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CommentOverrideOnNonOverrideConstant,
                    $context->getLineNumberStart(),
                    (string)$constant->getFQSEN()
                );
            }
        }
    }

    /**
     * @param array<string, Property> $original_declared_properties
     */
    private static function analyzePropertyOverrides(CodeBase $code_base, array $original_declared_properties): void
    {
        foreach ($original_declared_properties as $property) {
            if ($property->isOverrideIntended() && !$property->isOverride()) {
                if ($property->checkHasSuppressIssueAndIncrementCount(Issue::CommentOverrideOnNonOverrideProperty)) {
                    continue;
                }
                $context = $property->getContext();
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CommentOverrideOnNonOverrideProperty,
                    $context->getLineNumberStart(),
                    (string)$property->getFQSEN()
                );
            }
        }
    }

    /**
     * This method should be called after hydration
     * @throws RecursionDepthException for deep class hierarchies
     */
    final public function analyze(CodeBase $code_base): void
    {
        if ($this->isPHPInternal()) {
            return;
        }

        // Make sure the parent classes exist
        ClassInheritanceAnalyzer::analyzeClassInheritance(
            $code_base,
            $this
        );

        DuplicateClassAnalyzer::analyzeDuplicateClass(
            $code_base,
            $this
        );

        ParentConstructorCalledAnalyzer::analyzeParentConstructorCalled(
            $code_base,
            $this
        );

        PropertyTypesAnalyzer::analyzePropertyTypes(
            $code_base,
            $this
        );

        ClassConstantTypesAnalyzer::analyzeClassConstantTypes(
            $code_base,
            $this
        );

        // Analyze this class to make sure that we don't have conflicting
        // types between similar inherited methods.
        CompositionAnalyzer::analyzeComposition(
            $code_base,
            $this
        );

        PropertyHookAnalyzer::analyzePropertyHooks(
            $code_base,
            $this
        );

        $this->analyzeTraitUse($code_base);

        $this->analyzeTemplateVariance($code_base);

        $this->analyzeInheritedMethods($code_base);

        $this->analyzeAndUpdateEnum($code_base);

        // Let any configured plugins analyze the class
        ConfigPluginSet::instance()->analyzeClass(
            $code_base,
            $this
        );
    }

    private function analyzeInheritedMethods(CodeBase $code_base): void
    {
        if (!$this->isClass()) {
            return;
        }
        if ($this->isAbstract()) {
            return;
        }

        foreach ($this->getMethodEntryMap($code_base) as $lowercase_name => $method) {
            if ($method instanceof InheritedMethodLink) {
                // A lazily inherited method is never the defining method: check its template, which has the same
                // flags, defining FQSEN and context as the copy (see LazyInheritedMethods)
                $method = $method->registry->templateOf($method, (string)$lowercase_name);
            } elseif ($method->getRealDefiningFQSEN() === $method->getFQSEN()) {
                continue;
            }
            if ($method->isPHPDocAbstract() && !$method->isPrivate()) {
                Issue::maybeEmit(
                    $code_base,
                    $this->getContext(),
                    Issue::CommentAbstractOnInheritedMethod,
                    $this->getContext()->getLineNumberStart(),
                    $this->fqsen,
                    $method->getRealDefiningFQSEN(),
                    $method->getContext()->getFile(),
                    $method->getContext()->getLineNumberStart(),
                    '@abstract'
                );
            }
        }
    }

    /**
     * Validate trait usage in this class/interface.
     * - Interfaces cannot use traits (PHP fatal error)
     * - Readonly classes cannot use traits with non-readonly properties (PHP 8.2+ fatal error)
     * - Trait constant redefinitions must be compatible (PHP 8.2+ fatal error)
     */
    private function analyzeTraitUse(CodeBase $code_base): void
    {
        // Check if this class uses any traits
        $trait_fqsen_list = $this->trait_fqsen_list;
        if (!$trait_fqsen_list) {
            return;
        }

        // Interfaces cannot use traits at all
        if ($this->isInterface()) {
            Issue::maybeEmit(
                $code_base,
                $this->getContext(),
                Issue::InvalidTraitUse,
                $this->getContext()->getLineNumberStart(),
                "Interfaces may not use traits"
            );
            return;
        }

        // Check readonly class restrictions
        if ($this->isReadonly()) {
            foreach ($trait_fqsen_list as $trait_fqsen) {
                if (!$code_base->hasClassWithFQSEN($trait_fqsen)) {
                    continue;
                }
                $trait = $code_base->getClassByFQSENWithoutHydrating($trait_fqsen);
                $trait->hydrate($code_base);

                // Check if trait has any non-readonly properties
                foreach ($trait->getPropertyMap($code_base) as $property) {
                    if ($property->getPhanFlags() & Flags::IS_FROM_MIXIN_OR_REQUIRE_ANNOTATION) {
                        // Not declared by the trait: a copy for its (at)mixin, or a property of the class or interface of its (at)require-extends or (at)require-implements
                        continue;
                    }
                    if ($property->isFromPHPDoc()) {
                        // A magic property from (at)property, (at)property-read or (at)property-write is not a declaration
                        continue;
                    }
                    if (!$property->isReadOnlyReal()) {
                        Issue::maybeEmit(
                            $code_base,
                            $this->getContext(),
                            Issue::InvalidTraitUse,
                            $this->getContext()->getLineNumberStart(),
                            "Readonly class {$this->fqsen} cannot use trait {$trait_fqsen} with non-readonly property {$property->getName()}"
                        );
                        // Only emit once per trait
                        break;
                    }
                }
            }
        }

        // Check for incompatible constant redefinitions in PHP 8.2+
        $this->analyzeTraitConstantCompatibility($code_base);
    }

    /**
     * Check for incompatible trait constant redefinitions (PHP 8.2+).
     * This detects fatal errors caused by:
     * - Multiple traits defining the same constant
     * - Class redefining trait constant with different visibility or value
     * - Parent class and trait having conflicting constants
     */
    private function analyzeTraitConstantCompatibility(CodeBase $code_base): void
    {
        $trait_fqsen_list = $this->trait_fqsen_list;
        if (!$trait_fqsen_list) {
            return;
        }

        // Build a map of constant name -> list of (source_fqsen, constant) pairs
        $constant_sources = [];

        // Collect constants from all traits
        foreach ($trait_fqsen_list as $trait_fqsen) {
            if (!$code_base->hasClassWithFQSEN($trait_fqsen)) {
                continue;
            }
            $trait = $code_base->getClassByFQSENWithoutHydrating($trait_fqsen);
            $trait->hydrate($code_base);

            // The constants of the trait include those it gets from the traits it uses: PHP checks them against the constants
            // of this class and of its other traits as constants of the trait, e.g. "P and Outer define the same constant".
            // The same constant reached through two traits is compatible with itself (see areConstantsCompatible()).
            $trait_class_fqsen = $trait->getFQSEN();
            // The traits that the trait uses, directly or through other traits (computed when a constant of another class turns up)
            $used_trait_ids = null;
            foreach ($trait->getConstantMap($code_base) as $constant) {
                $name = $constant->getName();
                // Skip magic ::class constant (it's not a real class constant in PHP)
                if ($name === 'class') {
                    continue;
                }
                // Only the constants that the trait gets through `use` statements are its constants in PHP. A trait with `@extends`
                // or `@inherits` in its PHPDoc also has the constants of that class, including those the class gets from its traits.
                $declaring_fqsen = $constant->getRealDefiningFQSEN()->getFullyQualifiedClassName();
                if ($declaring_fqsen !== $trait_class_fqsen) {
                    $used_trait_ids ??= self::getIdsOfTraitsUsedBy($code_base, $trait);
                    if (!isset($used_trait_ids[\spl_object_id($declaring_fqsen)])) {
                        continue;
                    }
                }
                if (!isset($constant_sources[$name])) {
                    $constant_sources[$name] = [];
                }
                $constant_sources[$name][] = [$trait_fqsen, $constant];
            }
        }

        // Check for conflicts between multiple traits
        foreach ($constant_sources as $name => $sources) {
            if (count($sources) > 1) {
                // Multiple traits define the same constant - check if they're compatible
                $first_source = $sources[0];
                // @phan-suppress-next-line PhanSuspiciousTruthyCondition
                if (!$first_source) {
                    continue;
                }
                [$first_fqsen, $first_constant] = $first_source;
                if (!$first_constant instanceof ClassConstant) {
                    continue;
                }
                for ($i = 1; $i < count($sources); $i++) {
                    $other_source = $sources[$i];
                    // @phan-suppress-next-line PhanSuspiciousTruthyCondition
                    if (!$other_source) {
                        continue;
                    }
                    [$other_fqsen, $other_constant] = $other_source;
                    if (!$other_constant instanceof ClassConstant) {
                        continue;
                    }
                    if (!$this->areConstantsCompatible($code_base, $first_constant, $other_constant)) {
                        Issue::maybeEmit(
                            $code_base,
                            $this->getContext(),
                            Issue::IncompatibleCompositionConstant,
                            $this->getContext()->getLineNumberStart(),
                            (string)$first_fqsen,
                            (string)$other_fqsen,
                            $name,
                            $this->fqsen,
                            $this->getContext()->getFile(),
                            $this->getContext()->getLineNumberStart()
                        );
                        break;
                    }
                }
            }
        }

        // Check for conflicts between class constants and trait constants
        $class_constant_map = $this->getConstantMap($code_base);
        foreach ($constant_sources as $name => $sources) {
            if (isset($class_constant_map[$name])) {
                $class_constant = $class_constant_map[$name];
                // Check if this constant is defined in this class (not inherited from parent)
                $defining_fqsen = $class_constant->getDefiningFQSEN();
                if ($defining_fqsen->getFullyQualifiedClassName()->__toString() === $this->fqsen->__toString()) {
                    // Class has this constant - check if it was explicitly redefined or just inherited from trait
                    $source = $sources[0];
                    // @phan-suppress-next-line PhanSuspiciousTruthyCondition
                    if (!$source) {
                        continue;
                    }
                    [$trait_fqsen, $trait_constant] = $source;
                    if (!$trait_constant instanceof ClassConstant) {
                        continue;
                    }
                    // If the class constant is compatible with the trait constant, it's likely just inherited
                    // from the trait (not explicitly redefined). Only emit an error if they're incompatible,
                    // which indicates the class tried to redefine it with a different visibility or value.
                    if (!$this->areConstantsCompatible($code_base, $class_constant, $trait_constant)) {
                        Issue::maybeEmit(
                            $code_base,
                            $this->getContext(),
                            Issue::IncompatibleCompositionConstant,
                            $this->getContext()->getLineNumberStart(),
                            $this->fqsen,
                            (string)$trait_fqsen,
                            $name,
                            $this->fqsen,
                            $this->getContext()->getFile(),
                            $this->getContext()->getLineNumberStart()
                        );
                    }
                }
            }
        }

        // Check for conflicts between parent class constants and trait constants.
        if ($this->parent_type) {
            $parent_fqsen = $this->parent_type->asFQSEN();
            if ($parent_fqsen instanceof \Phan\Language\FQSEN\FullyQualifiedClassName && $code_base->hasClassWithFQSEN($parent_fqsen)) {
                $parent = $code_base->getClassByFQSENWithoutHydrating($parent_fqsen);
                $parent->hydrate($code_base);
                $parent_constants = $parent->getConstantMap($code_base);

                foreach ($constant_sources as $name => $sources) {
                    if (isset($parent_constants[$name])) {
                        // A constant declared in the class itself overrides the parent constant
                        // (its conflicts with the trait constant are checked above).
                        if (isset($class_constant_map[$name]) && $class_constant_map[$name]->getRealDefiningFQSEN()->getFullyQualifiedClassName() === $this->fqsen) {
                            continue;
                        }
                        $source = $sources[0];
                        // @phan-suppress-next-line PhanSuspiciousTruthyCondition
                        if (!$source) {
                            continue;
                        }
                        [$trait_fqsen, $trait_constant] = $source;
                        if (!$trait_constant instanceof ClassConstant) {
                            continue;
                        }
                        if ($this->isTraitConstantConflictingWith($code_base, $trait_constant, $parent_constants[$name], false)) {
                            Issue::maybeEmit(
                                $code_base,
                                $this->getContext(),
                                Issue::IncompatibleCompositionConstant,
                                $this->getContext()->getLineNumberStart(),
                                (string)$parent_fqsen,
                                (string)$trait_fqsen,
                                $name,
                                $this->fqsen,
                                $this->getContext()->getFile(),
                                $this->getContext()->getLineNumberStart()
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Returns the traits that $trait uses, directly or through the traits it uses, as the set of spl_object_id() of their FQSENs.
     *
     * @return array<int,true>
     */
    private static function getIdsOfTraitsUsedBy(CodeBase $code_base, Clazz $trait): array
    {
        $result = [];
        $queue = [$trait];
        while ($queue) {
            $current = \array_pop($queue);
            foreach ($current->getTraitFQSENList() as $used_trait_fqsen) {
                if (!$code_base->hasClassWithFQSEN($used_trait_fqsen)) {
                    continue;
                }
                $used_trait = $code_base->getClassByFQSENWithoutHydrating($used_trait_fqsen);
                $id = \spl_object_id($used_trait->getFQSEN());
                // Each trait is visited once, also if traits use each other
                if (!isset($result[$id])) {
                    $result[$id] = true;
                    $queue[] = $used_trait;
                }
            }
        }
        return $result;
    }

    /**
     * Returns true if PhanIncompatibleCompositionConstant is reported for $trait_constant, a constant that this class imports
     * from a trait, and $other_constant, the constant with the same name of another trait used by this class
     * (if $other_is_trait is true) or of the parent class of this class (otherwise).
     * The caller checks that this class does not declare the constant itself.
     *
     * Constants of two traits conflict in every PHP version unless they are compatible.
     * Before PHP 8.5, trait constants were bound after parent class inheritance, so an inherited
     * non-private parent constant conflicted with a trait constant unless they were compatible.
     * From PHP 8.5 on, trait constants override parent class constants like class constants.
     *
     * @internal used by ClassConstantTypesAnalyzer
     */
    public function isTraitConstantConflictingWith(
        CodeBase $code_base,
        ClassConstant $trait_constant,
        ClassConstant $other_constant,
        bool $other_is_trait
    ): bool {
        if (!$other_is_trait) {
            if ($other_constant->isPrivate() || Config::get_closest_minimum_target_php_version_id() >= 80500) {
                return false;
            }
        }
        return !$this->areConstantsCompatible($code_base, $other_constant, $trait_constant, !$other_is_trait);
    }

    /**
     * Check if two constants with the same name are compatible in the composition of this class or trait
     * (same visibility, final modifier, declared type, and value).
     * In PHP 8.2+, constants with different visibility, modifiers, types, or values cannot coexist in composition.
     *
     * @param ClassConstant $const1 the first constant to compare
     * @param ClassConstant $const2 the second constant to compare
     * @param bool $const1_is_inherited true if $const1 is a constant that this class inherits from its parent class
     * @return bool true if constants are compatible
     */
    private function areConstantsCompatible(CodeBase $code_base, ClassConstant $const1, ClassConstant $const2, bool $const1_is_inherited = false): bool
    {
        if ($const1->getRealDefiningFQSEN() === $const2->getRealDefiningFQSEN()) {
            return true;
        }

        // Check visibility and final modifier compatibility
        if ($const1->isPrivate() !== $const2->isPrivate() ||
            $const1->isProtected() !== $const2->isProtected() ||
            $const1->isPublic() !== $const2->isPublic() ||
            $const1->isFinal() !== $const2->isFinal()) {
            return false;
        }

        // Check declared type compatibility (composition requires invariant declared types, not covariance).
        // For internal constants when targeting PHP 8.3, reflected or stubbed types may reflect PHP 8.4+.
        $skip_internal_type_check = ($const1->isPHPInternal() || $const2->isPHPInternal())
            && Config::get_closest_target_php_version_id() < 80400;
        if (!$skip_internal_type_check) {
            if ($const1->hasDeclaredType() !== $const2->hasDeclaredType()) {
                return false;
            }
            // Types containing `self` are not compared. PHP resolves `self` in the type of the constant that the composing class
            // or trait already has against the composing class or trait, and `self` in the type of the trait constant against its trait.
            // A class that is not loaded yet passes the check, so the result depends on the order in which classes are loaded.
            if ($const1->hasDeclaredType() && !$const1->hasSelfInDeclaredType() && !$const2->hasSelfInDeclaredType()) {
                $type1 = self::canonicalizeDeclaredConstantType($code_base, $const1->getUnionType()->getRealUnionType());
                $type2 = self::canonicalizeDeclaredConstantType($code_base, $const2->getUnionType()->getRealUnionType());
                if (!$type1->isEqualTo($type2)
                    && !($type1->isStrictSubtypeOf($code_base, $type2) && $type2->isStrictSubtypeOf($code_base, $type1))
                ) {
                    return false;
                }
            }
        }

        $node1 = $const1->getNodeForValue();
        $node2 = $const2->getNodeForValue();

        // If both have no nodes or both nodes are identical, they're compatible
        if ($node1 === $node2) {
            return true;
        }

        // If one has a node and the other doesn't, they're incompatible
        if ($node1 === null || $node2 === null) {
            return false;
        }

        // PHP evaluates both values and compares them with `===`.
        self::$class_names_of_unknown_case = [];
        self::$evaluation_budget = self::EVALUATION_BUDGET;
        try {
            $value1 = $this->evaluateConstantValueInComposition($code_base, $const1, $node1, $const1_is_inherited);
            $value2 = $this->evaluateConstantValueInComposition($code_base, $const2, $node2, false);
        } catch (NodeException) {
            // PHP throws an Error when it evaluates one of the values, and rejects the composition
            return false;
        } catch (Error) {
            // An operation that Phan evaluated threw: Phan does not know the value
            return true;
        }
        if ($value1 instanceof Node || $value2 instanceof Node) {
            // Phan does not know one of the values, which may be the same as the other one
            return true;
        }
        if ($value1 === $value2) {
            return true;
        }
        // Phan may know a class name with another letter case than PHP (see evaluateClassName()). The values may be the same in PHP
        // if they differ only in the letter case of strings that are such a class name.
        return self::$class_names_of_unknown_case !== []
            && self::lowercaseClassNamesOfUnknownCase($value1) === self::lowercaseClassNamesOfUnknownCase($value2);
    }

    /**
     * The class names that evaluateClassName() gave in the current comparison with a letter case that may differ from PHP's,
     * in lowercase. Reset before the values of two constants are compared.
     * @var array<string,true>
     */
    private static $class_names_of_unknown_case = [];

    /**
     * Returns $value (an evaluated constant value) with each string and string key whose lowercase form is in
     * $class_names_of_unknown_case changed to that lowercase form. Other strings keep their letter case.
     * Keys that become the same are one key, as in PHP: the element has the position of the first and the value of the last.
     *
     * @return EnumCase|array|bool|float|int|string|null
     */
    private static function lowercaseClassNamesOfUnknownCase(mixed $value): mixed
    {
        if (is_string($value)) {
            $lowercase_value = strtolower($value);
            return isset(self::$class_names_of_unknown_case[$lowercase_value]) ? $lowercase_value : $value;
        }
        if (!\is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $key => $element) {
            if (is_string($key)) {
                $lowercase_key = strtolower($key);
                if (isset(self::$class_names_of_unknown_case[$lowercase_key])) {
                    $key = $lowercase_key;
                }
            }
            $result[$key] = self::lowercaseClassNamesOfUnknownCase($element);
        }
        return $result;
    }

    /**
     * Returns the value of $constant as PHP evaluates it when it compares the value with the value of another constant
     * with the same name in the composition of this class or trait, or a Node if Phan does not know the value.
     *
     * `self` in the value of a constant of a trait is the class or trait using the trait (this class or trait),
     * and in the value of a constant of a class it is that class.
     *
     * PHP evaluates the value of a constant that this class inherits from its parent class (if $is_inherited is true)
     * in the scope of this class, unless the value was evaluated before: then it is the value in the scope of the class
     * the constant is bound to (see getClassOfConstantScope()). Phan does not know which, so the value is not known
     * if the two differ (e.g. for `self::class` in a constant of a trait, or `self::A` where this class declares its own `A`).
     *
     * @param mixed $node the value of $constant (see getNodeForValue())
     * @return Node|EnumCase|array|bool|float|int|string|null see evaluateConstantExpression()
     * @throws NodeException if PHP throws an Error when it evaluates the value
     */
    private function evaluateConstantValueInComposition(CodeBase $code_base, ClassConstant $constant, mixed $node, bool $is_inherited): mixed
    {
        if (!$is_inherited) {
            $self_fqsen = self::isConstantOfTrait($code_base, $constant)
                ? $this->fqsen
                : $constant->getRealDefiningFQSEN()->getFullyQualifiedClassName();
            return self::evaluateConstantValueWithSelf($code_base, $constant, $node, $self_fqsen);
        }
        $value = self::evaluateConstantValueWithSelf($code_base, $constant, $node, self::getClassOfConstantScope($code_base, $constant));
        if (!$node instanceof Node || $value instanceof Node || !self::hasSelfOrParentName($node)) {
            // The value is the same in both scopes: a constant that it refers to is evaluated in the scope it is bound to
            return $value;
        }
        return self::evaluateConstantValueWithSelf($code_base, $constant, $node, $this->fqsen) === $value ? $value : $node;
    }

    /**
     * Returns true if the constant expression $node contains `self` or `parent` (e.g. `self::X` or `parent::class`).
     */
    private static function hasSelfOrParentName(Node $node): bool
    {
        if ($node->kind === ast\AST_NAME) {
            $name = $node->children['name'];
            return is_string($name) && (\strcasecmp($name, 'self') === 0 || \strcasecmp($name, 'parent') === 0);
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::hasSelfOrParentName($child)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the value of $constant (see evaluateConstantValueInComposition()), where `self` is $self_fqsen.
     *
     * @param mixed $node the value of $constant (see getNodeForValue())
     * @return Node|EnumCase|array|bool|float|int|string|null see evaluateConstantExpression()
     * @throws NodeException if PHP throws an Error when it evaluates the value
     */
    private static function evaluateConstantValueWithSelf(CodeBase $code_base, ClassConstant $constant, mixed $node, FullyQualifiedClassName $self_fqsen): mixed
    {
        $value = self::evaluateConstantExpression($code_base, $constant->getContext(), $self_fqsen, $node, 0);
        $converted_value = self::convertToDeclaredFloatType($constant, $value);
        // PHP converts the value of a typed constant when it can evaluate the value at compile time, which it always can for a value
        // without class constants. It compares a value that it evaluates later (e.g. with `self::X` in a trait) without converting it.
        // Phan does not know which class constants PHP replaces at compile time.
        if (is_int($value) && !is_int($converted_value) && $node instanceof Node && self::hasClassConstantReference($node)) {
            return $node;
        }
        return $converted_value;
    }

    /**
     * Returns the class in whose scope PHP evaluates the value of $constant when it fetches the constant: the class that
     * declares it, or for a constant of a trait, the class that imports it from the trait. That is not the class
     * that $constant belongs to if it inherits $constant.
     */
    private static function getClassOfConstantScope(CodeBase $code_base, ClassConstant $constant): FullyQualifiedClassName
    {
        $class_fqsen = $constant->getFQSEN()->getFullyQualifiedClassName();
        if (!self::isConstantOfTrait($code_base, $constant) || !$code_base->hasClassWithFQSEN($class_fqsen)) {
            return $constant->getRealDefiningFQSEN()->getFullyQualifiedClassName();
        }
        return ClassConstantTypesAnalyzer::getClassBindingSelfOfConstant($code_base, $code_base->getClassByFQSEN($class_fqsen), $constant)->getFQSEN();
    }

    /**
     * Returns $value converted to float if it is an int and $constant has a declared type that accepts float and not int,
     * as PHP converts the value of such a constant (`const float C = 1;` is 1.0). PHP converts no other values of constants:
     * a value that the declared type does not accept is an error.
     *
     * @param Node|EnumCase|array|bool|float|int|string|null $value
     * @return Node|EnumCase|array|bool|float|int|string|null
     */
    private static function convertToDeclaredFloatType(ClassConstant $constant, mixed $value): mixed
    {
        if (!is_int($value) || !$constant->hasDeclaredType()) {
            return $value;
        }
        $accepts_float = false;
        foreach ($constant->getUnionType()->getRealTypeSet() as $type) {
            if ($type instanceof IntType || $type instanceof MixedType) {
                return $value;
            }
            if ($type instanceof FloatType) {
                $accepts_float = true;
            }
        }
        return $accepts_float ? (float)$value : $value;
    }

    /**
     * Returns true if the constant expression $node contains a class constant (`X::C`, not `X::class`).
     */
    private static function hasClassConstantReference(Node $node): bool
    {
        if ($node->kind === ast\AST_CLASS_CONST) {
            return true;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::hasClassConstantReference($child)) {
                return true;
            }
        }
        return false;
    }

    /** The maximum number of class constants that evaluateConstantExpression() follows to evaluate a value */
    private const MAX_CONSTANT_REFERENCE_DEPTH = 10;

    /**
     * The number of nodes and array elements that evaluateConstantExpression() evaluates for the two values of one comparison
     * before it gives up (the value is not known). A constant referenced several times is evaluated each time, so the depth limit
     * alone does not bound the work: `const C1 = self::C0 + self::C0 + ...` over ten levels has billions of nodes.
     */
    private const EVALUATION_BUDGET = 3000;

    /**
     * The number of nodes that evaluateConstantExpression() may still evaluate in the current comparison (see EVALUATION_BUDGET)
     * @var int
     */
    private static $evaluation_budget = 0;

    /**
     * Returns the value of the constant expression $node of a class constant declared in $context, where `self` is $self_fqsen,
     * or a Node if Phan does not know the value. An enum case is represented by its EnumCase.
     *
     * This evaluates literals, `null`, `true`, `false`, `__LINE__`, `X::class`, arrays, the unary and binary operators supported
     * by InferValue, the integer operators (`%`, `|`, `&`, `^`, `<<`, `>>` and `~`) on integers, and references to class constants
     * and enum cases.
     * A global constant (other than `null`, `true` and `false`) may have another value in the PHP version or environment
     * that runs the code, and is not evaluated.
     *
     * @param mixed $node a node or a literal, or the value of an internal constant
     * @return Node|EnumCase|array|bool|float|int|string|null the value, or a Node if Phan does not know the value
     * @throws NodeException if PHP throws an Error when it evaluates $node
     */
    private static function evaluateConstantExpression(
        CodeBase $code_base,
        Context $context,
        FullyQualifiedClassName $self_fqsen,
        mixed $node,
        int $depth
    ): mixed {
        if (!$node instanceof Node) {
            // A literal, or the value of an internal constant
            return $node;
        }
        if (--self::$evaluation_budget < 0) {
            return $node;
        }
        switch ($node->kind) {
            case ast\AST_CONST:
                $name_node = $node->children['name'];
                // `namespace\true` is a constant of the namespace, which can be defined with define(). `true` and `\true` are the literal.
                if (!$name_node instanceof Node || ($name_node->flags & ast\flags\NAME_RELATIVE)) {
                    return $node;
                }
                $name = $name_node->children['name'];
                switch (is_string($name) ? strtolower($name) : '') {
                    case 'null':
                        return null;
                    case 'true':
                        return true;
                    case 'false':
                        return false;
                }
                return $node;
            case ast\AST_ARRAY:
                if (ASTSimplifier::isTrimmedArray($node)) {
                    // Phan keeps some of the elements of a large array of literals (see the setting ast_trim_max_elements_per_level)
                    return $node;
                }
                $result = [];
                // The largest integer key so far (null if there is none), which determines the key of an appended element
                $max_int_key = null;
                foreach ($node->children as $element) {
                    if (!$element instanceof Node || --self::$evaluation_budget < 0) {
                        return $node;
                    }
                    if ($element->kind === ast\AST_UNPACK) {
                        $value = self::evaluateConstantExpression($code_base, $context, $self_fqsen, $element->children['expr'], $depth);
                        if (!\is_array($value)) {
                            return $node;
                        }
                        // Unpacking appends the elements with integer keys and sets the elements with string keys
                        foreach ($value as $key => $element_value) {
                            if (!self::addToConstantArray($result, $max_int_key, is_int($key) ? null : $key, $element_value)) {
                                return $node;
                            }
                        }
                        continue;
                    }
                    $value = self::evaluateConstantExpression($code_base, $context, $self_fqsen, $element->children['value'], $depth);
                    if ($value instanceof Node) {
                        return $node;
                    }
                    $key_node = $element->children['key'];
                    $key = null;
                    if ($key_node !== null) {
                        $key = self::evaluateConstantExpression($code_base, $context, $self_fqsen, $key_node, $depth);
                        if (!is_int($key) && !is_string($key)) {
                            // PHP converts a float, bool or null key, which is not done here
                            return $node;
                        }
                    }
                    if (!self::addToConstantArray($result, $max_int_key, $key, $value)) {
                        return $node;
                    }
                }
                return $result;
            case ast\AST_UNARY_OP:
                $operand = self::evaluateOperand($code_base, $context, $self_fqsen, $node->children['expr'], $depth);
                if ($node->flags === ast\flags\UNARY_BITWISE_NOT) {
                    // PHP also applies `~` to floats and to the bytes of strings, which is not evaluated here
                    return is_int($operand) ? ~$operand : $node;
                }
                // Unary operators are evaluated for scalars and null (an enum case is an object here)
                if ($operand !== null && !\is_scalar($operand)) {
                    return $node;
                }
                try {
                    $result = InferValue::computeUnaryOpResult($operand, $node->flags);
                } catch (Error) {
                    return $node;
                }
                return $result instanceof Node ? $node : $result;
            case ast\AST_BINARY_OP:
                $left = self::evaluateOperand($code_base, $context, $self_fqsen, $node->children['left'], $depth);
                // PHP does not evaluate the right operand of these operators when the left operand determines the result.
                // When Phan does not know the left operand, the right operand is not evaluated either: it could throw.
                switch ($node->flags) {
                    case ast\flags\BINARY_BOOL_AND:
                        if ($left instanceof Node) {
                            return $node;
                        }
                        if (!(bool)$left) {
                            return false;
                        }
                        break;
                    case ast\flags\BINARY_BOOL_OR:
                        if ($left instanceof Node) {
                            return $node;
                        }
                        if ((bool)$left) {
                            return true;
                        }
                        break;
                    case ast\flags\BINARY_COALESCE:
                        if ($left instanceof Node) {
                            return $node;
                        }
                        if ($left !== null) {
                            return $left;
                        }
                        break;
                }
                $right = self::evaluateOperand($code_base, $context, $self_fqsen, $node->children['right'], $depth);
                switch ($node->flags) {
                    case ast\flags\BINARY_MOD:
                    case ast\flags\BINARY_BITWISE_OR:
                    case ast\flags\BINARY_BITWISE_AND:
                    case ast\flags\BINARY_BITWISE_XOR:
                    case ast\flags\BINARY_SHIFT_LEFT:
                    case ast\flags\BINARY_SHIFT_RIGHT:
                        // PHP also applies these operators to floats and numeric strings (and the bitwise operators to the bytes
                        // of two strings), which is not evaluated here
                        if (!is_int($left) || !is_int($right)) {
                            return $node;
                        }
                        try {
                            return match ($node->flags) {
                                ast\flags\BINARY_MOD => $left % $right,
                                ast\flags\BINARY_BITWISE_OR => $left | $right,
                                ast\flags\BINARY_BITWISE_AND => $left & $right,
                                ast\flags\BINARY_BITWISE_XOR => $left ^ $right,
                                ast\flags\BINARY_SHIFT_LEFT => $left << $right,
                                default => $left >> $right,
                            };
                        } catch (ArithmeticError) {
                            // `%` by zero or a shift by a negative number
                            return $node;
                        }
                }
                // Binary operators are evaluated for scalars and null, and `+` for two arrays
                if (\is_array($left) && \is_array($right)) {
                    if ($node->flags !== ast\flags\BINARY_ADD) {
                        return $node;
                    }
                } elseif (($left !== null && !\is_scalar($left)) || ($right !== null && !\is_scalar($right))) {
                    return $node;
                }
                try {
                    $result = InferValue::computeBinaryOpResult($left, $right, $node->flags);
                } catch (Error) {
                    return $node;
                }
                return $result instanceof Node ? $node : $result;
            case ast\AST_CLASS_NAME:
                return self::evaluateClassName($code_base, $context, $self_fqsen, $node);
            case ast\AST_MAGIC_CONST:
                // PHP replaces __LINE__ with the line number when it compiles the code. The values of the other magic constants
                // depend on the path of the file or, in a trait, on the class using the trait.
                return $node->flags === ast\flags\MAGIC_LINE ? $node->lineno : $node;
            case ast\AST_CLASS_CONST:
                if ($depth >= self::MAX_CONSTANT_REFERENCE_DEPTH) {
                    return $node;
                }
                $constant = self::getClassConstantOfConstantExpression($code_base, $context, $self_fqsen, $node);
                if (!$constant) {
                    return $node;
                }
                if ($constant instanceof EnumCase) {
                    return $constant;
                }
                // PHP evaluates the value of a constant that it fetches in the scope of the class the constant is bound to,
                // whether or not it evaluated the constant before, and converts it to the declared type of the constant
                return self::convertToDeclaredFloatType(
                    $constant,
                    self::evaluateConstantExpression(
                        $code_base,
                        $constant->getContext(),
                        self::getClassOfConstantScope($code_base, $constant),
                        $constant->getNodeForValue(),
                        $depth + 1
                    )
                );
        }
        return $node;
    }

    /**
     * Sets $value at $key in $array, an array that a constant expression builds, or appends it if $key is null, as PHP 8.1+ does
     * for an array in a constant expression: an appended element gets the largest integer key so far plus one, or 0 if there is none.
     * (`$array[] = ...` gives 0 after negative keys before PHP 8.3, so this does not use it.) A numeric string key is an integer key.
     * Returns false if PHP throws because the next key would be greater than PHP_INT_MAX.
     *
     * @param array<mixed,mixed> $array
     * @param ?int $max_int_key the largest integer key of $array, or null if it has none
     */
    private static function addToConstantArray(array &$array, ?int &$max_int_key, int|string|null $key, mixed $value): bool
    {
        if ($key === null) {
            if ($max_int_key === \PHP_INT_MAX) {
                // "Cannot add element to the array as the next element is already occupied"
                return false;
            }
            $key = $max_int_key === null ? 0 : $max_int_key + 1;
        } elseif (is_string($key) && (string)(int)$key === $key) {
            $key = (int)$key;
        }
        $array[$key] = $value;
        if (is_int($key) && ($max_int_key === null || $key > $max_int_key)) {
            $max_int_key = $key;
        }
        return true;
    }

    /**
     * Returns the value of $node, an operand of an operator (see evaluateConstantExpression()), or $node if Phan does not know it.
     * The value is not known if its evaluation gave a class name whose letter case Phan does not know (see evaluateClassName()):
     * the result of the operator may depend on it.
     *
     * @return Node|EnumCase|array|bool|float|int|string|null
     * @throws NodeException if PHP throws an Error when it evaluates $node
     */
    private static function evaluateOperand(CodeBase $code_base, Context $context, FullyQualifiedClassName $self_fqsen, mixed $node, int $depth): mixed
    {
        $outer_class_names_of_unknown_case = self::$class_names_of_unknown_case;
        self::$class_names_of_unknown_case = [];
        try {
            $value = self::evaluateConstantExpression($code_base, $context, $self_fqsen, $node, $depth);
            return self::$class_names_of_unknown_case !== [] && $node instanceof Node ? $node : $value;
        } finally {
            self::$class_names_of_unknown_case = $outer_class_names_of_unknown_case;
        }
    }

    /**
     * Returns the string that PHP gives for $node, a node of kind AST_CLASS_NAME (`X::class`) in a constant expression declared
     * in $context, where `self` is $self_fqsen, or $node if it is not known. The class does not have to exist.
     *
     * PHP resolves a name with the namespace and the `use` statements of the code that declares the constant, and keeps
     * the letters as they are written there. Phan knows the target of a `use` statement and the names of the classes of `self`
     * and `parent` with the letter case it saw first, so that case may differ from PHP's: such a name is added to
     * $class_names_of_unknown_case (see areConstantsCompatible()).
     */
    private static function evaluateClassName(CodeBase $code_base, Context $context, FullyQualifiedClassName $self_fqsen, Node $node): Node|string
    {
        $class_node = $node->children['class'];
        if (!$class_node instanceof Node || $class_node->kind !== ast\AST_NAME) {
            return $node;
        }
        $name = $class_node->children['name'];
        if (!is_string($name)) {
            return $node;
        }
        switch (strtolower($name)) {
            case 'self':
                $class_fqsen = self::getClassOfSelfInClassName($code_base, $context, $self_fqsen);
                break;
            case 'parent':
                $self_class_fqsen = self::getClassOfSelfInClassName($code_base, $context, $self_fqsen);
                if (!$code_base->hasClassWithFQSEN($self_class_fqsen)) {
                    return $node;
                }
                $self_class = $code_base->getClassByFQSEN($self_class_fqsen);
                if (!$self_class->hasParentType()) {
                    return $node;
                }
                $class_fqsen = $self_class->getParentClassFQSEN();
                break;
            case 'static':
                // Not allowed in constant expressions
                return $node;
            default:
                if ($class_node->flags & ast\flags\NAME_NOT_FQ) {
                    $parts = \explode('\\', $name, 2);
                    if ($context->hasNamespaceMapFor(ast\flags\USE_NORMAL, $parts[0])) {
                        $class_name = \ltrim((string)$context->getNamespaceMapFor(ast\flags\USE_NORMAL, $parts[0]), '\\')
                            . (isset($parts[1]) ? '\\' . $parts[1] : '');
                        self::$class_names_of_unknown_case[strtolower($class_name)] = true;
                        return $class_name;
                    }
                    return \ltrim(\rtrim($context->getNamespace(), '\\') . '\\' . $name, '\\');
                }
                if ($class_node->flags & ast\flags\NAME_RELATIVE) {
                    return \ltrim(\rtrim($context->getNamespace(), '\\') . '\\' . $name, '\\');
                }
                return $name;
        }
        $class_name = \ltrim((string)$class_fqsen, '\\');
        self::$class_names_of_unknown_case[strtolower($class_name)] = true;
        return $class_name;
    }

    /**
     * Returns the class that `self` is in `self::class` and `parent::class` in a constant expression declared in $context:
     * PHP resolves them when it compiles the code in a class or an interface (as the class or interface that declares the constant),
     * and when it evaluates the value in a trait ($self_fqsen).
     */
    private static function getClassOfSelfInClassName(CodeBase $code_base, Context $context, FullyQualifiedClassName $self_fqsen): FullyQualifiedClassName
    {
        if (!$context->isInClassScope()) {
            return $self_fqsen;
        }
        $declaring_fqsen = $context->getClassFQSEN();
        if (!$code_base->hasClassWithFQSEN($declaring_fqsen) || $code_base->getClassByFQSEN($declaring_fqsen)->isTrait()) {
            return $self_fqsen;
        }
        return $declaring_fqsen;
    }

    /**
     * Returns the class constant or enum case that $node (a node of kind AST_CLASS_CONST in a constant expression declared
     * in $context, where `self` is $self_fqsen) refers to, or null if it is not known.
     * This does not emit issues: they are emitted where the constant expression is analyzed.
     *
     * @throws NodeException if the constant is accessed through a trait: PHP 8.2+ throws "Cannot access trait constant T::X directly",
     * also for `self::X` when PHP checks the constants of a trait that uses another trait (`self` is that trait)
     */
    private static function getClassConstantOfConstantExpression(
        CodeBase $code_base,
        Context $context,
        FullyQualifiedClassName $self_fqsen,
        Node $node
    ): ?ClassConstant {
        $class_node = $node->children['class'];
        $name = $node->children['const'];
        if (!is_string($name) || !$class_node instanceof Node || $class_node->kind !== ast\AST_NAME) {
            return null;
        }
        $class_name = $class_node->children['name'];
        if (!is_string($class_name)) {
            return null;
        }
        try {
            switch (strtolower($class_name)) {
                case 'self':
                    $class_fqsen = $self_fqsen;
                    break;
                case 'parent':
                    if (!$code_base->hasClassWithFQSEN($self_fqsen)) {
                        return null;
                    }
                    $self_class = $code_base->getClassByFQSEN($self_fqsen);
                    if (!$self_class->hasParentType()) {
                        return null;
                    }
                    $class_fqsen = $self_class->getParentClassFQSEN();
                    break;
                case 'static':
                    // Not allowed in constant expressions
                    return null;
                default:
                    if ($class_node->flags & ast\flags\NAME_NOT_FQ) {
                        $class_fqsen = FullyQualifiedClassName::fromNameInContext($class_name, $context);
                    } elseif ($class_node->flags & ast\flags\NAME_RELATIVE) {
                        $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString(\rtrim($context->getNamespace(), '\\') . '\\' . $class_name);
                    } else {
                        $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString('\\' . $class_name);
                    }
                    break;
            }
        } catch (FQSENException) {
            return null;
        }
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return null;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        if ($class->isTrait()) {
            throw new NodeException($node, 'Cannot access a trait constant directly');
        }
        return $class->getConstantMap($code_base)[$name] ?? null;
    }

    /**
     * Canonicalizes a declared constant type for PHP composition equality and for the covariance check of constant types:
     * - Expands `iterable` to `array|\Traversable`.
     * - Resolves class aliases to their canonical FQSEN.
     * - Normalizes nullable representations (`?T` vs `T|null`).
     *
     * @internal used by ClassConstantTypesAnalyzer
     */
    public static function canonicalizeDeclaredConstantType(CodeBase $code_base, UnionType $type): UnionType
    {
        $expanded = [];
        $changed = false;
        foreach ($type->getTypeSet() as $t) {
            if (\get_class($t) === IterableType::class) {
                $changed = true;
                $is_nullable = $t->isNullable();
                $expanded[] = ArrayType::instance($is_nullable);
                $expanded[] = Type::fromNamespaceAndName('\\', 'Traversable', $is_nullable);
            } else {
                $canonical = self::canonicalizeConstantTypePart($code_base, $t);
                if ($canonical !== $t) {
                    $changed = true;
                }
                $expanded[] = $canonical;
            }
        }
        if ($changed) {
            $type = UnionType::of($expanded);
        }
        return $type->asNormalizedTypes();
    }

    private static function canonicalizeConstantTypePart(CodeBase $code_base, Type $t): Type
    {
        if ($t instanceof IntersectionType) {
            $parts = [];
            $changed = false;
            foreach ($t->getTypeParts() as $part) {
                $canonical_part = self::canonicalizeConstantTypePart($code_base, $part);
                if ($canonical_part !== $part) {
                    $changed = true;
                }
                $parts[] = $canonical_part;
            }
            return $changed
                ? IntersectionType::createFromTypes($parts, $code_base, null, true)->withIsNullable($t->isNullable())
                : $t;
        }
        if ($t->isObjectWithKnownFQSEN()) {
            $fqsen = $t->asFQSEN();
            if ($fqsen instanceof FullyQualifiedClassName && $code_base->hasClassWithFQSEN($fqsen)) {
                $canonical_fqsen = $code_base->getClassByFQSENWithoutHydrating($fqsen)->getFQSEN();
                if ($canonical_fqsen !== $fqsen) {
                    return $canonical_fqsen->asType()->withIsNullable($t->isNullable());
                }
            }
        }
        return $t;
    }

    public function setDidFinishParsing(bool $did_finish_parsing): void
    {
        $this->did_finish_parsing = $did_finish_parsing;
    }

    /**
     * @var bool have the class constants been hydrated
     * (must be done before hydrating properties and methods to avoid recursive dependencies)
     */
    protected $are_constants_hydrated;

    /**
     * This method must be called before analysis
     * begins. It hydrates constants, but not properties/methods.
     */
    protected function hydrateConstants(CodeBase $code_base): void
    {
        if (!$this->did_finish_parsing) {
            return;
        }
        if ($this->are_constants_hydrated) {  // Same as isFirstExecution(), inlined due to being called frequently.
            return;
        }
        if (!$code_base->shouldHydrateRequestedElements()) {
            return;
        }
        $this->are_constants_hydrated = true;

        $this->hydrateConstantsOnce($code_base);
    }

    /**
     * This method must be called before analysis begins.
     * This is identical to hydrateConstants(),
     * but returns true only if this is the first time the element was hydrated.
     * (i.e. true if there may be newly added constants)
     */
    public function hydrateConstantsIndicatingFirstTime(CodeBase $code_base): bool
    {
        if (!$this->did_finish_parsing) {  // Is **this** class fully parsed
            return false;
        }
        if ($this->are_constants_hydrated) {  // Same as isFirstExecution(), inlined due to being called frequently.
            return false;
        }
        if (!$code_base->shouldHydrateRequestedElements()) {
            return false;
        }
        $this->are_constants_hydrated = true;

        $this->hydrateConstantsOnce($code_base);
        return true;
    }

    /**
     * This method must be called before analysis
     * begins.
     * @override
     */
    public function hydrate(CodeBase $code_base): void
    {
        if (!$this->did_finish_parsing) {
            return;
        }
        if ($this->is_hydrated) {  // Same as isFirstExecution(), inlined due to being called frequently.
            return;
        }
        if (!$code_base->shouldHydrateRequestedElements()) {
            return;
        }
        $this->is_hydrated = true;

        // (If hydrateOnce() throws, is_hydrating stays true, which only makes CodeBase::sawClassHydratedBeforeAncestor() more likely to be true.)
        $this->is_hydrating = true;
        ++self::$hydration_count;
        $this->hydrateOnce($code_base);
        $this->is_hydrating = false;
    }

    /**
     * This method must be called before analysis begins.
     * This is identical to hydrate(), but returns true only if this is the first time the element was hydrated.
     * @internal
     */
    public function hydrateIndicatingFirstTime(CodeBase $code_base): bool
    {
        if (!$this->did_finish_parsing) {
            return false;
        }
        if ($this->is_hydrated) {  // Same as isFirstExecution(), inlined due to being called frequently.
            return false;
        }
        if (!$code_base->shouldHydrateRequestedElements()) {
            return false;
        }
        $this->is_hydrated = true;

        $this->is_hydrating = true;
        ++self::$hydration_count;
        $this->hydrateOnce($code_base);
        $this->is_hydrating = false;
        return true;
    }

    /**
     * @return int the number of times that classes were hydrated so far (any class, for PHAN_VERIFY_SKIPPED_CHECKS=1)
     */
    public static function getHydrationCount(): int
    {
        return self::$hydration_count;
    }

    /**
     * Returns true while this class is being hydrated (hydrateOnce() imports the constants, properties and methods
     * of its ancestors). A class hydrated while this is true for one of its ancestors was reached through an
     * inheritance cycle or from the hydration of that ancestor.
     */
    public function isHydrating(): bool
    {
        return $this->is_hydrating;
    }

    /**
     * Used by daemon mode to restore an element to the state it had before parsing.
     */
    public function createRestoreCallback(): Closure
    {
        // NOTE: Properties, Methods, and closures are restored separately.
        $original_this = clone($this);
        $original_union_type = $this->getUnionType();

        return function () use ($original_union_type, $original_this): void {
            // @phan-suppress-next-line PhanTypeSuspiciousNonTraversableForeach this is intentionally iterating over private properties of the clone.
            foreach ($original_this as $key => $value) {
                $this->{$key} = $value;
            }
            $this->setUnionType($original_union_type);
            $this->memoizeFlushAll();
        };
    }

    /**
     * Add a type for Type::asExpandedTypes(), other than a parent type.
     */
    public function addAdditionalType(Type $type): void
    {
        $this->additional_union_types = ($this->additional_union_types ?? UnionType::empty())->withType($type);
    }

    public function getAdditionalTypes(): ?UnionType
    {
        return $this->additional_union_types;
    }

    /**
     * @return array<string,Property>
     */
    public function getPropertyMapExcludingDynamicAndMagicProperties(CodeBase $code_base): array
    {
        return $this->memoize(__METHOD__, /** @return array<string,Property> */ function () use ($code_base): array {
            // TODO: This won't work if a class declares both a real property and a magic property of the same name.
            // Low priority because that is uncommon
            return \array_filter(
                $this->getPropertyMap($code_base),
                static function (Property $property): bool {
                    return !$property->isDynamicOrFromPHPDoc();
                }
            );
        });
    }

    public const CAN_ITERATE_STATUS_NO_PROPERTIES = 0;
    public const CAN_ITERATE_STATUS_NO_ACCESSIBLE_PROPERTIES = 1;
    public const CAN_ITERATE_STATUS_HAS_ACCESSIBLE_PROPERTIES = 2;

    /**
     * Returns an enum value (self::CAN_ITERATE_STATUS_*) indicating whether
     * analyzed code iterating over an instance of this class has potential bugs.
     * (and what type of bug it would be)
     */
    public function checkCanIterateFromContext(
        CodeBase $code_base,
        Context $context
    ): int {
        $accessing_class = $context->getClassFQSENOrNull();
        return $this->memoize(
            'can_iterate:' . (string)$accessing_class,
            function () use ($accessing_class, $code_base): int {
                $properties = $this->getPropertyMapExcludingDynamicAndMagicProperties($code_base);
                foreach ($properties as $property) {
                    if ($property->isAccessibleFromClass($code_base, $accessing_class)) {
                        return self::CAN_ITERATE_STATUS_HAS_ACCESSIBLE_PROPERTIES;
                    }
                }
                if (count($properties) > 0) {
                    return self::CAN_ITERATE_STATUS_NO_ACCESSIBLE_PROPERTIES;
                }
                return self::CAN_ITERATE_STATUS_NO_PROPERTIES;
            }
        );
    }

    /**
     * @param ?Context $instantiation_context null when this is called for the declaration of the class or its constructor
     * (in the parent process, before files are analyzed): then PhanGenericConstructorTypes is emitted there for the template types that
     * the constructor can't infer, and instantiations no longer report it. Otherwise, each instantiation that the template type can't be inferred for reports it.
     * @return list<Closure(list<Node|string|int|float|UnionType>, Context):UnionType>
     */
    public function getGenericConstructorBuilder(CodeBase $code_base, ?Context $instantiation_context = null): array
    {
        $builder = $this->memoize(
            'template_type_resolvers',
            /**
             * @return array{0:list<Closure(list<Node|string|int|float|UnionType>, Context):UnionType>,1:list<TemplateType>,2:object,3:bool,4:Context}
             */
            function () use ($code_base): array {
                // Get the constructor so that we can figure out what
                // template types we're going to be mapping
                $constructor_method =
                    $this->getMethodByName($code_base, '__construct');
                if (!$constructor_method->isPHPInternal()) {
                    // The (at)param types of the constructor are added to its parameters when its scope is initialized,
                    // which may not have happened yet (`new Foo($x)` as the default of a parameter of a method analyzed before it)
                    $constructor_method->ensureScopeInitialized($code_base);
                }

                $class_suppresses_template = $this->checkHasSuppressIssueAndIncrementCount(Issue::TemplateTypeNotDeclaredInFunctionParams);
                $constructor_suppresses_template = $constructor_method->checkHasSuppressIssueAndIncrementCount(Issue::TemplateTypeNotDeclaredInFunctionParams);
                $class_suppresses_generic = $this->checkHasSuppressIssueAndIncrementCount(Issue::GenericConstructorTypes);
                $constructor_suppresses_generic = $constructor_method->checkHasSuppressIssueAndIncrementCount(Issue::GenericConstructorTypes);

                $should_emit_issue = !$this->isPHPInternal()
                    && !$class_suppresses_template
                    && !$constructor_suppresses_template
                    && !$class_suppresses_generic
                    && !$constructor_suppresses_generic
                    // A class in a file excluded from analysis (e.g. vendor/) is not reported at its declaration, so not at instantiations either.
                    // (After the suppression checks above, so that their counts don't depend on this)
                    && !Phan::isExcludedAnalysisFile($this->getFileRef()->getFile());

                $definition_context = $constructor_method->getDefiningClassFQSEN() === $this->fqsen ? $constructor_method->getContext() : $this->getContext();
                $definition_file = $this->getFileRef()->getFile();
                $definition_line = (string)$this->getFileRef()->getLineNumberStart();

                // Set when the issue was emitted at the declaration: then instantiations don't repeat it.
                // (Shared by the resolvers, which are created once and used by every instantiation that this process analyzes)
                $emission_state = (object)['emitted_at_declaration' => false];
                $template_type_resolvers = [];
                $unresolved_template_types = [];
                $template_type_default_map = $this->template_type_default_map;
                foreach ($this->getTemplateTypeMap() as $template_type) {
                    $template_type_resolver = $constructor_method->getTemplateTypeExtractorClosure(
                        $code_base,
                        $template_type
                    );
                    $template_type_default = $template_type_default_map[$template_type->getName()] ?? null;
                    if (!$template_type_resolver && $template_type_default && !$template_type_default->hasTemplateTypeRecursive()) {
                        // `(at)template T = int` that the constructor does not use: `new Box()` is a `Box<int>`
                        /** @param list<Node|string|int|float|UnionType> $unused_arg_list */
                        $template_type_resolver = static function (array $unused_arg_list, Context $unused_context) use ($template_type_default): UnionType {
                            return $template_type_default;
                        };
                    }
                    if (!$template_type_resolver) {
                        $template_type_resolver = $this->createContextAwareTemplateResolver(
                            $code_base,
                            $template_type,
                            $should_emit_issue,
                            $definition_context,
                            $definition_file,
                            $definition_line,
                            $emission_state
                        );
                        $unresolved_template_types[] = $template_type;
                    }
                    $template_type_resolvers[] = $template_type_resolver;
                }
                return [$template_type_resolvers, $unresolved_template_types, $emission_state, $should_emit_issue, $definition_context];
            }
        );
        [$template_type_resolvers, $unresolved_template_types, $emission_state, $should_emit_issue, $definition_context] = $builder;
        // (Done outside of memoize(): an instantiation can be analyzed first, e.g. `new Foo()` as the default of a parameter)
        if ($instantiation_context === null && $should_emit_issue && $unresolved_template_types && !$emission_state->emitted_at_declaration) {
            $emission_state->emitted_at_declaration = true;
            foreach ($unresolved_template_types as $template_type) {
                Issue::maybeEmit(
                    $code_base,
                    $definition_context,
                    Issue::GenericConstructorTypes,
                    $definition_context->getLineNumberStart(),
                    $template_type,
                    $this->fqsen,
                    $this->getFileRef()->getFile(),
                    (string)$this->getFileRef()->getLineNumberStart()
                );
            }
        }
        return $template_type_resolvers;
    }

    /**
     * @return Closure(list<Node|string|int|float|UnionType>, Context):UnionType
     */
    private function createContextAwareTemplateResolver(
        CodeBase $code_base,
        TemplateType $template_type,
        bool $should_emit_issue,
        Context $definition_context,
        string $definition_file,
        string $definition_line,
        object $emission_state
    ): Closure {
        $template_name = $template_type->getName();
        $class_fqsen = $this->fqsen;

        /**
         * @param list<Node|string|int|float|UnionType> $unused_arg_list
         */
        return static function (array $unused_arg_list, Context $call_context) use (
            $code_base,
            $template_type,
            $template_name,
            $should_emit_issue,
            $class_fqsen,
            $definition_file,
            $definition_line,
            $emission_state,
            $definition_context
        ): UnionType {
            $template_map = self::inferTemplateTypeMapFromContext($code_base, $call_context, $class_fqsen);
            $resolved_union_type = $template_map[$template_name] ?? null;
            static $context_template_cache = [];
            $cache_key = $call_context->getFile() . ':' . $call_context->getLineNumberStart();
            if ($resolved_union_type instanceof UnionType && !$resolved_union_type->isEmpty()) {
                $context_template_cache[$cache_key][$template_name] = $resolved_union_type;
                return $resolved_union_type;
            }
            $cached = $context_template_cache[$cache_key][$template_name] ?? null;
            if ($cached instanceof UnionType && !$cached->isEmpty()) {
                return $cached;
            }
            // Otherwise, this is reported at each instantiation that the template type can't be inferred for.
            // (Not only at the first one that a process analyzes: the output must not depend on the number of processes or the order of files)
            if ($should_emit_issue && !$emission_state->emitted_at_declaration) {
                $warn_context = $call_context;
                if ($warn_context->getLineNumberStart() === 0) {
                    $warn_context = $definition_context;
                }
                Issue::maybeEmit(
                    $code_base,
                    $warn_context,
                    Issue::GenericConstructorTypes,
                    $warn_context->getLineNumberStart(),
                    $template_type,
                    $class_fqsen,
                    $definition_file,
                    $definition_line
                );
            }
            return MixedType::instance(false)->asPHPDocUnionType();
        };
    }

    /**
     * @return array<string,UnionType>
     */
    private static function inferTemplateTypeMapFromContext(CodeBase $code_base, Context $context, FullyQualifiedClassName $class_fqsen): array
    {
        try {
            $element = $context->getElementInScope($code_base);
        } catch (Throwable) {
            return [];
        }

        $union_types = [];
        if ($element instanceof Property) {
            $phpdoc_type = $element->getPHPDocUnionType();
            if (!$phpdoc_type->isEmpty()) {
                $union_types[] = $phpdoc_type;
            }
            $union_types[] = $element->getUnionType();
        } elseif ($element instanceof Method) {
            foreach ($element->getParameterList() as $parameter) {
                if (($parameter->getFlags() & Parameter::PARAM_MODIFIER_FLAGS) === 0) {
                    continue;
                }
                $union_types[] = $parameter->getUnionType();
            }
        } else {
            return [];
        }

        foreach ($union_types as $union_type) {
            if ($union_type->isEmpty()) {
                continue;
            }
            foreach ($union_type->getTypeSet() as $type) {
                if (!$type->isObjectWithKnownFQSEN()) {
                    continue;
                }
                if ((string)FullyQualifiedClassName::fromType($type) !== (string)$class_fqsen) {
                    continue;
                }
                $map = $type->getTemplateParameterTypeMap($code_base, true);
                if ($map) {
                    return $map;
                }
            }
        }

        return [];
    }

    /**
     * Given the FQSEN of an ancestor class and an element definition,
     * return the overridden element's definition or null if this didn't override anything.
     *
     * TODO: Handle renamed elements from traits.
     *
     * @return ?ClassElement if non-null, this is of the same type as $element
     */
    public static function getAncestorElement(CodeBase $code_base, FullyQualifiedClassName $ancestor_fqsen, ClassElement $element): ?ClassElement
    {
        if (!$code_base->hasClassWithFQSEN($ancestor_fqsen)) {
            return null;
        }
        $ancestor_class = $code_base->getClassByFQSEN($ancestor_fqsen);
        $name = $element->getName();
        if ($element instanceof Method) {
            if (!$ancestor_class->hasMethodWithName($code_base, $name, true)) {
                return null;
            }
            return $ancestor_class->getMethodByName($code_base, $name);
        } elseif ($element instanceof ClassConstant) {
            if (!$ancestor_class->hasConstantWithName($code_base, $name)) {
                return null;
            }
            $constant_fqsen = FullyQualifiedClassConstantName::make(
                $ancestor_fqsen,
                $name
            );
            return $code_base->getClassConstantByFQSEN($constant_fqsen);
        } elseif ($element instanceof Property) {
            if (!$ancestor_class->hasPropertyWithName($code_base, $name)) {
                return null;
            }
            return $ancestor_class->getPropertyByName($code_base, $name);
        }
        return null;
    }

    private static function markMethodAsOverridden(
        CodeBase $code_base,
        FullyQualifiedMethodName $method_fqsen,
        FullyQualifiedMethodName $overriding_method_fqsen
    ): void {
        if (!$code_base->hasMethodWithFQSEN($method_fqsen)) {
            return;
        }
        $method = $code_base->getMethodByFQSEN($method_fqsen);
        /*
        if ($method->getName() === 'getBaz') {
            echo "Marking $method_fqsen as overridden by $overriding_method_fqsen\n";
            debug_print_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        }
        */
        $method->setIsOverriddenByAnother(true, $overriding_method_fqsen);
    }

    /**
     * Sets the declaration id of the node containing this user-defined class
     */
    public function setDeclId(int $id): void
    {
        $this->decl_id = $id;
    }

    /**
     * Gets the declaration id of the node containing this user-defined class.
     * Returns 0 for internal classes.
     */
    public function getDeclId(): int
    {
        return $this->decl_id;
    }

    /**
     * Records the branches of `if` statements that this class-like is declared in
     * @param list<array{0:int,1:int}> $if_branches pairs of the id of an `if` statement and the index of the branch
     */
    public function setIfBranches(array $if_branches): void
    {
        $this->if_branches = $if_branches;
    }

    /**
     * Returns true if this class-like and $other are declared in different branches of the same `if` statement,
     * so that at most one of the two is declared.
     */
    public function isInOtherBranchOfSameIfAs(Clazz $other): bool
    {
        if (!$this->if_branches || !$other->if_branches || $this->getFileRef()->getFile() !== $other->getFileRef()->getFile()) {
            return false;
        }
        foreach ($this->if_branches as [$if_id, $branch]) {
            foreach ($other->if_branches as [$other_if_id, $other_branch]) {
                if ($if_id === $other_if_id && $branch !== $other_branch) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Returns a context with the internal scope of this class (including suppression info)
     * Equivalent to $clazz->getContext()->withScope($clazz->getInternalScope())
     *
     * TODO: Use this for more issues about class and class-like declarations.
     */
    public function getInternalContext(): Context
    {
        return $this->internal_context;
    }

    /**
     * Returns true if this is a class that can be used as an attribute
     * @suppress PhanUnreferencedPublicMethod
     */
    public function isAttribute(): bool
    {
        return $this->memoize(__METHOD__, function (): bool {
            // TODO: Fix for internal classes
            if (!$this->isClass()) {
                return false;
            }
            foreach ($this->attribute_list as $attribute) {
                $fqsen = $attribute->getFQSEN();
                if ($fqsen->getName() === 'Attribute' && $fqsen->getNamespace() === '\\') {
                    return true;
                }
            }
            if ($this->isPHPInternal()) {
                // Check this after checking if it's an internal stub
                $fqsen_string = $this->fqsen->__toString();
                if ($fqsen_string === '\Attribute') {
                    // Handle the most common case
                    return true;
                }
                if (\class_exists($fqsen_string)) {
                    foreach ((new ReflectionClass($fqsen_string))->getAttributes() as $php_attribute) {
                        // @phan-suppress-next-line PhanPluginUnknownObjectMethodCall
                        if ($php_attribute->getName() === 'Attribute') {
                            return true;
                        }
                    }
                }
            }
            return false;
        });
    }

    /**
     * Returns the attribute flags associated with this attribute declaration.
     *
     * E.g. for `X` in `#[Attribute(Attribute::TARGET_FUNCTION)] class X {}`, returns `Attribute::TARGET_FUNCTION`.
     *
     * TODO: Support internal attributes using Reflection
     */
    public function getAttributeFlags(CodeBase $code_base): int
    {
        return $this->memoize(__METHOD__, function () use ($code_base): int {
            foreach ($this->attribute_list as $attribute) {
                $fqsen = $attribute->getFQSEN();
                if ($fqsen->getName() === 'Attribute' && $fqsen->getNamespace() === '\\') {
                    $args = $attribute->getArgs()->children ?? [];
                    if ($args) {
                        $value = UnionTypeVisitor::unionTypeFromNode($code_base, $this->getContext(), \reset($args))->asSingleScalarValueOrNullOrSelf();
                        if (\is_int($value)) {
                            return $value;
                        }
                    }
                    break;
                }
            }
            if ($this->isPHPInternal()) {
                // Check this after checking if it's an internal stub
                $fqsen_string = $this->fqsen->__toString();
                if ($fqsen_string === '\Attribute') {
                    // Handle the most common case
                    return Attribute::TARGET_CLASS;
                }
                if ($fqsen_string === '\Override') {
                    // The targets of #[\Override] depend on the PHP version that runs Phan:
                    // methods since PHP 8.3, properties since PHP 8.5 and class constants (and enum cases) since PHP 8.6.
                    // Allow all of them: PhanCompatibleOverrideAttribute reports a use that target_php_version does not support.
                    return Attribute::TARGET_METHOD | Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS_CONSTANT;
                }
                if (\class_exists($fqsen_string)) {
                    foreach ((new ReflectionClass($fqsen_string))->getAttributes() as $php_attribute) {
                        // @phan-suppress-next-line PhanPluginUnknownObjectMethodCall
                        if ($php_attribute->getName() === 'Attribute') {
                            // @phan-suppress-next-line PhanPluginUnknownObjectMethodCall
                            $arg = $php_attribute->getArguments()[0] ?? null;
                            if (is_int($arg)) {
                                return $arg;
                            }
                        }
                    }
                }
            }
            return Attribute::TARGET_ALL;
        });
    }

    private function analyzeAndUpdateEnum(CodeBase $code_base): void
    {
        if (!$this->isEnum()) {
            return;
        }

        // Inherit properties from traits and magic properties from interfaces
        $this->hydrate($code_base);

        $fqsen = $this->fqsen;
        foreach ($this->getPropertyMap($code_base) as $property) {
            if (($property->getPhanFlags() & Flags::IS_ENUM_PROPERTY)) {
                continue;
            }
            $fqsen_string = $property->getDefiningClassFQSEN()->__toString();
            if (in_array(strtolower($fqsen_string), ['\backedenum', '\unitenum'], true)) {
                continue;
            }
            $context = $property->getRealDefiningFQSEN()->getFullyQualifiedClassName() === $fqsen ? $property->getContext() : $this->getContext();
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::EnumCannotHaveProperties,
                $context->getLineNumberStart(),
                $this->fqsen,
                $property->getName(),
                $property->getContext()->getFile(),
                $property->getContext()->getLineNumberStart()
            );
        }
        $cases = array_merge(array_values($this->enum_case_map), $this->enum_case_map_unknown, $this->enum_case_list);
        if (!$cases) {
            // (An enum has no parent class, so none of its methods are inherited lazily: this creates no copies)
            foreach ($this->getMethodMap($code_base) as $method) {
                $method_name_lc = strtolower($method->getName());
                $context = $method->getRealDefiningFQSEN()->getFullyQualifiedClassName() === $fqsen ? $method->getContext() : $this->getContext();
                if (array_key_exists($method_name_lc, FullyQualifiedMethodName::MAGIC_METHOD_NAME_SET)) {
                    if (!in_array($method_name_lc, ['__call', '__callstatic', '__invoke'], true)) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::EnumForbiddenMagicMethod,
                            $context->getLineNumberStart(),
                            $this->fqsen,
                            $method->getName() . '()',
                            $method->getContext()->getFile(),
                            $method->getContext()->getLineNumberStart()
                        );
                    }
                }
                if ($method->isStatic()) {
                    continue;
                }
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::InstanceMethodWithNoEnumCases,
                    $context->getLineNumberStart(),
                    $this->fqsen,
                    $method->getName() . '()',
                    $method->getContext()->getFile(),
                    $method->getContext()->getLineNumberStart()
                );
            }
        }
    }

    public function setEnumType(UnionType $type): void
    {
        $this->enum_type = $type;
    }

    /**
     * Get the enum's type declaration. Currently, this can be the union type for int, string, or be null (cases have no value)
     * @suppress PhanUnreferencedPublicMethod provided for plugins
     */
    public function getEnumType(): ?UnionType
    {
        return $this->enum_type;
    }

    private function addEnumProperties(CodeBase $code_base): void
    {
        $string_type = StringType::instance(false)->asRealUnionType();
        $name_property = new Property(
            $this->getContext(),
            'name',
            $string_type,
            ast\flags\MODIFIER_PUBLIC,
            FullyQualifiedPropertyName::make($this->fqsen, 'name'),
            $string_type
        );
        $name_property->setPhanFlags(Flags::IS_READ_ONLY | Flags::IS_ENUM_PROPERTY);
        $this->addProperty($code_base, $name_property, None::instance());
        $value_type = $this->enum_type;
        if ($value_type instanceof UnionType) {
            $value_property = new Property(
                $this->getContext(),
                'value',
                $value_type,
                ast\flags\MODIFIER_PUBLIC,
                FullyQualifiedPropertyName::make($this->fqsen, 'value'),
                $value_type
            );
            $value_property->setPhanFlags(Flags::IS_READ_ONLY | Flags::IS_ENUM_PROPERTY);
            $this->addProperty($code_base, $value_property, None::instance());
        }
    }

    /**
     * Returns true if this class was marked as (at)no-named-arguments.
     * All methods added to this class will also be treated as having no-named-arguments.
     */
    public function hasNoNamedArguments(): bool
    {
        return $this->getPhanFlagsHasState(Flags::NO_NAMED_ARGUMENTS);
    }
}
