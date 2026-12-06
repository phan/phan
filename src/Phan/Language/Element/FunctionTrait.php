<?php

declare(strict_types=1);

namespace Phan\Language\Element;

use AssertionError;
use ast;
use ast\Node;
use Closure;
use Phan\Analysis\ConditionVisitor;
use Phan\Analysis\EmitOnlyChecks;
use Phan\Analysis\FallbackMethodTypesVisitor;
use Phan\Analysis\NegatedConditionVisitor;
use Phan\Analysis\ParameterTypesAnalyzer;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\Comment\Assertion;
use Phan\Language\Element\Comment\ConditionalReturnType;
use Phan\Language\Element\Comment\CustomAnnotation;
use Phan\Language\Element\Comment\Parameter as CommentParameter;
use Phan\Language\FileRef;
use Phan\Language\FQSEN;
use Phan\Language\FQSEN\FullyQualifiedClassConstantName;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Template\TemplateVarianceUtil;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\ClosureDeclarationParameter;
use Phan\Language\Type\ClosureDeclarationType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FunctionLikeDeclarationType;
use Phan\Language\Type\GenericArrayType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NeverType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\StaticOrSelfType;
use Phan\Language\Type\TemplateType;
use Phan\Language\Type\TrueType;
use Phan\Language\Type\VoidType;
use Phan\Language\UnionType;
use Phan\Plugin\ConfigPluginSet;
use Phan\PluginV3;

use function count;
use function end;
use function is_int;
use function spl_object_id;

/**
 * This contains functionality common to global functions, closures, and methods
 * @see FunctionInterface - Classes using this trait use that interface
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 * @phan-file-suppress PhanPluginNoCommentOnPublicMethod TODO: Add comments
 */
trait FunctionTrait
{
    use HasAttributesTrait;

    /**
     * @var Comment|null This is reused when quick mode is off.
     */
    protected $comment;

    /**
     * State that few functions and methods have, in one array instead of a property each: a Method or Func is then
     * smaller (a Method fits in a smaller allocation size). Null if none of it is set; an absent key has the default value.
     * Copied with the object by clone, as the properties were.
     * - magic_method_template_type_list (default []): the template types of a magic method (`(at)method T pick<T>(T $value)`),
     *   which has no comment of its own
     * - phpdoc_output_references (default []): see recordOutputReferenceParamName()
     * - as_generator_template_type (default null): lazily generated representation of this as a generator type
     * - Method only: return_type_link_template_parameter_type_map, self_class_fqsen, inherited_throws_union_type,
     *   is_template_specialized, has_static_keyword_without_return_type, is_static_for_call_static,
     *   static_property_set_types, static_property_set_unknown_types, param_out_type_map_of_receiver,
     *   template_specialization_map (documented where Method reads them)
     *
     * @var ?array{magic_method_template_type_list?:list<TemplateType>,phpdoc_output_references?:list<string>,as_generator_template_type?:Type,return_type_link_template_parameter_type_map?:array<string,UnionType>,self_class_fqsen?:FullyQualifiedClassName,inherited_throws_union_type?:UnionType,is_template_specialized?:bool,has_static_keyword_without_return_type?:bool,is_static_for_call_static?:bool,static_property_set_types?:array<string,array{class:FullyQualifiedClassName,properties:array<string,array{type:UnionType,is_late_static:bool}>}>,static_property_set_unknown_types?:array<string,array<string,true>>,param_out_type_map_of_receiver?:array<string,UnionType>,template_specialization_map?:array<string,UnionType>}
     */
    private $rare_state = null;

    /**
     * Did we initialize the inner scope of this method?
     * Deferred because hydrating parameter defaults requires having all class constants be known
     * @var bool This is set to true immediately after scope initialization is finished.
     */
    protected $is_inner_scope_initialized  = false;

    /**
     * @var int the number of times that addParamsToScopeOfFunctionOrMethod() added the parameters of a user-defined element of this class
     * to its scope (the part of ensureScopeInitialized() that the rest of the analysis reads)
     */
    private static $scope_initialization_count = 0;

    /**
     * @var ?int set by (at)phan-mandatory-param comments
     */
    protected $last_mandatory_phpdoc_param_offset  = null;

    /** @return int flags from \Phan\Language\Element\Flags */
    abstract public function getPhanFlags(): int;

    /** @return bool true if all of the bits in $bits are true in $this->getPhanFlags() */
    abstract public function getPhanFlagsHasState(int $bits): bool;

    abstract public function setPhanFlags(int $phan_flags): void;

    /**
     * Records a change of the state owned by this element (TypedElement::bumpStateVersion())
     */
    abstract protected function bumpStateVersion(): void;

    /**
     * @return string
     * The (not fully-qualified) name of this element.
     */
    abstract public function getName(): string;

    /**
     * @return FQSEN
     * The fully-qualified structural element name of this
     * structural element
     */
    abstract public function getFQSEN(): FQSEN;

    /**
     * @return string
     * A representation of this function, closure, or method,
     * for issue messages.
     */
    public function getRepresentationForIssue(bool $show_args = false): string
    {
        $args_repr = '';
        if ($show_args) {
            $parameter_list = $this->parameter_list;
            if ($parameter_list) {
                $is_internal = $this->isPHPInternal();
                $args_repr = \implode(', ', \array_map(static function (Parameter $parameter) use ($is_internal): string {
                    return $parameter->getShortRepresentationForIssue($is_internal);
                }, $parameter_list));
            }
        }
        return $this->getFQSEN()->__toString() . '(' . $args_repr . ')';
    }

    /**
     * @return string
     * The name of this structural element (without namespace/class),
     * or a string for FunctionLikeDeclarationType which lacks a real FQSEN
     */
    public function getNameForIssue(): string
    {
        return $this->getName() . '()';
    }

    /**
     * @var int
     * The number of required parameters for the method
     */
    private $number_of_required_parameters = 0;

    /**
     * @var int
     * The number of optional parameters for the method.
     * Note that this is set to a large number in methods using varargs or func_get_arg*()
     */
    private $number_of_optional_parameters = 0;

    /**
     * @var int
     * The number of required (real) parameters for the method declaration.
     * For internal methods, ignores Phan's annotations.
     */
    private $number_of_required_real_parameters = 0;

    /**
     * @var int
     * The number of optional (real) parameters for the method declaration.
     * For internal methods, ignores Phan's annotations.
     * For user-defined methods, ignores presence of func_get_arg*()
     */
    private $number_of_optional_real_parameters = 0;

    /**
     * @var bool|null
     * Does any parameter type possibly require recursive analysis if more specific types are provided?
     * Caches the return value for $this->needsRecursiveAnalysis()
     */
    private $needs_recursive_analysis = null;

    /**
     * @var list<Parameter>
     * The list of parameters for this method
     * This will change while the method is being analyzed when the config quick_mode is false.
     */
    private $parameter_list = [];

    /**
     * @var ?int
     * The hash of the types for the list of parameters for this function/method.
     */
    private $parameter_list_hash = null;

    /**
     * @var ?bool
     * Whether or not this function/method has any pass by reference parameters.
     */
    private $has_pass_by_reference_parameters = null;

    /**
     * @var array<int,int>
     * @phan-var associative-array<int,int>
     * If the types for a parameter list were checked,
     * this contains the recursion depth for a given integer hash (smaller is earlier in recursion)
     */
    private $checked_parameter_list_hashes = [];

    /**
     * @var list<Parameter>
     * The list of *real* (not from phpdoc) parameters for this method.
     * This does not change after initialization.
     */
    private $real_parameter_list = [];

    /**
     * @var array<string,UnionType>
     * The list of unmodified *phpdoc* parameter types for this method.
     * This does not change after initialization.
     */
    private $phpdoc_parameter_type_map = [];

    /**
     * @var ?array<string,UnionType> the types that the arguments of the parameters passed by reference have after a call,
     * by the names of the parameters, when they are not those of the (at)param-out annotations of the comment
     * (inherited from an overridden method, or with the template types of the class substituted). See getParamOutTypeMap().
     */
    private $param_out_type_map = null;

    /**
     * @var ?UnionType
     * The unmodified *phpdoc* union type for this method.
     * Will be null without any (at)return statements.
     */
    private $phpdoc_return_type;

    /**
     * @var UnionType
     * The *real* (not from phpdoc) return type from this method.
     * This does not change after initialization.
     */
    private $real_return_type;

    /**
     * @var ?Closure(CodeBase, Context, FunctionInterface, list<Node|int|string|float>):UnionType
     */
    private $return_type_callback = null;

    /**
     * @var ?Closure(CodeBase, Context, FunctionInterface, list<Node|mixed>): array<string,UnionType>
     * infers the template types of this function from the arguments of a call (set with the closure for the return type)
     */
    private $template_type_map_callback = null;

    /**
     * @var ?\WeakMap<FunctionInterface,Closure(CodeBase, Context, FunctionInterface, list<Node|mixed>):UnionType>
     * The closure that resolves the template types of the return type from the arguments of a call, for the functions
     * where the closure of a plugin is used for the return type instead (see getDependentReturnTypeWithoutPlugin()).
     * (Static and only for those few functions, so that no function or method object gets larger for it)
     */
    private static $template_return_type_callback_of_plugin_overridden = null;

    /**
     * @var ?ConditionalReturnType
     * The conditional return type from phpdoc (e.g. `(at)return ($x is null ? A : B)`), if any.
     * Resolved per call site in getDependentReturnType() unless a plugin/template closure takes priority.
     */
    private $conditional_return_type = null;

    /**
     * @var ?Closure(CodeBase, Context, FunctionInterface, list<Node|int|string|float>, ?Node):void
     */
    private $function_call_analyzer_callback = null;

    /**
     * @var array<int,true>
     */
    private $function_call_analyzer_callback_set = [];

    /**
     * @var ?Closure(CodeBase, Context, FunctionInterface, Node, list<Node|int|string|float>, bool):Context
     * the closures that change the context when a call of this is used as a condition (see addConditionalCallClosure()),
     * combined into one closure that calls them in the order they were added
     */
    private $conditional_call_closure = null;

    /**
     * @var array<int,true> the spl_object_id() of the plugins (or of the closures added without a plugin) whose closures
     * are in $conditional_call_closure
     */
    private $conditional_call_closure_set = [];

    /**
     * @var FunctionLikeDeclarationType|null (Lazily generated representation of this as a closure type)
     */
    private $as_closure_declaration_type;

    /**
     * @var ?UnionType
     */
    private $original_return_type;

    /**
     * @return int
     * The number of optional real parameters on this function/method.
     * This may differ from getNumberOfOptionalParameters()
     * for internal modules lacking proper reflection info,
     * or if the installed module version's API changed from what Phan's stubs used,
     * or if a function/method uses variadics/func_get_arg*()
     *
     * @suppress PhanUnreferencedPublicMethod this is made available for plugins
     */
    public function getNumberOfOptionalRealParameters(): int
    {
        return $this->number_of_optional_real_parameters;
    }

    /**
     * @return int
     * The number of optional parameters on this method
     */
    public function getNumberOfOptionalParameters(): int
    {
        return $this->number_of_optional_parameters;
    }

    /**
     * The number of optional parameters
     */
    public function setNumberOfOptionalParameters(int $number): void
    {
        $this->bumpStateVersion();
        $this->number_of_optional_parameters = $number;
    }

    /**
     * @return int
     * The number of parameters in this function/method declaration.
     * Variadic parameters are counted only once.
     * TODO: Specially handle variadic parameters, either here or in ParameterTypesAnalyzer::analyzeOverrideRealSignature
     */
    public function getNumberOfRealParameters(): int
    {
        return $this->number_of_required_real_parameters +
               $this->number_of_optional_real_parameters;
    }

    /**
     * @return int
     * The maximum number of parameters to this function/method
     */
    public function getNumberOfParameters(): int
    {
        return $this->number_of_required_parameters +
               $this->number_of_optional_parameters;
    }

    /**
     * @return int
     * The number of required real parameters on this function/method.
     * This may differ for internal modules lacking proper reflection info,
     * or if the installed module version's API changed from what Phan's stubs used.
     */
    public function getNumberOfRequiredRealParameters(): int
    {
        return $this->number_of_required_real_parameters;
    }

    /**
     * @return int
     * The number of required parameters on this function/method
     */
    public function getNumberOfRequiredParameters(): int
    {
        return $this->number_of_required_parameters;
    }

    /**
     * Set the number of required parameters
     */
    public function setNumberOfRequiredParameters(int $number): void
    {
        $this->bumpStateVersion();
        $this->number_of_required_parameters = $number;
    }

    /**
     * @return bool
     * True if this method had no return type defined when it
     * was defined (either in the signature itself or in the
     * docblock).
     */
    public function isReturnTypeUndefined(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_RETURN_TYPE_UNDEFINED);
    }

    /**
     * @return bool
     * True if any of the following are true:
     * 1) This method had no return type defined when it was defined
     * 2) The setting `allow_overriding_vague_return_types` is enabled and the method had a vague enough return
     *      type that Phan would add types to it (return type is inferred from the method signature
     *      itself and the docblock).
     * 3) The setting `override_return_types` or `track_all_inferred_types` is enabled and the method has no hardcoded or dependent return type.
     */
    public function isReturnTypeModifiable(): bool
    {
        if ($this->isReturnTypeUndefined()) {
            return true;
        }

        $has_hardcoded_return_type = (bool) ($this->getPhanFlags() & Flags::HARDCODED_RETURN_TYPE);

        if (Config::getValue('override_return_types') || Config::get_track_all_inferred_types()) {
            if ($has_hardcoded_return_type || $this->hasDependentReturnType()) {
                // If the return type is hardcoded or we have a plugin that's inferring the return
                // type based on method params, assume that those will do a better job of
                // determining what the return type should actually be.
                return false;
            } else {
                return true;
            }
        }

        if (!Config::getValue('allow_overriding_vague_return_types')) {
            return false;
        }
        // Don't allow overriding method types if they have known overrides
        if ($this instanceof Method && $this->isOverriddenByAnother()) {
            return false;
        }
        if ($has_hardcoded_return_type) {
            return false;
        }
        $return_type = $this->getUnionType();
        // expect that $return_type has at least one type if isReturnTypeUndefined is false.
        foreach ($return_type->getTypeSet() as $type) {
            // Allow adding more specific types to ObjectType or MixedType.
            // TODO: Allow adding more specific types to Array
            if ($type instanceof ObjectType || $type instanceof MixedType) {
                return true;
            }
        }
        return false;
    }


    /**
     * @param bool $is_return_type_undefined
     * True if this method had no return type defined when it
     * was defined (either in the signature itself or in the
     * docblock).
     */
    public function setIsReturnTypeUndefined(
        bool $is_return_type_undefined
    ): void {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::IS_RETURN_TYPE_UNDEFINED,
            $is_return_type_undefined
        ));
    }

    /**
     * @return bool
     * True if this method returns a value
     * (i.e. it has a return with an expression)
     */
    public function hasReturn(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_RETURN);
    }

    /**
     * @return bool
     * True if this method yields any value(i.e. it is a \Generator)
     */
    public function hasYield(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_YIELD);
    }

    /**
     * @return bool
     * True if this method has static variables
     */
    public function hasStaticVariable(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_STATIC_VARIABLE);
    }

    /**
     * @param bool $has_return
     * Set to true to mark this method as having a
     * return value
     */
    public function setHasReturn(bool $has_return): void
    {
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::HAS_RETURN,
            $has_return
        ));
    }

    /**
     * @param bool $has_yield
     * Set to true to mark this method as having a
     * yield value
     */
    public function setHasYield(bool $has_yield): void
    {
        // TODO: In a future release of php-ast, this information will be part of the function node's flags.
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::HAS_YIELD,
            $has_yield
        ));
    }

    /**
     * @param bool $has_static_variable
     * Set to true to mark this method as having a
     * static variable
     */
    public function setHasStaticVariable(bool $has_static_variable): void
    {
        // TODO: In a future release of php-ast, this information will be part of the function node's flags.
        $this->setPhanFlags(Flags::bitVectorWithState(
            $this->getPhanFlags(),
            Flags::HAS_STATIC_VARIABLE,
            $has_static_variable
        ));
    }

    /**
     * @return list<Parameter>
     * A list of parameters on the method
     *
     * @suppress PhanPluginCanUseReturnType
     * FIXME: Figure out why adding `: array` causes failures elsewhere (combination with interface?)
     */
    public function getParameterList()
    {
        return $this->parameter_list;
    }

    /**
     * @return bool - Does any parameter type possibly require recursive analysis if more specific types are provided?
     *
     * If this returns true, there is at least one parameter and at least one of those can be overridden with a more specific type.
     */
    public function needsRecursiveAnalysis(): bool
    {
        return $this->needs_recursive_analysis ?? $this->fillNeedsRecursiveAnalysis();
    }

    private function fillNeedsRecursiveAnalysis(): bool
    {
        $this->bumpStateVersion();
        return $this->needs_recursive_analysis = $this->computeNeedsRecursiveAnalysis();
    }

    private function computeNeedsRecursiveAnalysis(): bool
    {
        if (!$this->getNode()) {
            // E.g. this can be the case for magic methods, internal methods, stubs, etc.
            return false;
        }

        foreach ($this->parameter_list as $parameter) {
            if ($parameter->getNonVariadicUnionType()->shouldBeReplacedBySpecificTypes()) {
                return true;
            }
            if ($parameter->isPassByReference() && $parameter->getReferenceType() !== Flags::IS_WRITE_REFERENCE) {
                return true;
            }
        }
        return false;
    }

    /**
     * Gets the $ith parameter for the **caller**.
     * In the case of variadic arguments, an infinite number of parameters exist.
     * (The callee would see variadic arguments(T ...$args) as a single variable of type T[],
     * while the caller sees a place expecting an expression of type T.
     *
     * @param int $i - offset of the parameter.
     * @return Parameter|null The parameter type that the **caller** observes.
     */
    public function getParameterForCaller(int $i): ?Parameter
    {
        $list = $this->parameter_list;
        if (count($list) === 0) {
            return null;
        }
        $parameter = $list[$i] ?? null;
        if ($parameter) {
            return $parameter->asNonVariadic();
        }
        $last_parameter = $list[count($list) - 1];
        if ($last_parameter->isVariadic()) {
            return $last_parameter->asNonVariadic();
        }
        return null;
    }

    /**
     * Gets the $ith parameter for the **caller** (with real types).
     * In the case of variadic arguments, an infinite number of parameters exist.
     * (The callee would see variadic arguments(T ...$args) as a single variable of type T[],
     * while the caller sees a place expecting an expression of type T.
     *
     * @param int $i - offset of the parameter.
     * @return Parameter|null The real parameter type (from php signature) that the **caller** observes.
     */
    public function getRealParameterForCaller(int $i): ?Parameter
    {
        $list = $this->real_parameter_list;
        if (count($list) === 0) {
            return null;
        }
        $parameter = $list[$i] ?? null;
        if ($parameter) {
            return $parameter->asNonVariadic();
        }
        $last_parameter = $list[count($list) - 1];
        if ($last_parameter->isVariadic()) {
            return $last_parameter->asNonVariadic();
        }
        return null;
    }

    /**
     * @param list<Parameter> $parameter_list
     * A list of parameters to set on this method
     * (When quick_mode is false, this is also called to temporarily
     * override parameter types, etc.)
     * @internal
     */
    public function setParameterList(array $parameter_list): void
    {
        $this->bumpStateVersion();
        $this->parameter_list = $parameter_list;
        if (\is_null($this->parameter_list_hash)) {
            $this->initParameterListInfo();
        }
    }

    /**
     * Called to lazily initialize properties of $this derived from $this->parameter_list
     */
    private function initParameterListInfo(): void
    {
        $parameter_list = $this->parameter_list;
        $this->parameter_list_hash = self::computeParameterListHash($parameter_list);
        $has_pass_by_reference_parameters = false;
        foreach ($parameter_list as $param) {
            if ($param->isPassByReference()) {
                $has_pass_by_reference_parameters = true;
                break;
            }
        }
        $this->has_pass_by_reference_parameters = $has_pass_by_reference_parameters;
    }

    /**
     * Called to generate a hash of a given parameter list, to avoid calling this on the same parameter list twice.
     *
     * @param list<Parameter> $parameter_list
     *
     * @return int 32-bit or 64-bit hash. Not likely to collide unless there are around 2^16 possible union types on 32-bit, or around 2^32 on 64-bit.
     *    (Collisions aren't a concern; The memory/runtime would probably be a bigger issue than collisions in non-quick mode.)
     */
    private static function computeParameterListHash(array $parameter_list): int
    {
        // Choosing a small value to fit inside of a packed array.
        if (\count($parameter_list) === 0) {
            return 0;
        }
        if (Config::get_quick_mode()) {
            return 0;
        }
        $param_repr = '';
        foreach ($parameter_list as $param) {
            $param_repr .= $param->getUnionType()->__toString() . ',';
        }
        $raw_bytes = \md5($param_repr, true);
        return \unpack(\PHP_INT_SIZE === 8 ? 'q' : 'l', $raw_bytes)[1];
    }

    /**
     * @return list<Parameter> $parameter_list
     * A list of parameters (not from phpdoc) that were set on this method. The parameters will be cloned.
     *
     * @suppress PhanPluginCanUseReturnType
     * FIXME: Figure out why adding `: array` causes failures elsewhere (combination with interface?)
     */
    public function getRealParameterList()
    {
        // Excessive cloning, to ensure that this stays immutable.
        return \array_map(static function (Parameter $param): Parameter {
            return clone($param);
        }, $this->real_parameter_list);
    }

    /**
     * @param list<Parameter> $parameter_list
     * A list of parameters (not from phpdoc) to set on this method. The parameters will be cloned.
     */
    public function setRealParameterList(array $parameter_list): void
    {
        $this->bumpStateVersion();
        $this->real_parameter_list = \array_map(static function (Parameter $param): Parameter {
            return clone($param);
        }, $parameter_list);

        $required_count = self::computeNumberOfRequiredParametersForList($parameter_list);
        $optional_count = \count($parameter_list) - $required_count;
        $this->number_of_required_real_parameters = $required_count;
        $this->number_of_optional_real_parameters = $optional_count;
    }

    /**
     * Returns the real parameters of this function-like without cloning them (unlike getRealParameterList()).
     * The caller must not modify them.
     *
     * @return list<Parameter>
     * @internal
     */
    public function getRealParameterListWithoutCloning(): array
    {
        return $this->real_parameter_list;
    }

    /**
     * @internal - moves real parameter defaults to the inferred phpdoc parameters
     */
    public function inheritRealParameterDefaults(): void
    {
        // The parameters record their own changes; this records that this method's parameters changed.
        $this->bumpStateVersion();
        foreach ($this->real_parameter_list as $i => $real_parameter) {
            $parameter = $this->parameter_list[$i] ?? null;
            if (!$parameter || $parameter->isVariadic() || $real_parameter->isVariadic()) {
                // No more parameters
                // TODO: Properly inherit variadic real types
                return;
            }
            $real_type = $real_parameter->getUnionType();
            if (!$real_type->isEmpty()) {
                $parameter->setUnionType($parameter->getUnionType()->withRealTypeSet($real_type->getTypeSet()));
            }
            if (!$real_parameter->hasDefaultValue()) {
                continue;
            }

            if (!$parameter->isOptional() || $parameter->isVariadic()) {
                continue;
            }
            $parameter->copyDefaultValueFrom($real_parameter);
        }
    }

    /**
     * @param list<Parameter> $parameter_list
     */
    protected static function computeNumberOfRequiredParametersForList(array $parameter_list): int
    {
        for ($i = \count($parameter_list) - 1; $i >= 0; $i--) {
            $parameter = $parameter_list[$i];
            if (!$parameter->isOptional()) {
                return $i + 1;
            }
        }
        return 0;
    }

    /**
     * @param UnionType $union_type
     * The real (non-phpdoc) return type of this method in its given context.
     */
    public function setRealReturnType(UnionType $union_type): void
    {
        // TODO: was `self` properly resolved already? What about in subclasses?
        $this->bumpStateVersion();
        $this->real_return_type = $union_type;
    }

    /**
     * @return UnionType
     * The type of this method in its given context.
     */
    public function getRealReturnType(): UnionType
    {
        if (!$this->real_return_type) {
            // Incomplete patch for https://github.com/phan/phan/issues/670
            return UnionType::empty();
            // throw new \Error(sprintf("Failed to get real return type in %s method %s", (string)$this->getClassFQSEN(), (string)$this));
        }
        // Clone the union type, to be certain it will remain immutable.
        return $this->real_return_type;
    }

    /**
     * @param Parameter $parameter
     * A parameter to append to the parameter list
     * @internal
     */
    public function appendParameter(Parameter $parameter): void
    {
        $this->bumpStateVersion();
        $this->parameter_list[] = $parameter;
    }

    /**
     * @return void
     *
     * Call this before calling appendParameter, if parameters were already added.
     * @internal
     */
    public function clearParameterList(): void
    {
        $this->bumpStateVersion();
        $this->parameter_list = [];
        $this->parameter_list_hash = null;
    }

    /**
     * @return bool whether the body of the function calls func_get_args(), func_get_arg() or func_num_args()
     * (the parse phase then lets the function take any number of arguments), and the function is not variadic.
     */
    private static function readsArgumentsDynamically(FunctionInterface $function): bool
    {
        if ($function->getNumberOfOptionalParameters() < FunctionInterface::INFINITE_PARAMETERS) {
            return false;
        }
        // (`__call()` and `__callStatic()` take any number of arguments as well, without reading them that way)
        if ($function instanceof Method && \in_array(\strtolower($function->getName()), ['__call', '__callstatic'], true)) {
            return false;
        }
        foreach ($function->getParameterList() as $parameter) {
            if ($parameter->isVariadic()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Adds types from comments to the params of a user-defined function or method.
     * Also adds the types from defaults, and emits warnings for certain violations.
     *
     * Conceptually, Func and Method should have defaults/comments analyzed in the same way.
     *
     * This does nothing if $function is for an internal method.
     *
     * @param Context $context
     * The context in which the node appears
     *
     * @param CodeBase $code_base
     *
     * @param FunctionInterface $function - A Func or Method to add params to the local scope of.
     *
     * @param Comment $comment - processed doc comment of $node, with params
     */
    public static function addParamsToScopeOfFunctionOrMethod(
        Context $context,
        CodeBase $code_base,
        FunctionInterface $function,
        Comment $comment
    ): void {
        if ($function->isPHPInternal()) {
            return;
        }
        ++self::$scope_initialization_count;
        $parameter_offset = 0;
        $function_parameter_list = $function->getParameterList();
        $real_parameter_name_map = [];
        if ($function->getPhanFlags() & Flags::NO_NAMED_ARGUMENTS) {
            foreach ($function_parameter_list as $parameter) {
                $parameter->setHasNoNamedArguments();
            }
        }
        foreach ($function_parameter_list as $parameter) {
            $real_parameter_name_map[$parameter->getName()] = $parameter;
            self::addParamToScopeOfFunctionOrMethod(
                $context,
                $code_base,
                $function,
                $comment,
                $parameter_offset,
                $parameter
            );
            ++$parameter_offset;
        }

        $valid_comment_parameter_type_map = [];
        // The arguments of a function that reads them with func_get_args(), func_get_arg() or func_num_args() can only be documented with (at)param.
        $reads_arguments_dynamically = null;
        foreach ($comment->getParameterMap() as $comment_parameter_name => $comment_parameter) {
            if (!\array_key_exists($comment_parameter_name, $real_parameter_name_map)) {
                $reads_arguments_dynamically ??= self::readsArgumentsDynamically($function);
                if ($reads_arguments_dynamically) {
                    continue;
                }
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    count($real_parameter_name_map) > 0 ? Issue::CommentParamWithoutRealParam : Issue::CommentParamOnEmptyParamList,
                    $comment_parameter->getLineno(),
                    $comment_parameter_name,
                    (string)$function
                );
                continue;
            }
            // Record phpdoc types to check if they are narrower than real types, later.
            // Only keep non-empty types.
            $comment_parameter_type = $comment_parameter->getUnionType();
            if (!$comment_parameter_type->isEmpty()) {
                $valid_comment_parameter_type_map[$comment_parameter_name] = $comment_parameter_type;
            }
            if ($comment_parameter->isIgnoredReference()) {
                $real_parameter_name_map[$comment_parameter_name]->setIsIgnoredReference();
            } elseif ($comment_parameter->isOutputReference()) {
                $real_parameter_name_map[$comment_parameter_name]->setIsOutputReference();
            }
        }
        foreach ($comment->getParamOutMap() as $comment_parameter_name => $comment_parameter) {
            $real_parameter = $real_parameter_name_map[$comment_parameter_name] ?? null;
            $is_parameter = $real_parameter instanceof Parameter;
            if ($is_parameter && $real_parameter->isPassByReference()) {
                continue;
            }
            Issue::maybeEmit(
                $code_base,
                $context,
                $is_parameter ? Issue::CommentParamOutOnNonReferenceParam : Issue::CommentParamOutWithoutRealParam,
                $comment_parameter->getLineno(),
                $comment_parameter_name,
                $function->getRepresentationForIssue()
            );
        }
        foreach ($comment->getVariableList() as $comment_variable) {
            if (\array_key_exists($comment_variable->getName(), $real_parameter_name_map)) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CommentVarInsteadOfParam,
                    $comment_variable->getLineno(),
                    $comment_variable->getName(),
                    (string)$function
                );
                continue;
            }
        }
        $function->setPHPDocParameterTypeMap($valid_comment_parameter_type_map);
        if ($function instanceof Method) {
            $function->checkForTemplateTypes();
        }
        // Special, for libraries which use this for to document variadic param lists.
    }

    /**
     * Internally used.
     */
    public static function addParamToScopeOfFunctionOrMethod(
        Context $context,
        CodeBase $code_base,
        FunctionInterface $function,
        Comment $comment,
        int $parameter_offset,
        Parameter $parameter
    ): void {
        if ($function->isPHPInternal()) {
            return;
        }
        $real_type_set = $parameter->getNonVariadicUnionType()->getRealTypeSet();
        $parameter_name = $parameter->getName();
        $is_mandatory_in_phpdoc = false;
        if ($comment->hasParameterWithNameOrOffset(
            $parameter_name,
            $parameter_offset
        )) {
            $comment_param = $comment->getParameterWithNameOrOffset(
                $parameter_name,
                $parameter_offset
            );
            if ($comment_param->isMandatoryInPHPDoc()) {
                $is_mandatory_in_phpdoc = true;
            }
        } else {
            $comment_param = null;
        }

        // Check overridden methods (from parent classes/interfaces) for @phan-mandatory-param
        //
        // This walk runs for every parameter of every method, so skip it entirely when the
        // annotation does not occur anywhere in the parsed codebase - in that case it cannot
        // find anything. Parsing is complete before this runs, so the flag is final here.
        if (!$is_mandatory_in_phpdoc && $function instanceof Method && $code_base->sawMandatoryParamAnnotation()) {
            if ($function !== EmitOnlyChecks::$method_with_skippable_mandatory_param_walk) {
                $is_mandatory_in_phpdoc = self::isParameterMandatoryInOverriddenMethod($code_base, $function, $parameter_name, $parameter_offset);
            } elseif (EmitOnlyChecks::$verify_skipped_ancestor_walks) {
                // PHAN_VERIFY_SKIPPED_CHECKS=1: run the walk, and verify that it found nothing and had no side effects.
                $is_mandatory_in_phpdoc = EmitOnlyChecks::verifySkippedAncestorWalk(
                    $code_base,
                    $function,
                    EmitOnlyChecks::MANDATORY_PARAM_WALK,
                    static function () use ($code_base, $function, $parameter_name, $parameter_offset): bool {
                        return self::isParameterMandatoryInOverriddenMethod($code_base, $function, $parameter_name, $parameter_offset);
                    }
                );
            } else {
                // Skipped: no method with this name has a parameter marked (at)phan-mandatory-param (see EmitOnlyChecks::beginAnalyzingMethod())
                EmitOnlyChecks::$skipped_ancestor_walk_count[EmitOnlyChecks::MANDATORY_PARAM_WALK]++;
            }
        }

        if ($is_mandatory_in_phpdoc) {
            $function->recordHasMandatoryPHPDocParamAtOffset($parameter_offset);
        }
        $has_no_native_type = $parameter->getNonVariadicUnionType()->isEmpty();
        if ($has_no_native_type) {
            // If there is no type specified in PHP, check
            // for a docComment with @param declarations. We
            // assume order in the docComment matches the
            // parameter order in the code
            if ($comment_param) {
                $comment_param_type = $comment_param->getUnionType();
                if ($parameter->isVariadic() !== $comment_param->isVariadic()) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        $parameter->isVariadic() ? Issue::TypeMismatchVariadicParam : Issue::TypeMismatchVariadicComment,
                        $comment_param->getLineno(),
                        $comment_param->__toString(),
                        $parameter->__toString()
                    );
                }

                // if ($parameter->isCloneOfVariadic()) { throw new \Error("Impossible\n"); }
                $parameter->addUnionType($comment_param_type);
            }
        }

        // If there's a default value on the parameter, check to
        // see if the type of the default is cool with the
        // specified type.
        if ($parameter->hasDefaultValue()) {
            $default_literal_type = $parameter->getDefaultValueLiteralType();
            $default_is_null = $default_literal_type->isType(NullType::instance(false));
            // If the default type isn't null and can't cast
            // to the parameter's declared type, emit an
            // issue.
            if (!$default_is_null) {
                if (!$default_literal_type->canCastToUnionType(
                    $parameter->getUnionType(),
                    $code_base
                )) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::TypeMismatchDefault,
                        $function->getFileRef()->getLineNumberStart(),
                        (string)$parameter->getUnionType(),
                        $parameter_name,
                        (string)$default_literal_type
                    );
                }
            }

            // If there are no types on the parameter, the
            // default shouldn't be treated as the one
            // and only allowable type.
            $was_empty = $parameter->getUnionType()->isEmpty();

            // If we have no other type info about a parameter,
            // just because it has a default value of null
            // doesn't mean that is its type. Any type can default
            // to null
            if ($default_is_null) {
                if ($was_empty) {
                    $parameter->addUnionType(MixedType::instance(true)->asPHPDocUnionType());
                } elseif ($has_no_native_type && !$parameter->getNonVariadicUnionType()->containsNullableOrMixed()) {
                    // PHP accepts null for a parameter without a native type and with the default null,
                    // whatever the (at)param annotation says (`@param string $x` for `$x = null` is `?string`).
                    $parameter->addType(NullType::instance(false));
                    $parameter->setHasNullFromDefault();
                }
                // The parameter constructor or above check for wasEmpty already took care of null default case
            } else {
                $param_nonvariadic_type = $parameter->getNonVariadicUnionType();
                if ($was_empty) {
                    $default_type = $default_literal_type->withFlattenedArrayShapeOrLiteralTypeInstances()
                        ->withRealTypeSet($param_nonvariadic_type->getRealTypeSet());
                    $parameter->addUnionType(self::inferNormalizedTypesOfDefault($default_type));
                    if (!Config::getValue('guess_unknown_parameter_type_using_default')) {
                        $parameter->addUnionType(MixedType::instance(false)->asPHPDocUnionType());
                    }
                } else {
                    $flattened_default_type = $default_literal_type->withFlattenedArrayShapeTypeInstances();
                    foreach ($flattened_default_type->getTypeSet() as $default_type_part) {
                        if (!$param_nonvariadic_type->hasType($default_type_part)) {
                            // if ($parameter->isCloneOfVariadic()) { throw new \Error("Impossible\n"); }
                            $non_literal_default_type_part = $default_type_part->asNonLiteralType();
                            if (
                                !$param_nonvariadic_type->hasType($non_literal_default_type_part) &&
                                // Don't add both `int` and `?int` to the same set.
                                !$param_nonvariadic_type->hasType($non_literal_default_type_part->withIsNullable(true))
                            ) {
                                $parameter->addType($non_literal_default_type_part);
                            }
                        }
                    }
                }
            }
        }
        // Keep the real type set of the parameter to make redundant condition detection more accurate.
        $new_parameter_type = $parameter->getNonVariadicUnionType()->withRealTypeSet($real_type_set);
        if ($real_type_set) {
            $new_parameter_type = $new_parameter_type->asNormalizedTypes();
        }
        $parameter->setUnionType($new_parameter_type);
    }

    /**
     * Returns true if the doc comment of a method that $method overrides marks the parameter $parameter_name
     * (or the parameter at $parameter_offset) as `@phan-mandatory-param`.
     */
    private static function isParameterMandatoryInOverriddenMethod(
        CodeBase $code_base,
        Method $method,
        string $parameter_name,
        int $parameter_offset
    ): bool {
        foreach ($method->getOverriddenMethods($code_base) as $overridden_method) {
            $overridden_comment = $overridden_method->getComment();
            if ($overridden_comment && $overridden_comment->hasParameterWithNameOrOffset($parameter_name, $parameter_offset)) {
                $overridden_param = $overridden_comment->getParameterWithNameOrOffset($parameter_name, $parameter_offset);
                if ($overridden_param->isMandatoryInPHPDoc()) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function inferNormalizedTypesOfDefault(UnionType $default_type): UnionType
    {
        $type_set = $default_type->getTypeSet();
        if (\count($type_set) === 0) {
            return $default_type;
        }
        $normalized_default_type = UnionType::empty();
        foreach ($type_set as $type) {
            if ($type instanceof FalseType || $type instanceof NullType) {
                return MixedType::instance(false)->asPHPDocUnionType();
            } elseif ($type instanceof GenericArrayType) {
                // Ideally should be the **only** type.
                $normalized_default_type = $normalized_default_type->withType(ArrayType::instance(false));
            } elseif ($type instanceof TrueType) {
                // e.g. for `function myFn($x = true) { }, $x is probably of type bool, but we're less sure about the type of $x from `$x = false`
                $normalized_default_type = $normalized_default_type->withType(BoolType::instance(false));
            } else {
                $normalized_default_type = $normalized_default_type->withType($type);
            }
        }
        return $normalized_default_type;
    }

    /**
     * @param array<string,UnionType> $parameter_map maps a subset of param names to the unmodified phpdoc parameter types. This may differ from real parameter types.
     */
    public function setPHPDocParameterTypeMap(array $parameter_map): void
    {
        $this->bumpStateVersion();
        $this->phpdoc_parameter_type_map = $parameter_map;
    }

    /**
     * Records the fact that $parameter_name is an output-only reference.
     * @param string $parameter_name
     * @suppress PhanUnreferencedPublicMethod
     * @unused - TODO: Clean up this and phpdoc_output_references
     */
    public function recordOutputReferenceParamName(string $parameter_name): void
    {
        $this->bumpStateVersion();
        $this->rare_state['phpdoc_output_references'][] = $parameter_name;
    }

    /**
     * @return list<string> list of output references. Usually empty.
     */
    public function getOutputReferenceParamNames(): array
    {
        return $this->rare_state['phpdoc_output_references'] ?? [];
    }

    /**
     * @return array<string,UnionType> the types that the arguments of the parameters passed by reference have after a call,
     * from (at)param-out annotations (also phan-, phpstan-, psalm-, or inherited from an overridden method), by the names of the parameters.
     * Usually empty.
     */
    public function getParamOutTypeMap(): array
    {
        if ($this->param_out_type_map !== null) {
            return $this->param_out_type_map;
        }
        $comment_map = $this->comment?->getParamOutMap();
        if (!$comment_map) {
            return [];
        }
        // (An annotation for a parameter that is not passed by reference is reported, see addParamsToScopeOfFunctionOrMethod(),
        // and has no effect: the type is only used for the arguments of parameters passed by reference)
        return \array_map(static function (CommentParameter $comment_parameter): UnionType {
            return $comment_parameter->getUnionType();
        }, $comment_map);
    }

    private function isTemplateTypeUsedInParamOutType(TemplateType $template_type): bool
    {
        foreach ($this->getParamOutTypeMap() as $type) {
            if ($type->usesTemplateType($template_type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sets the type that the argument of the parameter $name passed by reference has after a call (e.g. inherited from an overridden method)
     */
    public function setParamOutType(string $name, UnionType $type): void
    {
        $this->bumpStateVersion();
        $map = $this->getParamOutTypeMap();
        $map[$name] = $type;
        $this->param_out_type_map = $map;
    }

    /**
     * @return array<string,UnionType> maps a subset of param names to the unmodified phpdoc parameter types.
     */
    public function getPHPDocParameterTypeMap(): array
    {
        return $this->phpdoc_parameter_type_map;
    }

    /**
     * @param ?UnionType $type the raw phpdoc union type
     */
    public function setPHPDocReturnType(?UnionType $type): void
    {
        $this->bumpStateVersion();
        $this->phpdoc_return_type = $type;
    }

    /**
     * @return ?UnionType the raw phpdoc union type
     * @suppress PhanUnreferencedPublicMethod this is made available for plugins or future features.
     */
    public function getPHPDocReturnType(): ?UnionType
    {
        return $this->phpdoc_return_type;
    }

    /**
     * Returns true if the param list has an instance of PassByReferenceVariable
     * If it does, the method has to be analyzed even if the same parameter types were analyzed already
     * @param list<Variable> $parameter_list
     */
    private function hasPassByReferenceVariable(array $parameter_list): bool
    {
        // Common case: function doesn't have any references in parameter list
        if ($this->has_pass_by_reference_parameters === false) {
            return false;
        }
        foreach ($parameter_list as $param) {
            if ($param instanceof PassByReferenceVariable) {
                return true;
            }
        }
        return false;
    }

    /**
     * Forgets the lists of parameter types that this was already analyzed with (see analyzeWithNewParams()).
     * Called before pass 2 of --analyze-twice, which reports the issues: the issues of pass 1 are discarded,
     * and the types that the body uses may have changed since.
     */
    public function clearCheckedParameterListHashes(): void
    {
        $this->bumpStateVersion();
        $this->checked_parameter_list_hashes = [];
    }

    /**
     * analyzeWithNewParams is called only when the quick_mode config is false.
     * The new types are inferred based on the caller's types.
     * As an optimization, this refrains from re-analyzing the method/function it has already been analyzed for those param types
     * (With an equal or larger remaining recursion depth)
     *
     * @param list<Parameter> $parameter_list
     */
    public function analyzeWithNewParams(Context $context, CodeBase $code_base, array $parameter_list): Context
    {
        if (Issue::$is_hiding_issues) {
            // A call in code that cannot run on any targeted PHP version (see PHPVersionGuard) does not analyze the body of the function again:
            // an analysis whose issues are hidden must not mark the body (or the nodes in it) as checked for a later call in live code.
            return $context;
        }
        $hash = self::computeParameterListHash($parameter_list);
        $has_pass_by_reference_variable = null;
        // Nothing to do, except if PassByReferenceVariable was used
        if ($hash === $this->parameter_list_hash) {
            if (!$this->hasPassByReferenceVariable($parameter_list)) {
                // Have to analyze pass by reference variables anyway
                return $context;
            }
            $has_pass_by_reference_variable = true;
        }
        // Check if we've already analyzed this method with those given types,
        // with as much or even more depth left in the recursion.
        // (getRecursionDepth() increases as the program recurses downward)
        $old_recursion_depth_for_hash = $this->checked_parameter_list_hashes[$hash] ?? null;
        $new_recursion_depth_for_hash = $this->getRecursionDepth();
        if ($old_recursion_depth_for_hash !== null) {
            if ($new_recursion_depth_for_hash >= $old_recursion_depth_for_hash) {
                if (!($has_pass_by_reference_variable ?? $this->hasPassByReferenceVariable($parameter_list))) {
                    return $context;
                }
                // Have to analyze pass by reference variables anyway
                $new_recursion_depth_for_hash = $old_recursion_depth_for_hash;
            }
        }
        // Record the fact that it has already been analyzed,
        // along with the depth of recursion so far.
        $this->bumpStateVersion();
        $this->checked_parameter_list_hashes[$hash] = $new_recursion_depth_for_hash;
        return $this->analyze($context, $code_base);
    }

    /**
     * Analyze this with original parameter types or types from arguments.
     */
    abstract public function analyze(Context $context, CodeBase $code_base): Context;

    /** @return int the current depth of recursive non-quick analysis. */
    abstract public function getRecursionDepth(): int;

    /** @return Node|null the node of this function-like's declaration, if any exist and were kept for recursive non-quick analysis. */
    abstract public function getNode(): ?Node;

    /** @return Context location and scope where this was declared. */
    abstract public function getContext(): Context;

    /** @return FileRef location where this was declared. */
    abstract public function getFileRef(): FileRef;

    /**
     * Returns true if the return type depends on the argument, and a plugin makes Phan aware of that.
     */
    public function hasDependentReturnType(): bool
    {
        return $this->return_type_callback !== null || $this->conditional_return_type !== null;
    }

    /**
     * Returns a union type based on $args_node and $context
     *
     * @param CodeBase $code_base
     * @param Context $context
     * @param list<Node|int|string|float> $args
     */
    public function getDependentReturnType(CodeBase $code_base, Context $context, array $args): UnionType
    {
        $callback = $this->return_type_callback;
        if ($callback) {
            // @phan-suppress-next-line PhanTypeMismatchArgument
            $result = $callback($code_base, $context, $this, $args);
        } else {
            // Callers should check hasDependentReturnType
            $result = $this->resolveConditionalReturnType($code_base, $context, $args) ?? $this->getUnionType();
        }
        if (!$result->hasRealTypeSet()) {
            $real_return_type = $this->getRealReturnType();
            if (!$real_return_type->isEmpty()) {
                return $result->withRealTypeSet($real_return_type->getTypeSet());
            }
        }
        return $result;
    }

    /**
     * Returns the type of a call of this function as it is without the return type closure of a plugin:
     * the declared return type with its conditional return type and template types resolved from the arguments.
     *
     * A plugin's closure for a function name can use this for a function of that name which it does not model
     * (e.g. a polyfill declared by the analyzed code in place of the internal function).
     *
     * @param list<Node|int|string|float> $args
     */
    public function getDependentReturnTypeWithoutPlugin(CodeBase $code_base, Context $context, array $args): UnionType
    {
        $callback = self::$template_return_type_callback_of_plugin_overridden[$this] ?? null;
        if ($callback) {
            // @phan-suppress-next-line PhanTypeMismatchArgument
            return $callback($code_base, $context, $this, $args);
        }
        return $this->resolveConditionalReturnType($code_base, $context, $args) ?? $this->getUnionType();
    }

    public function setDependentReturnTypeClosure(Closure $closure): void
    {
        $this->bumpStateVersion();
        if ($this->template_type_map_callback !== null && $this->return_type_callback !== null) {
            // The closure being replaced is the one for the template types: keep it for getDependentReturnTypeWithoutPlugin().
            self::$template_return_type_callback_of_plugin_overridden ??= new \WeakMap();
            self::$template_return_type_callback_of_plugin_overridden[$this] = $this->return_type_callback;
        }
        $this->return_type_callback = $closure;
        // (A closure of a plugin replaces the one for the template types)
        $this->template_type_map_callback = null;
    }

    /**
     * @return ?ConditionalReturnType the phpdoc conditional return type (e.g. `(at)return ($x is null ? A : B)`), if any
     */
    public function getConditionalReturnType(): ?ConditionalReturnType
    {
        return $this->conditional_return_type;
    }

    /**
     * Sets the phpdoc conditional return type (or removes it, with null)
     */
    public function setConditionalReturnType(?ConditionalReturnType $conditional): void
    {
        $this->bumpStateVersion();
        $this->conditional_return_type = $conditional;
    }

    /**
     * Emits an issue for every parameter named in the conditional return type that this function doesn't declare.
     */
    public function warnAboutUndeclaredConditionalReturnParams(CodeBase $code_base, Context $context): void
    {
        $conditional = $this->conditional_return_type;
        if (!$conditional) {
            return;
        }
        foreach ($conditional->getParamNames() as $param_name) {
            if ($this->getParamIndexForName($param_name) === null) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::CommentReturnConditionalWithoutRealParam,
                    $conditional->getLineno() ?: $context->getLineNumberStart(),
                    $param_name,
                    $this->getRepresentationForIssue()
                );
            }
        }
    }

    /**
     * Resolves the phpdoc conditional return type for a call with the given arguments.
     *
     * @param list<Node|int|string|float|UnionType> $args the arguments in declaration order (see ArgumentType::normalizeNamedArgs)
     * @param array<string,UnionType> $template_type_map the template types inferred for this call, substituted into the
     *        conditional (including the condition itself, e.g. `$x is T`) before resolving it.
     * @return ?UnionType null if this function has no conditional return type
     */
    public function resolveConditionalReturnType(CodeBase $code_base, Context $context, array $args, array $template_type_map = []): ?UnionType
    {
        return $this->resolveConditionalReturnTypeInner($code_base, $context, $args, $template_type_map, true);
    }

    /**
     * Like resolveConditionalReturnType(), but without adding the declaring class for `static`
     * (to tell whether the chosen branch declares that class itself, as `self` does).
     *
     * @param list<Node|int|string|float|UnionType> $args
     */
    public function resolveConditionalReturnTypeWithUnmodifiedStatic(CodeBase $code_base, Context $context, array $args): ?UnionType
    {
        if (!$this->conditional_return_type) {
            return null;
        }
        // (With the template types of the function inferred from the arguments, as for the call: `(at)return (TArg is null ? static : self)`)
        $callback = $this->template_type_map_callback;
        // @phan-suppress-next-line PhanTypeMismatchArgument
        $template_type_map = $callback && $this->conditional_return_type->hasTemplateTypeRecursive() ? $callback($code_base, $context, $this, $args) : [];
        return $this->resolveConditionalReturnTypeInner($code_base, $context, $args, $template_type_map, false);
    }

    /**
     * @param list<Node|int|string|float|UnionType> $args
     * @return ?array<string,UnionType> the template types of this function inferred from the arguments of a call,
     * or null if this function has none that are inferred from the arguments
     */
    public function getTemplateTypeMapForCall(CodeBase $code_base, Context $context, array $args): ?array
    {
        $callback = $this->template_type_map_callback;
        // @phan-suppress-next-line PhanTypeMismatchArgument
        return $callback ? $callback($code_base, $context, $this, $args) : null;
    }

    /**
     * @param list<Node|int|string|float|UnionType> $args
     * @param array<string,UnionType> $template_type_map
     */
    private function resolveConditionalReturnTypeInner(CodeBase $code_base, Context $context, array $args, array $template_type_map, bool $expand_static): ?UnionType
    {
        $conditional = $this->conditional_return_type;
        if (!$conditional) {
            return null;
        }
        if ($template_type_map && $conditional->hasTemplateTypeRecursive()) {
            $conditional = $conditional->mapTypes(static function (UnionType $type) use ($template_type_map): UnionType {
                return $type->withTemplateParameterTypeMap($template_type_map);
            });
        }
        $arg_type_cache = [];
        $lookup = function (string $param_name) use ($code_base, $context, $args, &$arg_type_cache): ?UnionType {
            if (!\array_key_exists($param_name, $arg_type_cache)) {
                $arg_type_cache[$param_name] = $this->computeArgumentTypeForConditionalReturn($code_base, $context, $args, $param_name);
            }
            return $arg_type_cache[$param_name];
        };
        $constant_lookup = function (string $param_name) use ($code_base, $context, $args): ?FullyQualifiedClassConstantName {
            return $this->computeArgumentEnumCaseForConditionalReturn($code_base, $context, $args, $param_name);
        };
        $result = $this->withoutTypesIncompatibleWithRealReturnType($code_base, $conditional->resolve($code_base, $lookup, $constant_lookup));
        if ($result->isEmpty()) {
            // Nothing in the chosen branch is compatible with the real signature, which is what a successful call returns.
            $real_return_type = $this->getRealReturnType();
            $result = $real_return_type->isEmpty() ? $this->getUnionType() : $real_return_type;
        }
        if ($expand_static && $this instanceof Method) {
            $result = $this->withStaticExpandedToDeclaringClass($result);
        }
        if (!$result->hasRealTypeSet()) {
            // Keep the real types of the signature or of (at)phan-real-return, the same as a plain (at)return would.
            $real_type_set = $this->getUnionType()->getRealTypeSet();
            if ($real_type_set) {
                $result = $result->withRealTypeSet($real_type_set);
            }
        }
        return $result;
    }

    /**
     * Drops every type of $union_type that can't be returned by the real (signature) return type,
     * the same way Method::computeNewTypeForComment() filters a plain phpdoc (at)return.
     * `static` is allowed to satisfy a real return type of the declaring class.
     */
    private function withoutTypesIncompatibleWithRealReturnType(CodeBase $code_base, UnionType $union_type): UnionType
    {
        $real_return_type = $this->getRealReturnType();
        if ($real_return_type->isEmpty() || $union_type->isEmpty()) {
            return $union_type;
        }
        $context = $this instanceof Method ? $this->getDeclaringClassContext() : $this->getContext();
        return self::withoutTypesNotCastableToSignatureType($code_base, $context, $real_return_type, $union_type);
    }

    /**
     * Returns $union_type without the types that can't be cast to $signature_union_type.
     * `static` is resolved in $context first, so that `(at)return static` can override a real type of MyClass
     * (php8 may add a real type of static).
     */
    protected static function withoutTypesNotCastableToSignatureType(CodeBase $code_base, Context $context, UnionType $signature_union_type, UnionType $union_type): UnionType
    {
        $new_type = $union_type;
        foreach ($union_type->getTypeSet() as $type) {
            if ($type->asPHPDocUnionType()->canAnyTypeStrictCastToUnionType($code_base, $signature_union_type)) {
                continue;
            }
            $resolved_type = $type->withStaticResolvedInContext($context);
            if ($resolved_type === $type || !$resolved_type->asPHPDocUnionType()->canAnyTypeStrictCastToUnionType($code_base, $signature_union_type)) {
                $new_type = $new_type->withoutType($type);
            }
        }
        return $new_type;
    }

    /**
     * @param list<Node|int|string|float|UnionType> $args
     * @return ?UnionType the type of the argument passed for $param_name, or null if it can't be determined
     */
    private function computeArgumentTypeForConditionalReturn(CodeBase $code_base, Context $context, array $args, string $param_name): ?UnionType
    {
        $i = $this->getParamIndexForName($param_name);
        if ($i === null) {
            return null;
        }
        $parameter = $this->parameter_list[$i];
        if ($parameter->isVariadic()) {
            return null;
        }
        if (\array_key_exists($i, $args)) {
            $arg = $args[$i];
            if ($arg instanceof UnionType) {
                return $arg;
            }
            if ($arg instanceof Node && ($arg->kind === ast\AST_UNPACK || $arg->kind === ast\AST_NAMED_ARG)) {
                // Argument unpacking (or a named argument that didn't match a parameter) at this position:
                // it's unknown which argument ends up in this parameter.
                return null;
            }
            return UnionTypeVisitor::unionTypeFromNode($code_base, $context, $arg);
        }
        foreach ($args as $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                // No explicit argument for this position, but an unpacked array may fill it.
                return null;
            }
        }
        if ($parameter->hasDefaultValue()) {
            return $parameter->getDefaultValueLiteralType();
        }
        return null;
    }

    /**
     * @param list<Node|int|string|float|UnionType> $args
     * @return ?FullyQualifiedClassConstantName the enum case (`Suit::Hearts`) passed for $param_name (or its default), if it is one.
     * (Only called for a conditional return type with a condition on enum cases or class constants)
     */
    private function computeArgumentEnumCaseForConditionalReturn(CodeBase $code_base, Context $context, array $args, string $param_name): ?FullyQualifiedClassConstantName
    {
        $i = $this->getParamIndexForName($param_name);
        if ($i === null) {
            return null;
        }
        $parameter = $this->parameter_list[$i];
        if (\array_key_exists($i, $args)) {
            $arg = $args[$i];
        } elseif ($parameter->hasDefaultValue() && !$parameter->isVariadic()) {
            foreach ($args as $other_arg) {
                if ($other_arg instanceof Node && $other_arg->kind === ast\AST_UNPACK) {
                    return null;
                }
            }
            $arg = $parameter->getDefaultValue();
            // (The class names of a default are resolved where the function is declared)
            $context = $this->getContext();
        } else {
            return null;
        }
        if (!($arg instanceof Node)) {
            return null;
        }
        return ConditionalReturnType::enumCaseOfNode($code_base, $context, $arg);
    }

    /**
     * Returns true if this function or method has additional analysis logic for invocations (From internal and user defined plugins)
     */
    public function hasFunctionCallAnalyzer(): bool
    {
        return $this->function_call_analyzer_callback !== null;
    }

    /**
     * Perform additional analysis logic for invocations (From internal and user defined plugins)
     *
     * @param CodeBase $code_base
     * @param Context $context
     * @param list<Node|int|string|float> $args
     * @param ?Node $node - the node causing the call. This may be dynamic, e.g. call_user_func_array. This will be required in Phan 3.
     */
    public function analyzeFunctionCall(CodeBase $code_base, Context $context, array $args, ?Node $node = null): void
    {
        // @phan-suppress-next-line PhanTypePossiblyInvalidCallable, PhanTypeMismatchArgument - Callers should check hasFunctionCallAnalyzer
        ($this->function_call_analyzer_callback)($code_base, $context, $this, $args, $node);
    }

    /**
     * Make additional analysis logic of this function/method use $closure
     * If callers need to invoke multiple closures, they should pass in a closure to invoke multiple closures or use addFunctionCallAnalyzer.
     * @suppress PhanUnreferencedPublicMethod
     */
    public function setFunctionCallAnalyzer(Closure $closure): void
    {
        $closure_id = spl_object_id($closure);
        $this->bumpStateVersion();
        $this->function_call_analyzer_callback_set = [
            $closure_id => true
        ];
        $this->function_call_analyzer_callback = $closure;
    }

    /**
     * @return list<int> the spl_object_id() of the plugins (or of the closures added without a plugin) whose function call
     * analyzers this has, in the order they were added (for PHAN_DUMP_METHOD_STATE_DIGEST_EXTENDED=1)
     * @internal
     */
    public function getFunctionCallAnalyzerOwnerIds(): array
    {
        return \array_keys($this->function_call_analyzer_callback_set);
    }

    /**
     * @return bool true if a plugin's return type override closure was set (see setDependentReturnTypeClosure())
     * (for PHAN_DUMP_METHOD_STATE_DIGEST_EXTENDED=1)
     * @internal
     */
    public function hasReturnTypeCallback(): bool
    {
        return $this->return_type_callback !== null;
    }

    /**
     * @return bool true if analyzeReturnTypes() ran for this function or method
     * (for PHAN_DUMP_METHOD_STATE_DIGEST_EXTENDED=1)
     * @internal
     */
    public function didAnalyzeReturnTypes(): bool
    {
        return $this->did_analyze_return_types;
    }

    /**
     * Make additional analysis logic of this function/method use $closure in addition to any other closures.
     * @param ?PluginV3 $plugin @phan-mandatory-param
     */
    public function addFunctionCallAnalyzer(Closure $closure, ?PluginV3 $plugin = null): void
    {
        $closure_id = spl_object_id($plugin ?? $closure);
        if (isset($this->function_call_analyzer_callback_set[$closure_id])) {
            return;
        }
        $this->bumpStateVersion();
        $this->function_call_analyzer_callback_set[$closure_id] = true;
        $old_closure = $this->function_call_analyzer_callback;
        if ($old_closure) {
            $closure = ConfigPluginSet::mergeAnalyzeFunctionCallClosures($old_closure, $closure);
        }
        $this->function_call_analyzer_callback = $closure;
    }

    /**
     * Returns true if this function or method has closures that change the context when a call of it is used as a condition
     * (see addConditionalCallClosure())
     */
    public function hasConditionalCallClosure(): bool
    {
        return $this->conditional_call_closure !== null;
    }

    /**
     * Returns the context after a call of this function or method that is used as a condition, as computed by the closures
     * added with addConditionalCallClosure(), in the order they were added.
     *
     * @param Node $node the call (ast\AST_CALL, ast\AST_METHOD_CALL, ast\AST_NULLSAFE_METHOD_CALL or ast\AST_STATIC_CALL)
     * @param list<Node|int|string|float> $args the arguments of the call, normalized with ArgumentType::normalizeNamedArgs()
     * @param bool $is_negated false if the call is assumed to be truthy, true if it is assumed to be falsey
     */
    public function analyzeConditionalCall(CodeBase $code_base, Context $context, Node $node, array $args, bool $is_negated): Context
    {
        $closure = $this->conditional_call_closure;
        if ($closure === null) {
            return $context;
        }
        // @phan-suppress-next-line PhanTypeMismatchArgument no way to indicate $this always implements FunctionInterface
        return $closure($code_base, $context, $this, $node, $args, $is_negated);
    }

    /**
     * Add a closure that changes the context when a call of this function or method is used as a condition,
     * after the closures that were already added. A closure is not added if a closure of the same plugin
     * (or the same closure, when $plugin is null) was already added.
     *
     * @param Closure(CodeBase,Context,FunctionInterface,Node,list<Node|string|int|float>,bool):Context $closure
     * @param ?PluginV3 $plugin the plugin that created the closure, or null @phan-mandatory-param
     */
    public function addConditionalCallClosure(Closure $closure, ?PluginV3 $plugin = null): void
    {
        $closure_id = spl_object_id($plugin ?? $closure);
        if (isset($this->conditional_call_closure_set[$closure_id])) {
            return;
        }
        $this->bumpStateVersion();
        $this->conditional_call_closure_set[$closure_id] = true;
        $previous_closure = $this->conditional_call_closure;
        if ($previous_closure !== null) {
            /**
             * @param list<Node|int|string|float> $args
             */
            $closure = static function (CodeBase $code_base, Context $context, FunctionInterface $function, Node $node, array $args, bool $is_negated) use ($previous_closure, $closure): Context {
                return $closure($code_base, $previous_closure($code_base, $context, $function, $node, $args, $is_negated), $function, $node, $args, $is_negated);
            };
        }
        $this->conditional_call_closure = $closure;
    }

    /**
     * @return list<int> the spl_object_id() of the plugins (or of the closures added without a plugin) whose closures
     * addConditionalCallClosure() added, in the order they were added (for PHAN_DUMP_METHOD_STATE_DIGEST_EXTENDED=1)
     * @internal
     */
    public function getConditionalCallClosureOwnerIds(): array
    {
        return \array_keys($this->conditional_call_closure_set);
    }

    /**
     * @return ?Comment - Not set for internal functions/methods
     */
    public function getComment(): ?Comment
    {
        return $this->comment;
    }

    public function setComment(Comment $comment): void
    {
        $this->bumpStateVersion();
        $this->comment = $comment;
    }

    /**
     * Returns the annotations that plugins declared (CustomAnnotationCapability) in the doc comment of the declaration.
     * (Inherited copies and the copies imported from traits share the comment of the declaration)
     *
     * @return list<CustomAnnotation>
     * @unused-param $code_base
     */
    public function getCustomAnnotations(CodeBase $code_base): array
    {
        return $this->comment ? $this->comment->getCustomAnnotations() : [];
    }

    public function getOwnThrowsUnionType(): UnionType
    {
        $comment = $this->comment;
        return $comment ? $comment->getThrowsUnionType() : UnionType::empty();
    }

    public function getFullThrowsUnionType(): UnionType
    {
        return $this->getOwnThrowsUnionType();
    }

    /**
     * Initialize the inner scope of this method with variables created from the parameters.
     *
     * Deferred until the parse phase because getting the UnionType of parameter defaults requires having all class constants be known.
     */
    public function ensureScopeInitialized(CodeBase $code_base): void
    {
        if ($this->is_inner_scope_initialized) {
            return;
        }
        $this->is_inner_scope_initialized = true;
        $this->bumpStateVersion();

        // Add $this variable for non-static methods in generic classes
        // This must run for ALL methods, not just those with docblocks
        if ($this instanceof Method && !$this->isStatic()) {
            $this_variable = $this->createThisVariableOfGenericClass($code_base);
            if ($this_variable) {
                $this->getInternalScope()->addVariable($this_variable);
            }
        }

        $comment = $this->comment;
        // $comment can be null for magic methods from `@method`
        if ($comment !== null) {
            if (!($this instanceof FunctionInterface)) {
                throw new AssertionError('Expected any class using FunctionTrait to implement FunctionInterface');
            }
            self::addParamsToScopeOfFunctionOrMethod($this->getContext(), $code_base, $this, $comment);
        }
    }

    /**
     * If this non-static method is declared in a generic class, create the variable `$this` (of type `static<T...>`)
     * to add to its scope. (Part of ensureScopeInitialized())
     */
    private function createThisVariableOfGenericClass(CodeBase $code_base): ?Variable
    {
        $context = $this->getContext();
        if (!$context->isInClassScope()) {
            return null;
        }
        $class_fqsen = $context->getClassFQSEN();
        $class = $code_base->getClassByFQSEN($class_fqsen);
        $template_type_map = $class->getTemplateTypeMap();
        if (!$template_type_map) {
            return null;
        }
        // Create template parameter type list for the class type
        $template_parameter_type_list = [];
        foreach ($template_type_map as $template_type) {
            $template_parameter_type_list[] = $template_type->asPHPDocUnionType();
        }

        // Create static type with template parameters (e.g., static<T>)
        // This preserves late-static binding while maintaining template parameter info
        $static_type = \Phan\Language\Type\StaticType::instanceWithTemplateTypeList(
            false,  // not nullable
            $template_parameter_type_list
        );
        $this_type = $static_type->asRealUnionType();

        // The $this variable to add to the method's scope
        return new Variable(
            $context,
            'this',
            $this_type,
            0  // flags
        );
    }

    /**
     * @return int the number of times that ensureScopeInitialized() added the parameters of a user-defined element of the class
     * that uses this trait to its scope (for PHAN_VERIFY_SKIPPED_CHECKS=1)
     */
    public static function getScopeInitializationCount(): int
    {
        return self::$scope_initialization_count;
    }

    /**
     * Memoize the result of $fn(), saving the result
     * with key $key.
     *
     * @template T
     *
     * @param string $key
     * The key to use for storing the result of the
     * computation.
     *
     * @param Closure():T $fn
     * A function to compute only once for the given
     * $key.
     *
     * @return T
     * The result of the given computation is returned
     */
    abstract protected function memoize(string $key, Closure $fn);

    abstract protected function memoizeFlushAll(): void;

    /** @return UnionType union type this function-like's declared return type (from PHPDoc, signatures, etc.)  */
    abstract public function getUnionType(): UnionType;

    abstract public function setUnionType(UnionType $type): void;

    /**
     * Creates a callback that can restore this element to the state it had before parsing.
     * @internal - Used by daemon mode
     */
    public function createRestoreCallback(): Closure
    {
        $clone_this = clone($this);
        foreach ($clone_this->parameter_list as $i => $parameter) {
            $clone_this->parameter_list[$i] = clone($parameter);
        }
        foreach ($clone_this->real_parameter_list as $i => $parameter) {
            $clone_this->real_parameter_list[$i] = clone($parameter);
        }
        $union_type = $this->getUnionType();

        return function () use ($clone_this, $union_type): void {
            $this->memoizeFlushAll();
            // @phan-suppress-next-line PhanTypeSuspiciousNonTraversableForeach this is intentionally iterating over private properties of the clone.
            foreach ($clone_this as $key => $value) {
                $this->{$key} = $value;
            }
            $this->setUnionType($union_type);
        };
    }

    /**
     * Clone the parameter list, so that modifying the parameters on the first call won't modify the others.
     * TODO: If they're immutable, they can be shared without cloning with less worry.
     * @internal
     */
    public function cloneParameterList(): void
    {
        $this->setParameterList(
            \array_map(
                static function (Parameter $parameter): Parameter {
                    return clone($parameter);
                },
                $this->parameter_list
            )
        );
    }

    /**
     * Returns a FunctionLikeDeclarationType based on phpdoc+real types.
     * The return value is used for type casting rule checking.
     */
    public function asFunctionLikeDeclarationType(): FunctionLikeDeclarationType
    {
        return $this->as_closure_declaration_type ?? $this->fillFunctionLikeDeclarationType();
    }

    private function fillFunctionLikeDeclarationType(): FunctionLikeDeclarationType
    {
        $this->bumpStateVersion();
        return $this->as_closure_declaration_type = $this->createFunctionLikeDeclarationType();
    }

    /**
     * Does this function-like return a reference?
     */
    abstract public function returnsRef(): bool;

    private function createFunctionLikeDeclarationType(): FunctionLikeDeclarationType
    {
        $params = \array_map(static function (Parameter $parameter): ClosureDeclarationParameter {
            return $parameter->asClosureDeclarationParameter();
        }, $this->parameter_list);

        $return_type = $this->getUnionType();
        if ($return_type->isEmpty()) {
            $return_type = MixedType::instance(false)->asPHPDocUnionType();
        }
        return new ClosureDeclarationType(
            $this->getFileRef(),
            $params,
            $return_type,
            $this->returnsRef(),
            false
        );
    }

    /**
     * @return array<mixed,string> in the same format as FunctionSignatureMap.php
     * @throws \InvalidArgumentException if this function has invalid parameters for generating a stub (e.g. param names, types, etc.)
     */
    public function toFunctionSignatureArray(): array
    {
        $return_type = $this->getUnionType();
        $stub = [$return_type->__toString()];
        '@phan-var array<mixed,string> $stub';  // TODO: Should not warn about PhanTypeMismatchDimFetch in isset below
        foreach ($this->parameter_list as $parameter) {
            $name = $parameter->getName();
            if ($name === '' || isset($stub[$name])) {
                throw new \InvalidArgumentException("Invalid name '$name' for {$this->getFQSEN()}");
            }
            if ($parameter->isOptional()) {
                $name .= '=';
            }
            $type_string = $parameter->getUnionType()->__toString();
            if ($parameter->isVariadic()) {
                $name = '...' . $name;
            }
            if ($parameter->isPassByReference()) {
                $name = '&' . $name;
            }
            $stub[$name] = $type_string;
        }
        return $stub;
    }

    /**
     * Precondition: This function is a generator type
     * Converts Generator|T[] to Generator<T>
     * Converts Generator|array<int,stdClass> to Generator<int,stdClass>, etc.
     */
    public function getReturnTypeAsGeneratorTemplateType(): Type
    {
        return $this->rare_state['as_generator_template_type'] ?? $this->fillReturnTypeAsGeneratorTemplateType();
    }

    private function fillReturnTypeAsGeneratorTemplateType(): Type
    {
        $this->bumpStateVersion();
        return $this->rare_state['as_generator_template_type'] = $this->getUnionType()->asGeneratorTemplateType();
    }

    /**
     * @var bool have the return types (both real and PHPDoc) of this method been analyzed and combined yet?
     */
    protected $did_analyze_return_types = false;

    /**
     * Check this method's return types (phpdoc and real) to make sure they're valid,
     * and infer a return type from the combination of the signature and phpdoc return types.
     *
     * @param int $emit_only_checks EmitOnlyChecks::SKIP to only look up the classes of a return type the first time it is seen
     *                              (for elements declared in files excluded from analysis, see EmitOnlyChecks::modeForClassLookup()).
     */
    public function analyzeReturnTypes(CodeBase $code_base, int $emit_only_checks = EmitOnlyChecks::RUN): void
    {
        if ($this->did_analyze_return_types) {
            return;
        }
        $this->did_analyze_return_types = true;
        $this->bumpStateVersion();
        try {
            $this->analyzeReturnTypesInner($code_base, $emit_only_checks);
        } catch (RecursionDepthException) {
        }
    }

    /**
     * Is this internal?
     */
    abstract public function isPHPInternal(): bool;

    /**
     * Returns this function's union type without resolving `static` in the function declaration's context.
     */
    abstract public function getUnionTypeWithUnmodifiedStatic(): UnionType;

    private function analyzeReturnTypesInner(CodeBase $code_base, int $emit_only_checks): void
    {
        if ($this->isPHPInternal()) {
            // nothing to do, no known Node
            return;
        }
        $return_type = $this->getUnionTypeWithUnmodifiedStatic();
        $real_return_type = $this->getRealReturnType();
        $phpdoc_return_type = $this->phpdoc_return_type;
        $context = $this->getContext();
        // TODO: use method->getPHPDocReturnType() and getRealReturnType() to check compatibility, like analyzeParameterTypesDocblockSignaturesMatch

        $lookup = EmitOnlyChecks::modeForClassLookup($emit_only_checks, $this instanceof Method ? 'method return' : 'function return', $return_type);
        if ($lookup === EmitOnlyChecks::RUN) {
            $this->checkReturnTypeClassesExist($code_base, $return_type);
        } elseif ($lookup === EmitOnlyChecks::VERIFY) {
            // @phan-suppress-next-line PhanTypeMismatchArgument TODO: Support inferring this is FunctionInterface
            EmitOnlyChecks::verify($this, 'FunctionTrait::checkReturnTypeClassesExist()', function () use ($code_base, $return_type): void {
                $this->checkReturnTypeClassesExist($code_base, $return_type);
            });
        }
        // This narrows the return type to the phpdoc return type (and emits issues if they're incompatible)
        // `(at)return self::MODE_*`: the class constant is read as `mixed`, which says nothing about the real return type.
        // The other types of the annotation are still checked, and the real return type is the one that is used.
        $has_class_constant_return_type = $this->comment !== null && $this->comment->hasClassConstantReturnType();
        if (Config::getValue('check_docblock_signature_return_type_match') && !$real_return_type->isEmpty() && ($phpdoc_return_type instanceof UnionType) && !$phpdoc_return_type->isEmpty()) {
            $resolved_real_return_type = $real_return_type->withStaticResolvedInContext($context);
            foreach ($phpdoc_return_type->getTypeSet() as $phpdoc_type) {
                if ($has_class_constant_return_type && $phpdoc_type instanceof MixedType) {
                    continue;
                }
                $is_exclusively_narrowed = $phpdoc_type->isExclusivelyNarrowedFormOrEquivalentTo(
                    $resolved_real_return_type,
                    $context,
                    $code_base
                ) || ($phpdoc_type->isNullable() && $resolved_real_return_type->containsNullable() && $phpdoc_type->isExclusivelyNarrowedFormOrEquivalentTo(
                    // `?int` for `int|string|null`, which is `?int|?string`
                    $resolved_real_return_type->asNormalizedTypes(),
                    $context,
                    $code_base
                ));
                // Make sure that the commented type is a narrowed
                // or equivalent form of the syntax-level declared
                // return type.
                if (!$is_exclusively_narrowed) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::TypeMismatchDeclaredReturn,
                        // @phan-suppress-next-line PhanTypeMismatchArgument TODO: Support inferring this is FunctionInterface
                        ParameterTypesAnalyzer::guessCommentReturnLineNumber($this) ?? $context->getLineNumberStart(),
                        $this->getName(),
                        $phpdoc_type->__toString(),
                        $real_return_type->__toString()
                    );
                }
                if ($is_exclusively_narrowed && !$has_class_constant_return_type && Config::getValue('prefer_narrowed_phpdoc_return_type') && !$phpdoc_return_type->isNeverType()) {
                    $normalized_phpdoc_return_type = ParameterTypesAnalyzer::normalizeNarrowedParamType($phpdoc_return_type, $real_return_type);
                    if ($normalized_phpdoc_return_type) {
                        // TODO: How does this currently work when there are multiple types in the union type that are compatible?
                        $real_type_set = $real_return_type->getTypeSet();
                        $new_return_type = $normalized_phpdoc_return_type->withRealTypeSet($real_type_set);
                        if ($real_type_set) {
                            $new_return_type = $new_return_type->asNormalizedTypes();
                        }
                        $this->setUnionType($new_return_type);
                    } else {
                        // This check isn't urgent to fix, and is specific to nullable casting rules,
                        // so use a different issue type.
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::TypeMismatchDeclaredReturnNullable,
                            // @phan-suppress-next-line PhanTypeMismatchArgument TODO: Support inferring this is FunctionInterface
                            ParameterTypesAnalyzer::guessCommentReturnLineNumber($this) ?? $context->getLineNumberStart(),
                            $this->getName(),
                            $phpdoc_type->__toString(),
                            $real_return_type->__toString()
                        );
                    }
                }
            }
        }
        if ($return_type->isEmpty()) {
            if ($this->hasReturn()) {
                if ($this instanceof Method) {
                    $union_type = $this->getUnionTypeOfMagicIfKnown();
                    if ($union_type) {
                        $this->setUnionType($union_type);
                    }
                }
            } else {
                if ($this instanceof Func || ($this instanceof Method && ($this->isPrivate() || $this->isEffectivelyFinal() || $this->isMagicAndVoid() || $this->getClass($code_base)->isFinal()))) {
                    $this->setUnionType(VoidType::instance(false)->asPHPDocUnionType());
                }
            }
        }
        $lookup = EmitOnlyChecks::modeForClassLookup($emit_only_checks, 'real return', $real_return_type);
        if ($lookup === EmitOnlyChecks::RUN) {
            $this->checkRealReturnTypeIsNotTrait($code_base, $real_return_type);
        } elseif ($lookup === EmitOnlyChecks::VERIFY) {
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument TODO: Support inferring this is FunctionInterface
            EmitOnlyChecks::verify($this, 'FunctionTrait::checkRealReturnTypeIsNotTrait()', function () use ($code_base, $real_return_type): void {
                $this->checkRealReturnTypeIsNotTrait($code_base, $real_return_type);
            });
        }
        if ($this->comment) {
            // Add plugins **after** the phpdoc and real comment types were merged.
            // Plugins affecting return types (for template in (at)return)
            $template_type_list = $this->comment->getTemplateTypeList();
            if ($template_type_list) {
                $this->addClosureForDependentTemplateType($code_base, $context, $template_type_list);
            }
        }
    }

    /**
     * Emit issues about the classes in the declared return type of this function-like (before phpdoc narrowing):
     * undeclared classes, template types of static methods, and classes that are defined more than once.
     * (Looking up the classes loads internal classes, see EmitOnlyChecks::modeForClassLookup())
     */
    private function checkReturnTypeClassesExist(CodeBase $code_base, UnionType $return_type): void
    {
        $context = $this->getContext();
        // Look at each type in the function's return union type
        foreach ($return_type->withFlattenedArrayShapeOrLiteralTypeInstances()->getTypeSet() as $outer_type) {
            foreach ($outer_type->getReferencedClasses() as $type) {
                // If its a reference to self, its OK
                // (including in closures declared in a trait, where `self` is left unresolved and refers to the class using the trait)
                if ($type instanceof StaticOrSelfType && ($this instanceof Method || ($this instanceof Func && $this->isClosure() && $context->isInClassScope()))) {
                    continue;
                }

                if ($type instanceof TemplateType) {
                    if ($this instanceof Method) {
                        if ($this->isStatic() && !$this->declaresTemplateTypeInComment($type) && !$this->isStaticMethodOfClassThatIsInherited($code_base)) {
                            Issue::maybeEmit(
                                $code_base,
                                $context,
                                Issue::TemplateTypeStaticMethod,
                                $this->getFileRef()->getLineNumberStart(),
                                (string)$this->getFQSEN()
                            );
                        }
                    }
                    continue;
                }
                // Make sure the class exists
                $type_fqsen = FullyQualifiedClassName::fromType($type);
                if (!$code_base->hasClassWithFQSEN($type_fqsen)) {
                    Issue::maybeEmitWithParameters(
                        $code_base,
                        $this->getContext(),
                        Issue::UndeclaredTypeReturnType,
                        $this->getFileRef()->getLineNumberStart(),
                        [$this->getNameForIssue(), (string)$outer_type],
                        IssueFixSuggester::suggestSimilarClass($code_base, $this->getContext(), $type_fqsen, null, 'Did you mean', IssueFixSuggester::CLASS_SUGGEST_CLASSES_AND_TYPES_AND_VOID)
                    );
                } elseif ($code_base->mayHaveAlternatesOfClass($type_fqsen) && $code_base->hasClassWithFQSEN($type_fqsen->withAlternateId(1))) {
                    UnionType::emitRedefinedClassReferenceWarning(
                        $code_base,
                        $this->getContext(),
                        $type_fqsen
                    );
                }
            }
        }
    }

    /**
     * Emit an issue if the real return type of this function-like is a trait
     */
    private function checkRealReturnTypeIsNotTrait(CodeBase $code_base, UnionType $real_return_type): void
    {
        foreach ($real_return_type->getUniqueFlattenedTypeSet() as $type) {
            if (!$type->isObjectWithKnownFQSEN()) {
                continue;
            }
            $type_fqsen = FullyQualifiedClassName::fromType($type);
            if (!$code_base->hasClassWithFQSEN($type_fqsen)) {
                // We should have already warned
                continue;
            }
            $class = $code_base->getClassByFQSEN($type_fqsen);
            if ($class->isTrait()) {
                Issue::maybeEmit(
                    $code_base,
                    $this->getContext(),
                    Issue::TypeInvalidTraitReturn,
                    $this->getFileRef()->getLineNumberStart(),
                    $this->getNameForIssue(),
                    $type_fqsen->__toString()
                );
            }
        }
    }

    /**
     * Does this function/method declare an (at)template type for this type?
     */
    public function declaresTemplateTypeInComment(TemplateType $template_type): bool
    {
        // Template types are identical if they have the same name. See TemplateType::instanceForId.
        return \in_array($template_type->withIsNullable(false), $this->getOwnTemplateTypeList(), true);
    }

    /**
     * @return list<TemplateType> the template types that this function-like declares itself:
     * with `(at)template` in its doc comment, or in the `(at)method` annotation of a magic method (`(at)method T pick<T>(T $value)`)
     */
    public function getOwnTemplateTypeList(): array
    {
        return $this->comment?->getTemplateTypeList() ?: ($this->rare_state['magic_method_template_type_list'] ?? []);
    }

    private function isTemplateTypeUsed(TemplateType $type): bool
    {
        if ($this->getUnionType()->usesTemplateType($type)) {
            // used in `@return`
            return true;
        }
        if ($this->conditional_return_type?->usesTemplateType($type)) {
            // used in the condition of `@return ($x is T ? ... : ...)` (the branches are part of getUnionType())
            return true;
        }

        if ($this->comment) {
            foreach ($this->comment->getParamAssertionMap() as $assertion) {
                if ($assertion->union_type->usesTemplateType($type)) {
                    // used in `@phan-assert`
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Returns the number of parameters whose (phpdoc or real) type uses $type
     */
    private function countParametersUsingTemplateType(TemplateType $type): int
    {
        $count = 0;
        foreach ($this->parameter_list as $parameter) {
            if ($parameter->getUnionType()->usesTemplateType($type)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param TemplateType[] $template_type_list
     */
    private function addClosureForDependentTemplateType(CodeBase $code_base, Context $context, array $template_type_list): void
    {
        $conflicts_with_plugin = false;
        if ($this->return_type_callback !== null) {
            if ($this->template_type_map_callback !== null || isset(self::$template_return_type_callback_of_plugin_overridden[$this])) {
                // We already added this.
                return;
            }
            // This conflicts with a plugin, whose closure is used. The closure made below is only kept for getDependentReturnTypeWithoutPlugin().
            // (A conditional return type alone doesn't block this: it's composed into the closure below)
            $conflicts_with_plugin = true;
        }
        if (!$template_type_list) {
            // Shouldn't happen
            return;
        }
        $parameter_extractor_map = [];
        $template_type_lookup = [];
        $bounded_template_map = [];
        // The defaults of the template types (`(at)template T of Base = Impl`), and the parameters they are inferred from
        $template_type_default_map = $this->comment?->getTemplateTypeDefaultMap() ?? [];
        $template_type_defaults = [];
        foreach ($template_type_list as $template_type) {
            $name = $template_type->getName();
            $template_type_lookup[$name] = $template_type;
            if ($template_type->hasBound()) {
                $bounded_template_map[$name] = $template_type;
            }
        }
        // The template types that are only used by the default of a template type that is used
        // (`T` for `(at)template T = int`, `(at)template U = T`, `(at)return U`), directly or through other defaults.
        $template_names_used_by_default = [];
        $pending_names = [];
        foreach ($template_type_lookup as $name => $template_type) {
            if ($this->isTemplateTypeUsed($template_type)) {
                $pending_names[] = $name;
            }
        }
        while ($pending_names) {
            $default = $template_type_default_map[\array_pop($pending_names)] ?? null;
            if (!$default) {
                continue;
            }
            foreach ($default->getTypesRecursively() as $type) {
                if (!($type instanceof TemplateType)) {
                    continue;
                }
                $name = $type->getName();
                if (isset($template_type_lookup[$name]) && !isset($template_names_used_by_default[$name])) {
                    $template_names_used_by_default[$name] = true;
                    $pending_names[] = $name;
                }
            }
        }
        foreach ($template_type_lookup as $template_type) {
            if (!$this->isTemplateTypeUsed($template_type) && !isset($template_names_used_by_default[$template_type->getName()])) {
                // A template that is only used in parameters doesn't affect the return type,
                // but the templates that are used in the return type are still substituted.
                // A template used in two or more parameters links the types of those parameters (e.g. `TKey` in
                // `@param iterable<TKey, TValue> $array` and `@param callable(TValue, TKey): bool $callback`).
                // A template type used in an (at)param-out type gives the type of an argument after a call.
                if ($this->countParametersUsingTemplateType($template_type) < 2 && !$this->isTemplateTypeUsedInBoundOfUsedTemplateType($template_type)
                    && !$this->isTemplateTypeUsedInParamOutType($template_type)) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::TemplateTypeNotUsedInFunctionReturn,
                        $context->getLineNumberStart(),
                        $template_type,
                        $this->getNameForIssue()
                    );
                }
                continue;
            }
            $parameter_extractor = $this->getTemplateTypeExtractorClosure($code_base, $template_type);
            $template_type_default = $template_type_default_map[$template_type->getName()] ?? null;
            if ($template_type_default) {
                if (!$parameter_extractor) {
                    // `(at)template T = int` that is not used in the parameters: T is the default.
                    /** @param list<\ast\Node|mixed> $unused_arg_list */
                    $parameter_extractor = static function (array $unused_arg_list, Context $unused_context) use ($template_type_default): UnionType {
                        return $template_type_default;
                    };
                    // (So that a default that refers to another template type (`(at)template U = T`) is resolved below)
                    $template_type_defaults[$template_type->getName()] = [$template_type_default, [], null];
                } else {
                    $template_type_defaults[$template_type->getName()] = [$template_type_default, ...$this->getIndexesOfParametersUsingTemplateType($code_base, $template_type)];
                }
            }
            if (!$parameter_extractor) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TemplateTypeNotDeclaredInFunctionParams,
                    $context->getLineNumberStart(),
                    $template_type,
                    $this->getNameForIssue()
                );
                /** @param list<\ast\Node|mixed> $unused_arg_list */
                $parameter_extractor = static function (array $unused_arg_list, Context $unused_context): UnionType {
                    return MixedType::instance(false)->asPHPDocUnionType();
                };
            }
            $parameter_extractor_map[$template_type->getName()] = $parameter_extractor;
        }
        if (!$parameter_extractor_map) {
            // None of the templates are used in the return type.
            return;
        }

        $bounded_extractors = [];
        if ($bounded_template_map) {
            foreach ($bounded_template_map as $name => $template_type) {
                $extractor = $parameter_extractor_map[$name] ?? null;
                if ($extractor) {
                    $bounded_extractors[$name] = [$template_type, $extractor];
                }
            }
        }

        if ($bounded_extractors) {
            $this->addFunctionCallAnalyzer(
                /**
                 * @param list<Node|int|string|float|UnionType> $args
                 */
                static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args, ?Node $call_node) use ($bounded_extractors): void {
                    $args_types = self::computeArgumentUnionTypes($code_base, $context, $args);
                    foreach ($bounded_extractors as $name => [$template_type, $extractor]) {
                        // Debug placeholder (will be removed)
                        // fwrite(STDERR, "checking template $name\n");
                        $constraint = $template_type->getBoundUnionType();
                        if (!$constraint || $constraint->isEmpty()) {
                            continue;
                        }
                        $resolved = $extractor($args_types, $context);
                        if ($resolved->isEmpty()) {
                            continue;
                        }
                        $constraint = TemplateType::boundForFunction($constraint, $function);
                        if (!TemplateType::unionTypeSatisfiesBound($code_base, $resolved, $constraint, [], TemplateType::getTemplateParameterTypeMapForFunction($function))) {
                            $usage = 'call to ' . $function->getRepresentationForIssue();
                            $lineno = $call_node?->lineno ?? $context->getLineNumberStart();
                            Issue::maybeEmit(
                                $code_base,
                                $context,
                                Issue::TemplateTypeConstraintViolation,
                                $lineno,
                                $name,
                                $function->getRepresentationForIssue(),
                                (string)$constraint,
                                (string)$resolved,
                                $usage
                            );
                        }
                    }
                },
                null
            );
        }

        /**
         * Infer the template types from the arguments passed to the function
         * @param list<Node|mixed> $args
         * @return array<string,UnionType>
         */
        $compute_template_type_map = static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args) use ($parameter_extractor_map, $template_type_defaults): array {
            $args_types = self::computeArgumentUnionTypes($code_base, $context, $args);
            // An unpacked argument (whose type is the type of its elements) may also supply the later parameters,
            // so their default values are not their only possible types.
            // Any unpack may supply them: use the types of the elements of all of them (unknown if one of those is unknown).
            $first_unpack_index = null;
            $unpacked_type = UnionType::empty();
            $has_unknown_unpack = false;
            foreach ($args as $i => $arg) {
                if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                    $first_unpack_index ??= $i;
                    if ($args_types[$i]->isEmpty()) {
                        $has_unknown_unpack = true;
                    }
                    $unpacked_type = $unpacked_type->withUnionType($args_types[$i]);
                }
            }
            if ($first_unpack_index !== null) {
                if ($has_unknown_unpack) {
                    $unpacked_type = UnionType::empty();
                }
                foreach ($function->getParameterList() as $j => $parameter) {
                    if ($j <= $first_unpack_index || isset($args_types[$j])) {
                        continue;
                    }
                    if ($parameter->isVariadic()) {
                        break;
                    }
                    // (If the type of the elements is unknown, so is the type of this parameter)
                    $args_types[$j] = $parameter->hasDefaultValue() && !$unpacked_type->isEmpty() ? $unpacked_type->withUnionType($parameter->getDefaultValueLiteralType()) : $unpacked_type;
                }
            }
            $template_type_map = [];
            foreach ($parameter_extractor_map as $name => $closure) {
                $template_type_map[$name] = $closure($args_types, $context);
            }
            foreach ($template_type_defaults as $name => [$template_type_default, $parameter_indexes, $variadic_index]) {
                // (If the arguments are omitted, this is the default instead of the type inferred from the default values of the parameters)
                if (($template_type_map[$name]->isEmpty() || self::argumentsAreOmitted($args, $parameter_indexes)) &&
                    self::argumentsAllowTemplateTypeDefault($args, $args_types, $parameter_indexes, $variadic_index)) {
                    // A default can refer to the template types declared before it: `(at)template U = T`
                    // and to the template types of the class of a method (`(at)template U = T` on a method of `Base<T>`): those have the types
                    // that the class inheriting the method gives them (`(at)extends Base<int>`), or the types of the object it is called on.
                    if ($template_type_default->hasTemplateTypeRecursive()) {
                        $template_type_default = $template_type_default->withTemplateParameterTypeMapKeepingUnknownMembers($template_type_map);
                        if ($function instanceof Method && $template_type_default->hasTemplateTypeRecursive()) {
                            $specialization_map = $function->getTemplateSpecializationMap();
                            if ($specialization_map) {
                                $template_type_default = $template_type_default->withTemplateParameterTypeMapKeepingUnknownMembers($specialization_map);
                            }
                        }
                    }
                    $template_type_map[$name] = $template_type_default;
                }
            }
            return $template_type_map;
        };
        /**
         * Resolve the template types based on the parameters passed to the function
         * @param list<Node|mixed> $args
         */
        $analyzer = static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $args) use ($compute_template_type_map): UnionType {
            $template_type_map = $compute_template_type_map($code_base, $context, $function, $args);
            // A conditional return type (`(at)return ($x is null ? T : int)`) picks the branch first (with the inferred
            // templates substituted into the condition), then templates are substituted into the result.
            // Pass the raw $args so that argument unpacking is still detected.
            $base_type = $function->resolveConditionalReturnType($code_base, $context, $args, $template_type_map) ?? $function->getUnionType();
            return $base_type->withTemplateParameterTypeMapKeepingUnknownMembers($template_type_map);
        };
        if ($conflicts_with_plugin) {
            self::$template_return_type_callback_of_plugin_overridden ??= new \WeakMap();
            self::$template_return_type_callback_of_plugin_overridden[$this] = $analyzer;
            return;
        }
        $this->setDependentReturnTypeClosure($analyzer);
        $this->template_type_map_callback = $compute_template_type_map;
    }

    /**
     * Returns true if a template type with a default that could not be inferred from the arguments $args
     * for the parameters $parameter_indexes using it is the default: each of those arguments is omitted or has a known type
     * that does not give the template type a type (e.g. a table name for `class-string<TPivot>|string`).
     * An argument with an unknown type could be anything, so the template type stays unknown.
     *
     * @param list<Node|mixed> $args
     * @param array<int,UnionType> $args_types
     * @param list<int> $parameter_indexes
     * @param ?int $variadic_index the index of the variadic parameter using the template type, if any
     */
    private static function argumentsAllowTemplateTypeDefault(array $args, array $args_types, array $parameter_indexes, ?int $variadic_index): bool
    {
        if ($variadic_index !== null) {
            // Every argument for the variadic parameter
            foreach ($args as $i => $_) {
                if ($i > $variadic_index) {
                    $parameter_indexes[] = $i;
                }
            }
        }
        foreach ($parameter_indexes as $i) {
            if (!\array_key_exists($i, $args)) {
                continue;
            }
            $arg = $args[$i];
            if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                return false;
            }
            $arg_type = $args_types[$i] ?? null;
            if (!$arg_type || $arg_type->isEmpty() || $arg_type->hasMixedOrNonEmptyMixedType()) {
                return false;
            }
        }
        if (!$parameter_indexes && $variadic_index === null) {
            // No parameter uses the template type (`(at)template B = A`), so the arguments cannot give it a type.
            return true;
        }
        foreach ($args as $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                // The unpacked argument may supply the parameters
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<Node|mixed> $args
     * @param list<int> $parameter_indexes
     * @return bool true if the arguments for all of the parameters $parameter_indexes are omitted
     */
    private static function argumentsAreOmitted(array $args, array $parameter_indexes): bool
    {
        foreach ($parameter_indexes as $i) {
            if (\array_key_exists($i, $args)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array{0:list<int>,1:?int} the indexes of the parameters whose types a type for $template_type can be inferred from,
     * and the index of the variadic parameter if it is one of them
     */
    private function getIndexesOfParametersUsingTemplateType(CodeBase $code_base, TemplateType $template_type): array
    {
        $indexes = [];
        $variadic_index = null;
        foreach ($this->parameter_list as $i => $parameter) {
            if ($parameter->getNonVariadicUnionType()->getTemplateTypeExtractorClosure($code_base, $template_type)) {
                $indexes[] = $i;
                if ($parameter->isVariadic()) {
                    $variadic_index = $i;
                }
            }
        }
        return [$indexes, $variadic_index];
    }

    /**
     * Checks that the return type and the parameters only use templates in the positions that their declared variance allows.
     * @internal
     */
    public function enforceTemplateVarianceForSignature(CodeBase $code_base, ?Clazz $class = null): void
    {
        $template_map = [];
        if ($class) {
            foreach ($class->getTemplateTypeMap() as $template_type) {
                if ($template_type instanceof TemplateType) {
                    $template_map[$template_type->getName()] = $template_type;
                }
            }
        }
        foreach ($this->getOwnTemplateTypeList() as $template_type) {
            $template_map[$template_type->getName()] = $template_type;
        }
        if (!$template_map) {
            return;
        }

        $is_constructor = false;
        if ($this instanceof Method) {
            if ($this->isPrivate()) {
                // A private method can only be called from the class itself, where the template is the same type.
                return;
            }
            $is_constructor = \strcasecmp($this->getName(), '__construct') === 0;
        }

        $this->enforceVarianceOnReturnType($code_base, $template_map);
        if (!$is_constructor) {
            // The constructor is called before the object has a type that could be cast to another one,
            // so its parameters can use covariant templates: `@param T $value`.
            $this->enforceVarianceOnParameters($code_base, $template_map);
        }
    }

    /**
     * @param array<string,TemplateType> $template_map
     */
    private function enforceVarianceOnReturnType(CodeBase $code_base, array $template_map): void
    {
        $union_type = $this->getUnionType();
        if ($union_type->isEmpty()) {
            return;
        }
        // The caller can write to a value that is returned by reference: `function &values(): array`
        $position = $this->returnsRef() ? TemplateVarianceUtil::POSITION_INVARIANT : TemplateVarianceUtil::POSITION_COVARIANT;
        $violations = TemplateVarianceUtil::collectVarianceViolations($code_base, $union_type, $template_map, $position);
        $context = $this->getContext();
        $line = $context->getLineNumberStart();
        foreach ($violations as $violation) {
            $template_type = $violation['template'];
            $this->emitTemplateVarianceIssue(
                $code_base,
                $context,
                $line,
                $template_type,
                $violation['context'] !== null ? $violation['context'] . ' of return type' : 'return type',
                $template_type->isContravariant() ? 'contravariant' : 'covariant'
            );
        }
    }

    /**
     * @param array<string,TemplateType> $template_map
     */
    private function enforceVarianceOnParameters(CodeBase $code_base, array $template_map): void
    {
        $function_context = $this->getContext();
        $comment_parameter_map = $this->comment ? $this->comment->getParameterMap() : [];
        foreach ($this->parameter_list as $parameter) {
            $comment_parameter = $comment_parameter_map[$parameter->getName()] ?? null;
            $union_type = $parameter->getUnionType();
            if ($comment_parameter) {
                $comment_union_type = $comment_parameter->getUnionType();
                if (!$comment_union_type->isEmpty()) {
                    $union_type = $union_type->withUnionType($comment_union_type);
                }
            }
            if ($union_type->isEmpty()) {
                continue;
            }
            $violations = TemplateVarianceUtil::collectVarianceViolations($code_base, $union_type, $template_map, self::getVariancePositionOfParameter($parameter, $comment_parameter));
            if (!$violations) {
                continue;
            }
            $line = $parameter->getFileRef()->getLineNumberStart();
            if ($comment_parameter && $comment_parameter->getLineno() > 0) {
                $line = $comment_parameter->getLineno();
            }
            $position = 'parameter $' . $parameter->getName();
            foreach ($violations as $violation) {
                $template_type = $violation['template'];
                $this->emitTemplateVarianceIssue(
                    $code_base,
                    $function_context,
                    $line,
                    $template_type,
                    $violation['context'] !== null ? $violation['context'] . ' of ' . $position : $position,
                    $template_type->isContravariant() ? 'contravariant' : 'covariant'
                );
            }
        }
    }

    /**
     * @return int the position of a parameter for template variance: one of the TemplateVarianceUtil::POSITION_* constants
     */
    private static function getVariancePositionOfParameter(Parameter $parameter, ?CommentParameter $comment_parameter): int
    {
        if (!$parameter->isPassByReference()) {
            return TemplateVarianceUtil::POSITION_CONTRAVARIANT;
        }
        // A reference is read and written by the method, unless it is annotated otherwise.
        // (The annotations are read from the comment: they are copied to the parameter when the scope of the method is created, which may be later)
        if ($parameter->getReferenceType() === Parameter::REFERENCE_WRITE_ONLY || ($comment_parameter && $comment_parameter->isOutputReference())) {
            // `@phan-output-reference`: the method only produces the value
            return TemplateVarianceUtil::POSITION_COVARIANT;
        }
        if ($parameter->getReferenceType() === Parameter::REFERENCE_IGNORED || ($comment_parameter && $comment_parameter->isIgnoredReference())) {
            return TemplateVarianceUtil::POSITION_CONTRAVARIANT;
        }
        return TemplateVarianceUtil::POSITION_INVARIANT;
    }

    private function emitTemplateVarianceIssue(
        CodeBase $code_base,
        Context $context,
        int $lineno,
        TemplateType $template_type,
        string $position,
        string $variance_label
    ): void {
        Issue::maybeEmit(
            $code_base,
            $context->withLineNumberStart($lineno),
            Issue::TemplateTypeVarianceViolation,
            $lineno,
            $template_type->getName(),
            $variance_label,
            $position,
            $this->getRepresentationForIssue()
        );
    }

    /**
     * @param list<Node|int|string|float|UnionType> $args
     * @return list<UnionType>
     */
    private static function computeArgumentUnionTypes(CodeBase $code_base, Context $context, array $args): array
    {
        return \array_map(
            /**
             * @param mixed $node
             */
            static function (mixed $node) use ($code_base, $context): UnionType {
                if ($node instanceof UnionType) {
                    return $node;
                }
                return UnionTypeVisitor::unionTypeFromNode($code_base, $context, $node);
            },
            $args
        );
    }

    /**
     * @param TemplateType $template_type the template type that this function is looking for references to in parameters
     *
     * @return ?Closure(list<Node|string|int|float|UnionType>, Context):UnionType
     */
    public function getTemplateTypeExtractorClosure(CodeBase $code_base, TemplateType $template_type, ?int $skip_index = null): ?Closure
    {
        $closure = $this->getTemplateTypeExtractorClosureFromParameters($code_base, $template_type, $skip_index);
        if (!$closure && $this->getOwnTemplateTypeList()) {
            $closure = $this->getTemplateTypeExtractorClosureFromBounds($code_base, $template_type, $skip_index);
        }
        return $closure;
    }

    /**
     * Returns a closure extracting $template_type from the arguments of the parameters whose types use $template_type
     * @return ?Closure(list<Node|string|int|float|UnionType>, Context):UnionType
     */
    private function getTemplateTypeExtractorClosureFromParameters(CodeBase $code_base, TemplateType $template_type, ?int $skip_index): ?Closure
    {
        $closure = null;
        foreach ($this->parameter_list as $i => $parameter) {
            if ($i === $skip_index) {
                continue;
            }
            $closure_for_type = $parameter->getNonVariadicUnionType()->getTemplateTypeExtractorClosure(
                $code_base,
                $template_type,
                $this->phpdoc_parameter_type_map[$parameter->getName()] ?? null
            );
            if (!$closure_for_type) {
                continue;
            }
            $closure = TemplateType::combineParameterClosures(
                $closure,
                /**
                 * @param list<Node|UnionType|mixed> $arguments
                 */
                static function (array $arguments, Context $context) use ($code_base, $i, $closure_for_type, $parameter): UnionType {
                    if ($parameter->isVariadic()) {
                        $args = array_slice($arguments, $i);
                        if (!$args) {
                            return NeverType::instance(false)->asRealUnionType();
                        }
                        $union_type = UnionType::empty();
                        foreach ($args as $arg_value) {
                            if ($arg_value instanceof UnionType) {
                                // This helper method has two callers - one passes in an array of union types, another passes in the raw nodes.
                                $arg_type = $arg_value;
                            } else {
                                $arg_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $arg_value);
                            }
                            $union_type = $union_type->withUnionType($closure_for_type($arg_type, $context));
                        }
                        return $union_type;
                    }

                    $arg_value = $arguments[$i] ?? ($parameter->hasDefaultValue() ? $parameter->getDefaultValueLiteralType() : null);
                    if ($arg_value !== null) {
                        if ($arg_value instanceof UnionType) {
                            // This helper method has two callers - one passes in an array of union types, another passes in the raw nodes.
                            $arg_type = $arg_value;
                        } else {
                            $arg_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $arg_value);
                        }
                        return $closure_for_type($arg_type, $context);
                    }
                    return UnionType::empty();
                }
            );
        }
        return $closure;
    }

    /**
     * Returns a closure extracting $template_type from the arguments through the bound of another template type
     * that is used in the parameters (`T` for `(at)template TList of array<T>|null` and `(at)param TList $list`:
     * the type of `T` is extracted from the type that `TList` was inferred to be)
     *
     * @param array<string,true> $seen the names of the template types that are being extracted (to avoid infinite recursion)
     * @return ?Closure(list<Node|string|int|float|UnionType>, Context):UnionType
     */
    private function getTemplateTypeExtractorClosureFromBounds(CodeBase $code_base, TemplateType $template_type, ?int $skip_index, array $seen = []): ?Closure
    {
        $seen[$template_type->getName()] = true;
        $closure = null;
        foreach ($this->getOwnTemplateTypeList() as $other_template_type) {
            if (isset($seen[$other_template_type->getName()])) {
                continue;
            }
            $bound = $other_template_type->getBoundUnionType();
            if (!$bound || !$bound->usesTemplateType($template_type->withIsNullable(false))) {
                continue;
            }
            $bound_extractor = $bound->getTemplateTypeExtractorClosure($code_base, $template_type);
            if (!$bound_extractor) {
                continue;
            }
            $other_extractor = $this->getTemplateTypeExtractorClosureFromParameters($code_base, $other_template_type, $skip_index)
                ?? $this->getTemplateTypeExtractorClosureFromBounds($code_base, $other_template_type, $skip_index, $seen);
            if (!$other_extractor) {
                continue;
            }
            $closure = TemplateType::combineParameterClosures(
                $closure,
                /**
                 * @param list<Node|UnionType|mixed> $arguments
                 */
                static function (array $arguments, Context $context) use ($other_extractor, $bound_extractor): UnionType {
                    $other_type = $other_extractor($arguments, $context);
                    if ($other_type->isEmpty()) {
                        return $other_type;
                    }
                    return $bound_extractor($other_type, $context);
                }
            );
        }
        return $closure;
    }

    /**
     * Whether $template_type is used in the bound of a template type of this function that is used in the return type
     * (`TList` for `(at)template TList of array<T>|null` and `(at)return Generator<T>`: the type of `T` is inferred from `TList`)
     */
    private function isTemplateTypeUsedInBoundOfUsedTemplateType(TemplateType $template_type): bool
    {
        $bound = $template_type->getBoundUnionType();
        if (!$bound) {
            return false;
        }
        // (A magic method has no comment of its own)
        foreach ($this->getOwnTemplateTypeList() as $other_template_type) {
            if ($other_template_type !== $template_type->withIsNullable(false) && $bound->usesTemplateType($other_template_type) && $this->isTemplateTypeUsed($other_template_type)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the index of the parameter with name $name.
     */
    public function getParamIndexForName(string $name): ?int
    {
        foreach ($this->parameter_list as $i => $param) {
            if ($param->getName() === $name) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Adds a plugin that will ensure postconditions in the comments take effect.
     * This adds closures the same way getAnalyzeFunctionCallClosures in a plugin would.
     *
     * @param array<string, Assertion> $param_assertion_map
     * @param ?Closure(CodeBase, Context, FunctionInterface, list<Node|string|float|int>):void $closure the previous closures to combine param assertions with
     * @return ?Closure(CodeBase, Context, FunctionInterface, list<Node|string|float|int>):void
     * @internal
     */
    private function getPluginForParamAssertionMap(CodeBase $code_base, array $param_assertion_map, ?Closure $closure): ?Closure
    {
        foreach ($param_assertion_map as $param_name => $assertion) {
            $i = $this->getParamIndexForName($param_name);
            if ($i === null) {
                Issue::maybeEmit(
                    $code_base,
                    $this->getContext(),
                    Issue::CommentParamAssertionWithoutRealParam,
                    $this->getContext()->getLineNumberStart(),
                    $param_name,
                    $this->getNameForIssue()
                );
                continue;
            }
            $new_closure = $this->createClosureForAssertion($code_base, $assertion, $i);
            if ($new_closure) {
                $closure = ConfigPluginSet::mergeAnalyzeFunctionCallClosures($new_closure, $closure);
            }
        }
        return $closure;
    }

    /**
     * @param int $i the index of the parameter which $assertion acts upon.
     * @return ?Closure(CodeBase, Context, FunctionInterface, array, ?Node):void a closure to update the scope with the side effect of the condition
     * @internal
     */
    public function createClosureForAssertion(CodeBase $code_base, Assertion $assertion, int $i): ?Closure
    {
        $union_type = $assertion->union_type;
        if ($union_type->hasTemplateTypeRecursive()) {
            $union_type_extractor = $this->makeAssertionUnionTypeExtractor($code_base, $union_type, $i);
            if (!$union_type_extractor) {
                return null;
            }
        } else {
            /**
             * @param list<Node|mixed> $unused_args
             */
            $union_type_extractor = static function (CodeBase $unused_code_base, Context $unused_context, array $unused_args) use ($union_type): UnionType {
                return $union_type;
            };
        }
        return self::createClosureForUnionTypeExtractorAndAssertionType($union_type_extractor, $assertion->assertion_type, $i);
    }

    /**
     * @internal
     * @param Closure(CodeBase, Context, array):UnionType $union_type_extractor
     * @return ?Closure(CodeBase, Context, FunctionInterface, array, ?Node):void a closure to update the scope with the side effect of the condition given the new type from $union_type_extractor
     */
    public static function createClosureForUnionTypeExtractorAndAssertionType(Closure $union_type_extractor, int $assertion_type, int $i): ?Closure
    {
        switch ($assertion_type) {
            case Assertion::IS_OF_TYPE:
            case Assertion::IS_NARROWED_TO_TYPE:
                $is_narrowed = $assertion_type === Assertion::IS_NARROWED_TO_TYPE;
                /**
                 * @param list<Node|mixed> $args
                 */
                return static function (CodeBase $code_base, Context $context, FunctionInterface $unused_function, array $args, ?Node $unused_node) use ($i, $union_type_extractor, $is_narrowed): void {
                    $arg = $args[$i] ?? null;
                    if (!($arg instanceof Node)) {
                        return;
                    }
                    $union_type = $union_type_extractor($code_base, $context, $args);
                    $new_context = $is_narrowed
                        ? ConditionVisitor::updateToHaveNarrowedType($code_base, $context, $arg, $union_type)
                        : ConditionVisitor::updateToHaveType($code_base, $context, $arg, $union_type);
                    // NOTE: This is hackish. This modifies the passed in context's scope.
                    $context->setScope($new_context->getScope());
                };
            case Assertion::IS_NOT_OF_TYPE:
                /**
                 * @param list<Node|mixed> $args
                 */
                return static function (CodeBase $code_base, Context $context, FunctionInterface $unused_function, array $args, ?Node $unused_node) use ($i, $union_type_extractor): void {
                    $arg = $args[$i] ?? null;
                    if (!($arg instanceof Node)) {
                        return;
                    }
                    $union_type = $union_type_extractor($code_base, $context, $args);
                    $new_context = ConditionVisitor::updateToNotHaveType($code_base, $context, $arg, $union_type);
                    // NOTE: This is hackish. This modifies the passed in context's scope.
                    $context->setScope($new_context->getScope());
                };
            case Assertion::IS_TRUE:
                /**
                 * @param list<Node|mixed> $args
                 */
                return static function (CodeBase $code_base, Context $context, FunctionInterface $unused_function, array $args, ?Node $unused_node) use ($i): void {
                    $arg = $args[$i] ?? null;
                    if (!($arg instanceof Node)) {
                        return;
                    }
                    $new_context = (new ConditionVisitor($code_base, $context))->__invoke($arg);
                    // NOTE: This is hackish. This modifies the passed in context's scope.
                    $context->setScope($new_context->getScope());
                };
            case Assertion::IS_FALSE:
                /**
                 * @param list<Node|mixed> $args
                 */
                return static function (CodeBase $code_base, Context $context, FunctionInterface $unused_function, array $args, ?Node $unused_node) use ($i): void {
                    $arg = $args[$i] ?? null;
                    if (!($arg instanceof Node)) {
                        return;
                    }
                    $new_context = (new NegatedConditionVisitor($code_base, $context))->__invoke($arg);
                    // NOTE: This is hackish. This modifies the passed in context's scope.
                    $context->setScope($new_context->getScope());
                };
        }
        // TODO: Support and test combining these closures
        return null;
    }

    /**
     * Creates a closure that can extract real types from template types used in (at)phan-assert.
     *
     * @return ?Closure(CodeBase, Context, array):UnionType
     */
    private function makeAssertionUnionTypeExtractor(CodeBase $code_base, UnionType $type, int $asserted_param_index): ?Closure
    {
        if (!$this->comment) {
            return null;
        }
        $parameter_extractor_map = [];
        foreach ($this->comment->getTemplateTypeList() as $template_type) {
            if (!$type->usesTemplateType($template_type)) {
                continue;
            }
            $param_closure = $this->getTemplateTypeExtractorClosure($code_base, $template_type, $asserted_param_index);
            if (!$param_closure) {
                // TODO: Warn
                return null;
            }
            $parameter_extractor_map[$template_type->getName()] = $param_closure;
        }
        if (!$parameter_extractor_map) {
            return null;
        }
        /**
         * @param list<Node|mixed> $args
         */
        return static function (CodeBase $unused_code_base, Context $context, array $args) use ($type, $parameter_extractor_map): UnionType {
            $template_type_map = [];
            foreach ($parameter_extractor_map as $template_type_name => $closure) {
                $template_type_map[$template_type_name] = $closure($args, $context);
            }
            return $type->withTemplateParameterTypeMap($template_type_map);
        };
    }

    /**
     * Create any plugins that exist due to doc comment annotations.
     * Must be called after adding this FunctionInterface to the $code_base, so that issues can be emitted if needed.
     * @return ?Closure(CodeBase, Context, FunctionInterface, list<Node|string|int|float>):UnionType
     * @internal
     */
    public function getCommentParamAssertionClosure(CodeBase $code_base): ?Closure
    {
        if (!\is_object($this->comment)) {
            return null;
        }
        $last_mandatory_phpdoc_param_offset = $this->last_mandatory_phpdoc_param_offset;
        $closure = null;
        if (is_int($last_mandatory_phpdoc_param_offset)) {
            $param = $this->parameter_list[$last_mandatory_phpdoc_param_offset] ?? null;

            if ($param) {
                /**
                 * @param list<Node|int|string|float> $array
                 */
                $closure = static function (CodeBase $code_base, Context $context, FunctionInterface $function, array $array) use ($param, $last_mandatory_phpdoc_param_offset): void {
                    if (count($array) > $last_mandatory_phpdoc_param_offset) {
                        return;
                    }
                    $last_arg = end($array);
                    if ($last_arg instanceof Node && $last_arg->kind === ast\AST_UNPACK) {
                        return;
                    }
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::ParamTooFewInPHPDoc,
                        $context->getLineNumberStart(),
                        count($array),
                        $function->getRepresentationForIssue(true),
                        $last_mandatory_phpdoc_param_offset + 1,
                        $param->getName(),
                        $function->getContext()->getFile(),
                        $function->getContext()->getLineNumberStart()
                    );
                };
            }
        }
        $param_assertion_map = $this->comment->getParamAssertionMap();
        if ($param_assertion_map) {
            return $this->getPluginForParamAssertionMap($code_base, $param_assertion_map, $closure);
        }
        return $closure;
    }

    /**
     * Returns stub text for the phpdoc parameters that can be used in markdown
     */
    public function getParameterStubText(): string
    {
        return \implode(', ', \array_map(function (Parameter $parameter): string {
            return $parameter->toStubString($this->isPHPInternal());
        }, $this->parameter_list));
    }

    /**
     * Returns stub text for the real parameters that can be used in `tool/make_stubs`
     */
    public function getRealParameterStubText(): string
    {
        return \implode(', ', \array_map(function (Parameter $parameter): string {
            return $parameter->toStubString($this->isPHPInternal());
        }, $this->getRealParameterList()));
    }

    /**
     * Mark this function or method as read-only
     */
    public function setIsPure(): void
    {
        $this->setPhanFlags($this->getPhanFlags() | Flags::IS_SIDE_EFFECT_FREE);
    }

    /**
     * Check if this function or method is marked as pure (having no visible side effects)
     */
    public function isPure(): bool
    {
        return $this->getPhanFlagsHasState(Flags::IS_SIDE_EFFECT_FREE);
    }

    /**
     * Mark this function or method as having a tentative return type
     */
    public function setHasTentativeReturnType(): void
    {
        $this->setPhanFlags($this->getPhanFlags() | Flags::HAS_TENTATIVE_RETURN_TYPE);
    }

    /**
     * Check if this function has a tentative return type
     */
    public function hasTentativeReturnType(): bool
    {
        return $this->getPhanFlagsHasState(Flags::HAS_TENTATIVE_RETURN_TYPE);
    }

    /**
     * @return array<mixed, UnionType> very conservatively maps variable names to union types they can have.
     * Entries are omitted if there are possible assignments that aren't known.
     *
     * This is useful as a fallback for determining missing types when analyzing the first iterations of loops.
     *
     * Other approaches, such as analyzing loops multiple times, are possible, but not implemented.
     */
    public function getVariableTypeFallbackMap(CodeBase $code_base): array
    {
        return $this->memoize(__METHOD__, /** @return array<mixed, UnionType> */ function () use ($code_base): array {
            // @phan-suppress-next-line PhanTypeMismatchArgument no way to indicate $this always implements FunctionInterface
            return FallbackMethodTypesVisitor::inferTypes($code_base, $this);
        });
    }

    /**
     * Gets the original union type of this function/method.
     *
     * This is populated the first time it is called.
     *
     * NOTE: Phan also infers union types from the overridden methods.
     * This doesn't attempt to account for that.
     */
    public function getOriginalReturnType(): UnionType
    {
        return $this->original_return_type ?? $this->fillOriginalReturnType();
    }

    private function fillOriginalReturnType(): UnionType
    {
        $this->bumpStateVersion();
        return $this->original_return_type = $this->getUnionType();
    }

    /**
     * Sets the original union type of this function/method to the current union type.
     *
     * This is populated the first time it is called.
     */
    public function setOriginalReturnType(): void
    {
        $this->bumpStateVersion();
        $this->original_return_type = $this->getUnionType();
    }

    public function recordHasMandatoryPHPDocParamAtOffset(int $parameter_offset): void
    {
        if (isset($this->last_mandatory_phpdoc_param_offset) && $parameter_offset <= $this->last_mandatory_phpdoc_param_offset) {
            return;
        }
        $this->bumpStateVersion();
        $this->last_mandatory_phpdoc_param_offset = $parameter_offset;
    }

    /**
     * Returns whether this function is marked with no-named-arguments
     */
    public function hasNoNamedArguments(): bool
    {
        return $this->getPhanFlagsHasState(Flags::NO_NAMED_ARGUMENTS);
    }

    /**
     * Marks this function as having (at)no-named-arguments
     */
    public function setHasNoNamedArguments(): void
    {
        $this->setPhanFlags($this->getPhanFlags() | Flags::NO_NAMED_ARGUMENTS);
        foreach ($this->parameter_list as $parameter) {
            $parameter->setHasNoNamedArguments();
        }
    }
}
