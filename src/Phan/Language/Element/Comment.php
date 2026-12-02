<?php

declare(strict_types=1);

namespace Phan\Language\Element;

use AssertionError;
use Generator;
use Phan\CodeBase;
use Phan\Config;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Comment\Assertion;
use Phan\Language\Element\Comment\ConditionalAssertion;
use Phan\Language\Element\Comment\Builder;
use Phan\Language\Element\Comment\ConditionalReturnType;
use Phan\Language\Element\Comment\CustomAnnotation;
use Phan\Language\Element\Comment\Method as CommentMethod;
use Phan\Language\Element\Comment\NullComment;
use Phan\Language\Element\Comment\Parameter as CommentParameter;
use Phan\Language\Element\Comment\Property as CommentProperty;
use Phan\Language\Element\Comment\ReturnComment;
use Phan\Language\Type;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;
use Phan\Library\Option;
use Phan\Library\StringUtil;

/**
 * Handles extracting information(param types, return types, magic methods/properties, etc.) from phpdoc comments.
 * Instances of Comment contain the extracted information.
 *
 * @see Builder for the logic to create an instance of this class.
 * @phan-pure
 * @phan-file-suppress PhanAccessReadOnlyProperty TODO: Add a way to whitelist private methods that are only accessible from initializers (__construct, __wakeup, etc.)
 */
class Comment
{
    public const ON_CLASS      = 1;
    public const ON_VAR        = 2;
    public const ON_PROPERTY   = 3;
    public const ON_CONST      = 4;
    // TODO: Add another type for closure. (e.g. (at)phan-closure-scope)
    public const ON_METHOD     = 5;
    public const ON_FUNCTION   = 6;
    /** @internal this may be refactored to stop using this constant */
    public const ON_ANY        = -1;

    // List of types that are function-like (e.g. have params and function body)
    public const FUNCTION_LIKE = [
        self::ON_METHOD,
        self::ON_FUNCTION,
    ];

    // Lists of types that can have (at)var annotations.
    public const HAS_VAR_ANNOTATION = [
        self::ON_METHOD,
        self::ON_FUNCTION,
        self::ON_VAR,
        self::ON_PROPERTY,
        self::ON_CONST,
    ];

    public const HAS_TEMPLATE_ANNOTATION = self::ON_CLASS_OR_FUNCTIONLIKE;

    public const ON_CLASS_OR_FUNCTIONLIKE = [
        self::ON_CLASS,
        self::ON_FUNCTION,
        self::ON_METHOD,
    ];

    public const NAME_FOR_TYPE = [
        self::ON_CLASS      => 'class',
        self::ON_VAR        => 'variable',
        self::ON_PROPERTY   => 'property',
        self::ON_CONST      => 'constant',
        self::ON_METHOD     => 'method',
        self::ON_FUNCTION   => 'function',
    ];

    /**
     * @var int - contains a subset of flags to set on elements
     * Flags::CLASS_FORBID_UNDECLARED_MAGIC_PROPERTIES
     * Flags::CLASS_FORBID_UNDECLARED_MAGIC_METHODS
     * Flags::IS_READ_ONLY
     * Flags::IS_WRITE_ONLY
     * Flags::IS_DEPRECATED
     */
    protected $comment_flags = 0;

    /**
     * @var list<CommentParameter>
     * A list of CommentParameters from var declarations
     */
    protected $variable_list = [];

    /**
     * @var list<CommentParameter>
     * A list of CommentParameters from param declarations
     */
    protected $parameter_list = [];

    /**
     * @var array<string,CommentParameter>
     * A map from variable name to CommentParameters from
     * param declarations
     */
    protected $parameter_map = [];

    /**
     * @var ?bool the cached result of hasParameterMarkedMandatoryInPHPDoc()
     */
    private $has_parameter_marked_mandatory_in_phpdoc = null;

    /**
     * @var list<TemplateType>
     * A list of template types parameterizing a generic class
     */
    protected $template_type_list = [];

    /**
     * @var Option<Type>
     * Classes may specify their inherited type explicitly
     * via `(at)inherits Type`.
     */
    protected $inherited_type;

    /**
     * @var list<Type>
     * Every type of an `(at)extends` annotation.
     * An interface can extend several interfaces: `(at)extends A<T>` and `(at)extends B<T>`.
     */
    protected $extended_types = [];

    /**
     * @var list<Type>
     * Types that a class implements with template parameters.
     * Classes may specify template parameters for implemented interfaces
     * via `(at)implements Interface<Type>`.
     */
    protected $implemented_types = [];

    /**
     * @var list<Type>
     * Types that a class uses (traits) with template parameters.
     * Classes may specify template parameters for used traits
     * via `(at)use Trait<Type>`.
     */
    protected $used_trait_types = [];

    /**
     * @var list<Type>
     * Trait requirements declaring that the consuming class must extend the given class.
     */
    protected $required_extends_types = [];

    /**
     * @var list<Type>
     * Trait requirements declaring that the consuming class must implement the given interface.
     */
    protected $required_implements_types = [];

    /**
     * @var ReturnComment|null
     * the representation of an (at)return directive
     */
    protected $return_comment = null;

    /**
     * @return bool whether the type of this parameter is documented with the value of a class constant
     * (`(at)param self::MODE_* $mode`, as a member of the union type). The constants are not known when doc comments
     * are parsed, so such a type is read as `mixed`. That is not a type that the author wrote: it is not reported
     * as incompatible with the real type of the parameter.
     */
    public function hasClassConstantTypeForParameter(string $name): bool
    {
        $parameter = $this->parameter_map[$name] ?? null;
        return $parameter !== null && $parameter->hasClassConstantType();
    }

    /**
     * @return bool whether the return type is documented with the value of a class constant (see hasClassConstantTypeForParameter())
     */
    public function hasClassConstantReturnType(): bool
    {
        return $this->return_comment !== null && $this->return_comment->hasClassConstantType();
    }

    /**
     * @var array<string,int>
     * A set of issue types to be suppressed
     */
    protected $suppress_issue_set = [];

    /**
     * @var array<string,CommentProperty>
     * A mapping from magic property parameters to types.
     */
    protected $magic_property_map = [];

    /**
     * @var array<string,CommentMethod>
     * A mapping from magic methods to parsed parameters, name, and return types.
     */
    protected $magic_method_map = [];

    /**
     * @var UnionType a list of types for (at)throws annotations
     */
    protected $throw_union_type;

    /**
     * @var Option<Type>
     * An optional class name defined by an (at)phan-closure-scope directive.
     * (overrides the class in which it is analyzed)
     */
    protected $closure_scope;

    /**
     * @var array<string,Assertion>
     * An optional assertion on a parameter's type
     */
    protected $param_assertion_map = [];

    /**
     * @var list<ConditionalAssertion> the (at)phan-assert-if-true/(at)phan-assert-if-false annotations (also phpstan-, psalm-)
     */
    protected $conditional_assertion_list = [];

    /**
     * @var array<string,CommentParameter> the (at)param-out annotations (also phan-, phpstan-, psalm-), by the name of the parameter:
     * the type of the argument after a call
     */
    protected $param_out_map = [];

    /**
     * @var list<Type>
     * A list of mixins used by this class
     */
    protected $mixin_types = [];

    /**
     * A private constructor meant to ingest a parsed comment
     * docblock.
     *
     * @param int $comment_flags uses the following flags
     * - Flags::IS_DEPRECATED
     *   Set to true if the comment contains a 'deprecated'
     *   directive.
     * - Flags::CLASS_FORBID_UNDECLARED_MAGIC_PROPERTIES
     * - Flags::CLASS_FORBID_UNDECLARED_MAGIC_METHODS
     *
     * @param list<CommentParameter> $variable_list
     *
     * @param list<CommentParameter> $parameter_list
     *
     * @param list<TemplateType> $template_type_list
     * A list of template types parameterizing a generic class
     *
     * @param Option<Type> $inherited_type
     * An override on the type of the extended class
     *
     * @param list<Type> $implemented_types
     * A list of implemented interface types with template parameters
     *
     * @param list<Type> $used_trait_types
     * A list of used trait types with template parameters
     *
     * @param list<Type> $required_extends_types
     * Trait requirements declaring that consuming classes must extend each type
     *
     * @param list<Type> $required_implements_types
     * Trait requirements declaring that consuming classes must implement each type
     *
     * @param ?ReturnComment $return_comment
     *
     * @param array<string,int> $suppress_issue_set
     * A set of tags for error type to be suppressed
     *
     * @param list<CommentProperty> $magic_property_list
     *
     * @param list<CommentMethod> $magic_method_list
     *
     * @param array<string,mixed> $phan_overrides
     *
     * @param Option<Type> $closure_scope
     * For closures: Allows us to document the class of the object
     * to which a closure will be bound.
     *
     * @param UnionType $throw_union_type
     *
     * @param array<string,Assertion> $param_assertion_map
     *
     * @internal
     */
    public function __construct(
        int $comment_flags,
        array $variable_list,
        array $parameter_list,
        array $template_type_list,
        Option $inherited_type,
        array $implemented_types,
        array $used_trait_types,
        array $required_extends_types,
        array $required_implements_types,
        $return_comment,
        array $suppress_issue_set,
        array $magic_property_list,
        array $magic_method_list,
        array $phan_overrides,
        Option $closure_scope,
        UnionType $throw_union_type,
        array $param_assertion_map,
        CodeBase $code_base,
        Context $context
    ) {
        $this->comment_flags = $comment_flags;
        $this->variable_list = $variable_list;
        $this->parameter_list = $parameter_list;
        $this->template_type_list = $template_type_list;
        $this->inherited_type = $inherited_type;
        $this->implemented_types = $implemented_types;
        $this->used_trait_types = $used_trait_types;
        $this->required_extends_types = $required_extends_types;
        $this->required_implements_types = $required_implements_types;
        $this->return_comment = $return_comment;
        $this->suppress_issue_set = $suppress_issue_set;
        $this->closure_scope = $closure_scope;
        $this->throw_union_type = $throw_union_type;
        $this->param_assertion_map = $param_assertion_map;

        foreach ($this->parameter_list as $i => $parameter) {
            $name = $parameter->getName();
            if (StringUtil::isNonZeroLengthString($name)) {
                if (isset($this->parameter_map[$name])) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::CommentDuplicateParam,
                        $parameter->getLineno(),
                        $name
                    );
                    $previous_parameter = $this->parameter_map[$name];
                    if ($previous_parameter instanceof CommentParameter) {
                        $parameter->addUnionType($previous_parameter->getUnionType());
                        if ($previous_parameter->hasClassConstantType()) {
                            $parameter->setHasClassConstantType(true);
                        }
                    }
                }
                // Add it to the named map
                $this->parameter_map[$name] = $parameter;

                // Remove it from the offset map
                unset($this->parameter_list[$i]);
            }
        }
        foreach ($magic_property_list as $property) {
            $name = $property->getName();
            if (StringUtil::isNonZeroLengthString($name)) {
                if (isset($this->magic_property_map[$name])) {
                    // Emit warning for duplicates.
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::CommentDuplicateMagicProperty,
                        $property->getLine(),
                        $name
                    );
                }
                // Add it to the named map
                $this->magic_property_map[$name] = $property;
            }
        }
        foreach ($magic_method_list as $method) {
            $name = $method->getName();
            if (StringUtil::isNonZeroLengthString($name)) {
                if (isset($this->magic_method_map[$name])) {
                    // Emit warning for duplicates.
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::CommentDuplicateMagicMethod,
                        $method->getLine(),
                        $name
                    );
                }
                // Add it to the named map
                $this->magic_method_map[$name] = $method;
            }
        }
        foreach ($phan_overrides as $key => $override_value) {
            $this->applyOverride($key, $override_value);
        }
        if (isset($phan_overrides['real-return'])) {
            $this->applyRealReturnOverride($phan_overrides['real-return']);
        }
    }

    private function applyRealReturnOverride(ReturnComment $real_return_comment): void
    {
        $old_comment = $this->return_comment;
        if (!$old_comment) {
            $this->return_comment = $real_return_comment;
            return;
        }
        $return_type = $old_comment->getType()->withRealTypeSet($real_return_comment->getType()->getRealTypeSet());
        $this->return_comment = $old_comment->withType($return_type);
    }

    private function applyOverride(string $key, mixed $value): void
    {
        switch ($key) {
            case 'param':
                foreach ($value as $parameter) {
                    '@phan-var CommentParameter $parameter';
                    $name = $parameter->getName();
                    if ($name !== '') {
                        // Add it to the named map
                        // TODO: could check that @phan-param is compatible with the original @param
                        $this->parameter_map[$name] = $parameter;
                    }
                }
                return;
            case 'real-return':
                return;
            case 'return':
                // TODO: could check that @phan-return is compatible with the original @return
                $this->return_comment = $value;
                return;
            case 'var':
                // TODO: Remove pre-existing entries.
                $this->mergeVariableList($value);
                return;
            case 'property':
                foreach ($value as $property) {
                    '@phan-var CommentProperty $property';
                    $name = $property->getName();
                    if ($name !== '') {
                        // Override or add the entry in the named map
                        $this->magic_property_map[$name] = $property;
                    }
                }
                return;
            case 'method':
                foreach ($value as $method) {
                    '@phan-var CommentMethod $method';
                    $name = $method->getName();
                    if ($name !== '') {
                        // Override or add the entry in the named map (probably always has a name)
                        $this->magic_method_map[$name] = $method;
                    }
                }
                return;
            case 'template':
                $this->template_type_list = $value;
                return;
            case 'inherits':
            case 'extends':
                $this->inherited_type = $value;
                return;
            case 'implements':
                $this->implemented_types = $value;
                return;
            case 'use':
                $this->used_trait_types = $value;
                return;
            case 'mixin':
                $this->mixin_types = $value;
                return;
        }
    }

    /**
     * @param list<CommentParameter> $override_comment_vars
     * A list of CommentParameters from var declarations
     */
    private function mergeVariableList(array $override_comment_vars): void
    {
        // The number of annotations of each name that an override can still replace.
        // (Several annotations can have no name: `@phan-var int` and `@phan-var string` for `public $a, $b;`)
        $remaining_counts = [];
        foreach ($override_comment_vars as $override_var) {
            $name = $override_var->getName();
            $remaining_counts[$name] = ($remaining_counts[$name] ?? 0) + 1;
        }
        // An override takes the place of the annotation it replaces:
        // the annotations of `public $a, $b;` are matched with the properties by position.
        // null is a place for the next override of that name.
        $variable_list = [];
        foreach ($this->variable_list as $var) {
            $name = $var->getName();
            if (!isset($remaining_counts[$name])) {
                $variable_list[] = $var;
            } elseif ($remaining_counts[$name] > 0) {
                $remaining_counts[$name]--;
                $variable_list[] = $name;
            }
        }
        $result = [];
        $unplaced_overrides = $override_comment_vars;
        foreach ($variable_list as $var_or_name) {
            if ($var_or_name instanceof CommentParameter) {
                $result[] = $var_or_name;
                continue;
            }
            foreach ($unplaced_overrides as $i => $override_var) {
                if ($override_var->getName() === $var_or_name) {
                    $result[] = $override_var;
                    unset($unplaced_overrides[$i]);
                    break;
                }
            }
        }
        // The overrides that did not replace an annotation, in their order.
        foreach ($unplaced_overrides as $override_var) {
            $result[] = $override_var;
        }
        $variable_list = $result;
        $this->variable_list = $variable_list;
    }


    /**
     * @param string $comment full text of doc comment
     * @param CodeBase $code_base
     * @param Context $context
     * @param int $comment_type self::ON_* (the type of comment this is)
     * @return Comment
     * A comment built by parsing the given doc block
     * string.
     *
     * suppress PhanTypeMismatchArgument - Still need to work out issues with prefer_narrowed_phpdoc_param_type
     */
    public static function fromStringInContext(
        string $comment,
        CodeBase $code_base,
        Context $context,
        int $lineno,
        int $comment_type
    ): Comment {

        // Don't parse the comment if this doesn't need to.
        if ($comment === '' || !Config::getValue('read_type_annotations') || !str_contains($comment, '@')) {
            return NullComment::instance();
        }

        return (new Builder(
            $comment,
            $code_base,
            $context,
            $lineno,
            $comment_type
        ))->build();
    }

    // TODO: Is `@return &array` valid phpdoc2?

    /**
     * @return bool
     * Set to true if the comment contains a 'deprecated'
     * directive.
     */
    public function isDeprecated(): bool
    {
        return ($this->comment_flags & Flags::IS_DEPRECATED) !== 0;
    }

    /**
     * @return bool
     * Set to true if the comment contains an 'override'
     * directive.
     */
    public function isOverrideIntended(): bool
    {
        return ($this->comment_flags & Flags::IS_OVERRIDE_INTENDED) !== 0;
    }

    /**
     * @return bool
     * Set to true if the comment contains an 'abstract' directive.
     */
    public function isPHPDocAbstract(): bool
    {
        return ($this->comment_flags & Flags::IS_PHPDOC_ABSTRACT) !== 0;
    }

    /**
     * @return bool
     * Set to true if the comment contains an 'internal'
     * directive.
     */
    public function isNSInternal(): bool
    {
        return ($this->comment_flags & Flags::IS_NS_INTERNAL) !== 0;
    }

    /**
     * @return bool
     * Set to true if the comment contains an 'phan-pure'
     * directive.
     * (or phan-read-only + phan-external-mutation-free, eventually)
     */
    public function isPure(): bool
    {
        return ($this->comment_flags & Flags::IS_SIDE_EFFECT_FREE) === Flags::IS_SIDE_EFFECT_FREE;
    }

    private const FLAGS_FOR_PROPERTY =
        Flags::IS_NS_INTERNAL |
        Flags::IS_DEPRECATED |
        Flags::IS_READ_ONLY |
        Flags::IS_WRITE_ONLY |
        Flags::IS_PHPDOC_ABSTRACT |
        Flags::IS_OVERRIDE_INTENDED;

    /**
     * Gets the subset of the bitmask that applies to properties.
     */
    public function getPhanFlagsForProperty(): int
    {
        return $this->comment_flags & self::FLAGS_FOR_PROPERTY;
    }

    private const FLAGS_FOR_CLASS =
        Flags::IS_NS_INTERNAL |
        Flags::IS_DEPRECATED |
        Flags::IS_SIDE_EFFECT_FREE |
        Flags::CLASS_FORBID_UNDECLARED_MAGIC_METHODS |
        Flags::CLASS_FORBID_UNDECLARED_MAGIC_PROPERTIES |
        Flags::IS_CONSTRUCTOR_USED_FOR_SIDE_EFFECTS |
        Flags::NO_NAMED_ARGUMENTS;

    /**
     * Gets the subset of the bitmask that applies to classes.
     */
    public function getPhanFlagsForClass(): int
    {
        return $this->comment_flags & self::FLAGS_FOR_CLASS;
    }

    private const FLAGS_FOR_METHOD =
        Flags::IS_NS_INTERNAL |
        Flags::IS_DEPRECATED |
        Flags::HARDCODED_RETURN_TYPE |
        Flags::IS_SIDE_EFFECT_FREE |
        Flags::IS_PHPDOC_ABSTRACT |
        Flags::IS_OVERRIDE_INTENDED |
        Flags::NO_NAMED_ARGUMENTS;

    /**
     * Gets the subset of the bitmask that applies to methods.
     */
    public function getPhanFlagsForMethod(): int
    {
        return $this->comment_flags & self::FLAGS_FOR_METHOD;
    }

    private const FLAGS_FOR_FUNC =
        Flags::IS_NS_INTERNAL |
        Flags::IS_DEPRECATED |
        Flags::HARDCODED_RETURN_TYPE |
        Flags::IS_SIDE_EFFECT_FREE |
        Flags::NO_NAMED_ARGUMENTS;

    /**
     * Gets the subset of the bitmask that applies to global functions.
     */
    public function getPhanFlagsForFunc(): int
    {
        return $this->comment_flags & self::FLAGS_FOR_FUNC;
    }
    /**
     * @return bool
     * Set to true if the comment contains a 'phan-forbid-undeclared-magic-properties'
     * directive.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function getForbidUndeclaredMagicProperties(): bool
    {
        return ($this->comment_flags & Flags::CLASS_FORBID_UNDECLARED_MAGIC_PROPERTIES) !== 0;
    }

    /**
     * @return bool
     * Set to true if the comment contains a 'phan-forbid-undeclared-magic-methods'
     * directive.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function getForbidUndeclaredMagicMethods(): bool
    {
        return ($this->comment_flags & Flags::CLASS_FORBID_UNDECLARED_MAGIC_METHODS) !== 0;
    }

    /**
     * @return UnionType
     * A UnionType defined by a (at)return directive
     */
    public function getReturnType(): UnionType
    {
        if (!$this->return_comment) {
            throw new AssertionError('Should check hasReturnUnionType');
        }
        return $this->return_comment->getType();
    }

    /**
     * @return int
     * A line of a (at)return directive
     */
    public function getReturnLineno(): int
    {
        if (!$this->return_comment) {
            throw new AssertionError('Should check hasReturnUnionType');
        }
        return $this->return_comment->getLineno();
    }

    /**
     * @return bool
     * True if this doc block contains a (at)return
     * directive specifying a type.
     */
    public function hasReturnUnionType(): bool
    {
        return $this->return_comment !== null;
    }

    /**
     * @return ?ConditionalReturnType
     * The conditional return type (e.g. `@return ($x is null ? A : B)`), if the (at)return directive was one.
     */
    public function getConditionalReturnType(): ?ConditionalReturnType
    {
        return $this->return_comment?->getConditional();
    }

    /**
     * @return Option<Type>
     * An optional Type defined by a (at)phan-closure-scope
     * directive specifying a single type.
     */
    public function getClosureScopeOption(): Option
    {
        return $this->closure_scope;
    }

    /**
     * @return list<CommentParameter> (The leftover parameters without a name)
     *
     * @suppress PhanUnreferencedPublicMethod
     */
    public function getParameterList(): array
    {
        return $this->parameter_list;
    }

    /**
     * @return array<string,CommentParameter> (maps the names of parameters to their values. Does not include parameters which didn't provide names)
     */
    public function getParameterMap(): array
    {
        return $this->parameter_map;
    }

    /**
     * Yield every parameter by reference, allowing the caller to change them.
     * @return Generator<CommentParameter>
     * @internal For Method::cloneWithTemplateParameterTypeMap() and Clazz::withStaticResolvedInMixinParameters()
     */
    public function &getAndMutateParameters(): Generator
    {
        $this->has_parameter_marked_mandatory_in_phpdoc = null;
        foreach ($this->parameter_list as &$parameter) {
            yield $parameter;
        }
        foreach ($this->parameter_map as &$parameter) {
            yield $parameter;
        }
    }

    /**
     * @return list<TemplateType>
     * A list of template types parameterizing a generic class
     */
    public function getTemplateTypeList(): array
    {
        return $this->template_type_list;
    }

    /**
     * @return Option<Type>
     * An optional type declaring what a class extends.
     */
    public function getInheritedTypeOption(): Option
    {
        return $this->inherited_type;
    }

    /**
     * @var array<string,UnionType> the defaults of the template types that have one (`(at)template T of Base = Impl`)
     */
    protected $template_type_default_map = [];

    /**
     * @return array<string,UnionType> the defaults of the template types that have one (`(at)template T of Base = Impl`),
     * by the name of the template type
     */
    public function getTemplateTypeDefaultMap(): array
    {
        return $this->template_type_default_map;
    }

    /**
     * Sets the defaults of the template types that have one (used by Comment\Builder)
     * @param array<string,UnionType> $template_type_default_map
     * @internal
     */
    public function setTemplateTypeDefaultMap(array $template_type_default_map): void
    {
        $this->template_type_default_map = $template_type_default_map;
    }

    /**
     * @return list<Type>
     * Every type of an `(at)extends` annotation, in order.
     * (For an interface, the types with template parameters of the interfaces that it extends)
     */
    public function getExtendedTypes(): array
    {
        return $this->extended_types;
    }

    /**
     * Sets the types of all of the `(at)extends` annotations (used by Comment\Builder)
     * @param list<Type> $extended_types
     * @internal
     */
    public function setExtendedTypes(array $extended_types): void
    {
        $this->extended_types = $extended_types;
    }

    /**
     * @return list<Type>
     * A list of interface types with template parameters that a class implements.
     */
    public function getImplementedTypes(): array
    {
        return $this->implemented_types;
    }

    /**
     * @return list<Type>
     * A list of trait types with template parameters that a class uses.
     */
    public function getUsedTraitTypes(): array
    {
        return $this->used_trait_types;
    }

    /**
     * @return list<Type>
     * A list of class types that a trait requires the using class to extend.
     */
    public function getRequiredExtendsTypes(): array
    {
        return $this->required_extends_types;
    }

    /**
     * @return list<Type>
     * A list of interface types that a trait requires the using class to implement.
     */
    public function getRequiredImplementsTypes(): array
    {
        return $this->required_implements_types;
    }

    /**
     * @return list<Type>
     * An optional type declaring the mixins used by a class.
     */
    public function getMixinTypes(): array
    {
        return $this->mixin_types;
    }

    /**
     * @return list<CustomAnnotation>
     * The annotations of this comment that plugins declared (CustomAnnotationCapability), in the order of the comment.
     * (Only CommentWithCustomAnnotations has any)
     */
    public function getCustomAnnotations(): array
    {
        return [];
    }

    /**
     * @return array<string,int>
     * A set of issue names like 'PhanUnreferencedPublicMethod' to suppress.
     * If the values of fields are 0, the suppressions were not used yet.
     */
    public function getSuppressIssueSet(): array
    {
        return $this->suppress_issue_set;
    }

    /**
     * Does any parameter of this doc comment (named or not) use `@phan-mandatory-param`?
     * (i.e. can getParameterWithNameOrOffset() return a parameter for which isMandatoryInPHPDoc() is true)
     */
    public function hasParameterMarkedMandatoryInPHPDoc(): bool
    {
        return $this->has_parameter_marked_mandatory_in_phpdoc ??= $this->computeHasParameterMarkedMandatoryInPHPDoc();
    }

    private function computeHasParameterMarkedMandatoryInPHPDoc(): bool
    {
        foreach ($this->parameter_map as $parameter) {
            if ($parameter->isMandatoryInPHPDoc()) {
                return true;
            }
        }
        foreach ($this->parameter_list as $parameter) {
            if ($parameter->isMandatoryInPHPDoc()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return bool
     * True if we have a parameter at the given offset
     */
    public function hasParameterWithNameOrOffset(
        string $name,
        int $offset
    ): bool {
        if (isset($this->parameter_map[$name])) {
            return true;
        }

        return isset($this->parameter_list[$offset]);
    }

    /**
     * @return CommentParameter
     * The parameter at the given offset
     */
    public function getParameterWithNameOrOffset(
        string $name,
        int $offset
    ): CommentParameter {
        if (isset($this->parameter_map[$name])) {
            return $this->parameter_map[$name];
        }

        return $this->parameter_list[$offset];
    }

    /**
     * @unused
     * @return bool
     * True if we have a magic property with the given name
     */
    public function hasMagicPropertyWithName(
        string $name
    ): bool {
        return isset($this->magic_property_map[$name]);
    }

    /**
     * Returns the magic property with the given name.
     * May or may not have a type.
     * @unused
     * @suppress PhanUnreferencedPublicMethod not used right now, but making it available for plugins
     */
    public function getMagicPropertyWithName(
        string $name
    ): CommentProperty {
        return $this->magic_property_map[$name];
    }

    /**
     * @return array<string,CommentProperty> map from parameter name to parameter
     */
    public function getMagicPropertyMap(): array
    {
        return $this->magic_property_map;
    }

    /**
     * @return array<string,CommentMethod> map from method name to method info
     */
    public function getMagicMethodMap(): array
    {
        return $this->magic_method_map;
    }

    /**
     * @return UnionType list of types for throws statements
     */
    public function getThrowsUnionType(): UnionType
    {
        return $this->throw_union_type;
    }

    /**
     * @return list<CommentParameter> the list of (at)var annotations
     */
    public function getVariableList(): array
    {
        return $this->variable_list;
    }

    /**
     * @return list<ConditionalAssertion> the (at)phan-assert-if-true/(at)phan-assert-if-false annotations (also phpstan-, psalm-)
     */
    public function getConditionalAssertionList(): array
    {
        return $this->conditional_assertion_list;
    }

    /**
     * Sets the (at)phan-assert-if-true/(at)phan-assert-if-false annotations (called by the Builder)
     *
     * @param list<ConditionalAssertion> $conditional_assertion_list
     * @internal
     */
    public function setConditionalAssertionList(array $conditional_assertion_list): void
    {
        $this->conditional_assertion_list = $conditional_assertion_list;
    }

    /**
     * @return array<string,CommentParameter> the (at)param-out annotations (also phan-, phpstan-, psalm-), by the name of the parameter
     */
    public function getParamOutMap(): array
    {
        return $this->param_out_map;
    }

    /**
     * Sets the (at)param-out annotations (called by the Builder)
     *
     * @param array<string,CommentParameter> $param_out_map
     * @internal
     */
    public function setParamOutMap(array $param_out_map): void
    {
        $this->param_out_map = $param_out_map;
    }

    /**
     * @return array<string,Assertion> maps parameter names to assertions about those parameters
     */
    public function getParamAssertionMap(): array
    {
        return $this->param_assertion_map;
    }

    public function __toString(): string
    {
        // TODO: add new properties of Comment to this method
        // (magic methods, magic properties, custom @phan directives, etc.))
        $string = "/**\n";

        if (($this->comment_flags & Flags::IS_DEPRECATED) !== 0) {
            $string  .= " * @deprecated\n";
        }

        foreach ($this->variable_list as $variable) {
            $string  .= " * @var $variable\n";
        }

        foreach (\array_merge($this->parameter_map, $this->parameter_list) as $parameter) {
            $string  .= " * @param $parameter\n";
        }

        if ($this->return_comment) {
            $string .= " * @return {$this->return_comment->getType()}\n";
        }
        foreach ($this->throw_union_type->getTypeSet() as $type) {
            $string .= " * @throws {$type}\n";
        }

        $string .= " */\n";

        return $string;
    }
}
