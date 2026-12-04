<?php

declare(strict_types=1);

namespace Phan\Analysis;

use AssertionError;
use ast;
use ast\Node;
use Closure;
use Exception;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\AST\PartialApplication;
use Phan\AST\UnionTypeVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\CodeBaseException;
use Phan\Exception\IssueException;
use Phan\Exception\RecursionDepthException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\Func;
use Phan\Language\Element\FunctionInterface;
use Phan\Language\Element\Method;
use Phan\Language\Element\Parameter;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedMethodName;
use Phan\Language\Type;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ListType;
use Phan\Language\Type\NonEmptyListType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\CallableArrayType;
use Phan\Language\Type\CallableObjectType;
use Phan\Language\Type\CallableStringType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\ClosureType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\GenericArrayType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NonEmptyArrayInterface;
use Phan\Language\Type\NullType;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;
use Phan\PluginV3\StopParamAnalysisException;
use Phan\Suggestion;

use function count;
use function is_null;
use function is_string;

/**
 * This visitor analyzes arguments of calls to methods, functions, and closures
 * and emits issues for incorrect argument types.
 *
 * @phan-file-suppress PhanPartialTypeMismatchArgument
 * @phan-file-suppress PhanPluginDescriptionlessCommentOnPublicMethod
 */
final class ArgumentType
{

    /**
     * @param FunctionInterface $method
     * The function/method we're analyzing arguments for
     *
     * @param Node $node
     * The node holding the method call we're looking at
     *
     * @param Context $context
     * The context in which we see the call
     *
     * @param CodeBase $code_base
     * The global code base
     */
    public static function analyze(
        FunctionInterface $method,
        Node $node,
        Context $context,
        CodeBase $code_base
    ): void {
        self::analyzeArguments($method, $node, $context, $code_base, false, false);
    }

    /**
     * Analyze the arguments of partial function application (php 8.6+), such as `f(1, ?)` or `f(1, ...)`:
     * the arguments that are bound to values are checked against the parameters of $method, and so is the number of arguments.
     * The placeholders are checked when the closure is called.
     *
     * @param FunctionInterface $method
     * The function/method that is partially applied
     *
     * @param Node $node
     * The node of the call, with an argument list of kind ast\AST_CALLABLE_CONVERT for which PartialApplication::isPartialApplication() is true
     */
    public static function analyzePartialApplication(
        FunctionInterface $method,
        Node $node,
        Context $context,
        CodeBase $code_base
    ): void {
        $args = PartialApplication::getArgs($node->children['args']);
        $parameter_list = $method->getParameterList();
        $last_parameter = \end($parameter_list);
        foreach (PartialApplication::getInvalidNamedPlaceholders($method, $node->children['args']) as $invalid_placeholder) {
            if (!$last_parameter || !$last_parameter->isVariadic()) {
                // Without a variadic parameter, this is reported as an undeclared named argument.
                break;
            }
            // A named argument with a value would be an element of the variadic parameter, but a placeholder cannot be.
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::InvalidNode,
                $invalid_placeholder->lineno,
                'Cannot use named placeholder for unknown or variadic parameter $' . $invalid_placeholder->children['name']
            );
            unset($args[\array_search($invalid_placeholder, $args, true)]);
        }
        $has_variadic_placeholder = false;
        foreach ($args as $i => $arg) {
            if (PartialApplication::isVariadicPlaceholder($arg)) {
                // `...` stands for the parameters that are left: it is not an argument.
                unset($args[$i]);
                $has_variadic_placeholder = true;
            }
        }
        // Analyze this like a call where the type of each `?` is unknown.
        $call_node = clone $node;
        $call_node->children['args'] = new Node(ast\AST_ARG_LIST, 0, \array_values($args), $node->children['args']->lineno);
        self::analyzeArguments($method, $call_node, $context, $code_base, true, $has_variadic_placeholder);
    }

    /**
     * @param bool $is_partial_application
     * Whether this is partial function application: the arguments may contain placeholders (`?`),
     * and the function is not called, so the checks of plugins for calls of this function are skipped.
     *
     * @param bool $allow_too_few_arguments
     * Whether the remaining parameters are left for later (partial application with `...`)
     */
    private static function analyzeArguments(
        FunctionInterface $method,
        Node $node,
        Context $context,
        CodeBase $code_base,
        bool $is_partial_application,
        bool $allow_too_few_arguments
    ): void {
        if ($node->kind === ast\AST_STATIC_CALL && $method instanceof Method) {
            if ($method->isAbstract() && $method->isStatic()) {
                self::checkAbstractStaticMethodCall($method, $node, $context, $code_base);
            }
        }
        self::checkIsDeprecatedOrInternal($code_base, $context, $method);
        if (!$is_partial_application && $method->hasFunctionCallAnalyzer()) {
            try {
                $method->analyzeFunctionCall($code_base, $context->withLineNumberStart($node->lineno), self::normalizeNamedArgs($node->children['args']->children ?? [], $method), $node);
            } catch (StopParamAnalysisException) {
                return;
            }
        }

        // Emit an issue if this is an externally accessed internal method
        $arglist = $node->children['args'];
        $arglist_children = $arglist->children ?? [];
        $is_unpack = self::isUnpack($arglist_children);
        $has_unpack = $is_unpack;
        $argcount = count($arglist_children);
        if ($is_unpack) {
            // If we don't know the exact argument count, treat this like an unpacking
            [$argcount, $is_unpack] = self::getArgCount($code_base, $context, $arglist_children);
        }

        // If the called function/method is from a union type containing mixed or non-empty-mixed,
        // suppress parameter validation since mixed permits any value and parameters
        $suppress_param_validation = self::shouldSuppressParamValidationForNode($code_base, $context, $node);

        // Make sure we have enough arguments
        if (!$suppress_param_validation && !$allow_too_few_arguments && $argcount < $method->getNumberOfRequiredParameters()) {
            $alternate_found = false;
            foreach ($method->alternateGenerator($code_base) as $alternate_method) {
                $alternate_found = $alternate_found || (
                    $argcount >=
                    $alternate_method->getNumberOfRequiredParameters()
                );
            }

            if (!$alternate_found) {
                if ($has_unpack && self::shouldSuppressParamTooFewUnpack($code_base, $context)) {
                    // Defer emitting ParamTooFewUnpack until the callable is re-analyzed with concrete argument types.
                } elseif ($method->isPHPInternal()) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        $is_unpack ? Issue::ParamTooFewInternalUnpack : Issue::ParamTooFewInternal,
                        $node->lineno,
                        $argcount,
                        $method->getRepresentationForIssue(true),
                        $method->getNumberOfRequiredParameters()
                    );
                } else {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        $is_unpack ? Issue::ParamTooFewUnpack : Issue::ParamTooFew,
                        $node->lineno ?? 0,
                        $argcount,
                        $method->getRepresentationForIssue(true),
                        $method->getNumberOfRequiredParameters(),
                        $method->getFileRef()->getFile(),
                        $method->getFileRef()->getLineNumberStart()
                    );
                }
            }
        }

        // Make sure we don't have too many arguments
        // (An unpacking of unknown length may supply more arguments, except when named arguments follow it:
        // `f(...$list, name: $x)` is checked with the number of elements that $list is known to have.)
        $argcount_for_check = ($is_unpack && !self::hasNamedArgument($arglist_children) ? $argcount + 1 : $argcount);
        if (!$suppress_param_validation && $argcount_for_check > $method->getNumberOfParameters() && !self::isVarargs($code_base, $method)) {
            $alternate_found = false;
            foreach ($method->alternateGenerator($code_base) as $alternate_method) {
                if ($argcount_for_check <= $alternate_method->getNumberOfParameters()) {
                    $alternate_found = true;
                    break;
                }
            }

            if (!$alternate_found) {
                self::emitParamTooMany($code_base, $context, $method, $node, $argcount, $is_unpack);
            }
        }

        // Check the parameter types
        // NOTE: Attributes have an optional arg list, which is the same as 0 args.
        // Because there are 0 args, no argument types need to be checked.
        if ($arglist instanceof Node) {
            $old_allow_missing_named_arguments = self::$allow_missing_named_arguments;
            self::$allow_missing_named_arguments = $allow_too_few_arguments;
            try {
                self::analyzeParameterList(
                    $code_base,
                    $method,
                    $arglist,
                    $context
                );
            } finally {
                self::$allow_missing_named_arguments = $old_allow_missing_named_arguments;
            }
        }
    }

    /**
     * @var bool whether the argument list being analyzed is of partial function application with `...`,
     * where the parameters without an argument are left for the call of the closure.
     */
    private static $allow_missing_named_arguments = false;

    /**
     * @param FunctionInterface $method
     * The function/method we're analyzing arguments for
     *
     * @param Node $node
     * The node of kind AST_STATIC_CALL holding the method call we're looking at
     *
     * @param Context $context
     * The context in which we see the call
     *
     * @param CodeBase $code_base
     * The global code base
     */
    private static function checkAbstractStaticMethodCall(
        FunctionInterface $method,
        Node $node,
        Context $context,
        CodeBase $code_base
    ): void {
        $class_node = $node->children['class'];
        $issue_type = Issue::AbstractStaticMethodCall;
        if ($class_node->kind === ast\AST_NAME) {
            if ($context->isInMethodScope()) {
                $caller = $context->getFunctionLikeInScope($code_base);
                $name = $class_node->children['name'];
                if (\is_string($name)) {
                    switch (\strtolower($name)) {
                        case 'static':
                            if (!$caller->isStatic()) {
                                return;
                            }
                            $issue_type = Issue::AbstractStaticMethodCallInStatic;
                            // fallthrough
                        case 'self':
                            // Note: an abstract class can use a trait, so self::abstractMethod() can still be abstract within instance methods.
                            if ($caller instanceof Method) {
                                $class = $caller->getClass($code_base);
                                if ($class->isTrait()) {
                                    // In a trait, `self` and `static` are the class that uses the trait, which implements the method
                                    // (also a method of the class or interface of the trait's (at)require-extends or (at)require-implements).
                                    // The abstract method is only reached when the method of the trait is called on the trait itself,
                                    // which is deprecated since PHP 8.1 and reported where it is done (PhanCompatibleAccessMethodOnTraitDefinition).
                                    // (PhanAbstractStaticMethodCallInTrait was reported here.)
                                    return;
                                }
                            }
                            break;
                    }
                }
            }
        } else {
            try {
                $class_type = UnionTypeVisitor::unionTypeFromNode(
                    $code_base,
                    $context,
                    $class_node
                );
            } catch (Exception) {
                return;
            }
            if ($class_type->isEmpty() || $class_type->hasPossiblyObjectTypes()) {
                return;
            }
            // `$class::method()` calls the abstract method when $class is the name of the class that declares it
            // (`$class = GiftBackend::class;`). A `class-string<GiftBackend>` is the name of some class that is a GiftBackend,
            // which is a class that implements the method, unless the code names the abstract class or interface itself.
            // (And the class that is named has to be one in which the method is abstract: not `$flag ? Concrete::class : $class`)
            $names_class_with_abstract_method = false;
            foreach ($class_type->getTypeSet() as $type) {
                if ($type instanceof LiteralStringType && self::isAbstractStaticMethodOfClassName($code_base, $type->getValue(), $method->getName())) {
                    $names_class_with_abstract_method = true;
                    break;
                }
            }
            if (!$names_class_with_abstract_method) {
                return;
            }
        }
        Issue::maybeEmit(
            $code_base,
            $context,
            $issue_type,
            $node->lineno,
            $method->getRepresentationForIssue(),
            ASTReverter::toShortString($node)
        );
    }

    /**
     * @return bool whether $class_name is the name of a class in which the static method $method_name is abstract
     * (declared there, or inherited and not implemented)
     */
    private static function isAbstractStaticMethodOfClassName(CodeBase $code_base, string $class_name, string $method_name): bool
    {
        try {
            $class_fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class_name);
        } catch (Exception) {
            return false;
        }
        if (!$code_base->hasClassWithFQSEN($class_fqsen)) {
            return false;
        }
        $class = $code_base->getClassByFQSEN($class_fqsen);
        if (!$class->hasMethodWithName($code_base, $method_name, true)) {
            return false;
        }
        $method = $class->getMethodByName($code_base, $method_name);
        return $method->isAbstract() && $method->isStatic();
    }

    /**
     * @param array<mixed,mixed> $arguments
     */
    private static function hasNamedArgument(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Node && $argument->kind === ast\AST_NAMED_ARG) {
                return true;
            }
        }
        return false;
    }

    private static function emitParamTooMany(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        Node $node,
        int $argcount,
        bool $is_unpack
    ): void {
        $max = $method->getNumberOfParameters();
        $caused_by_variadic = $is_unpack && $argcount <= $max;
        if ($method->isPHPInternal()) {
            Issue::maybeEmit(
                $code_base,
                $context,
                $caused_by_variadic ? Issue::ParamTooManyUnpackInternal : Issue::ParamTooManyInternal,
                $node->lineno ?? 0,
                $caused_by_variadic ? $max : $argcount,
                $method->getRepresentationForIssue(true),
                $max
            );
        } else {
            Issue::maybeEmit(
                $code_base,
                $context,
                $caused_by_variadic ? Issue::ParamTooManyUnpack : Issue::ParamTooMany,
                $node->lineno ?? 0,
                $caused_by_variadic ? $max : $argcount,
                $method->getRepresentationForIssue(true),
                $max,
                $method->getFileRef()->getFile(),
                $method->getFileRef()->getLineNumberStart()
            );
        }
    }

    private static function checkIsDeprecatedOrInternal(CodeBase $code_base, Context $context, FunctionInterface $method): void
    {
        // Special common cases where we want slightly
        // better multi-signature error messages
        if ($method->isPHPInternal()) {
            // Emit an error if this internal method is marked as deprecated
            if ($method->isDeprecated()) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::DeprecatedFunctionInternal,
                    $context->getLineNumberStart(),
                    $method->getRepresentationForIssue(),
                    $method->getDeprecationReason()
                );
            }
        } else {
            // Emit an error if this user-defined method is marked as deprecated
            if ($method->isDeprecated()) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::DeprecatedFunction,
                    $context->getLineNumberStart(),
                    $method->getRepresentationForIssue(),
                    $method->getFileRef()->getFile(),
                    $method->getFileRef()->getLineNumberStart(),
                    $method->getDeprecationReason()
                );
            }
        }

        // Emit an issue if this is an externally accessed internal method
        if ($method->isNSInternal($code_base)
            && !$method->isNSInternalAccessFromContext(
                $code_base,
                $context
            )
        ) {
            if ($method instanceof Method && $method->isNSInternalMember()) {
                // Name the method that is (at)internal (e.g. of the parent class or the trait), not the inherited copy.
                // (If only the class that it is accessed through is (at)internal, name the method of that class.)
                $defining_fqsen = $method->getRealDefiningFQSEN();
                $method_representation = $defining_fqsen . '()';
                $method_namespace = $defining_fqsen->getFullyQualifiedClassName()->getNamespace();
            } else {
                $method_representation = $method->getRepresentationForIssue();
                $method_namespace = $method->getElementNamespace();
            }
            Issue::maybeEmit(
                $code_base,
                $context,
                Issue::AccessMethodInternal,
                $context->getLineNumberStart(),
                $method_representation,
                $method_namespace !== '' ? $method_namespace : '\\',
                $method->getFileRef()->getFile(),
                $method->getFileRef()->getLineNumberStart(),
                ($context->getNamespace()) ?: '\\'
            );
        }
    }

    private static function isVarargs(CodeBase $code_base, FunctionInterface $method): bool
    {
        foreach ($method->alternateGenerator($code_base) as $alternate_method) {
            foreach ($alternate_method->getParameterList() as $parameter) {
                if ($parameter->isVariadic()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Figure out if any of the arguments are a call to unpack()
     * @param array<mixed,Node|int|string|float> $children
     */
    private static function isUnpack(array $children): bool
    {
        foreach ($children as $child) {
            if ($child instanceof Node) {
                if ($child->kind === ast\AST_UNPACK) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Get the argument count and whether there is any uncertainty in the argument count,
     * for a call with one or more unpacking calls.
     *
     * @param array<mixed,Node|int|string|float> $children
     * @return array{0: int, 1: bool}
     */
    private static function getArgCount(CodeBase $code_base, Context $context, array $children): array
    {
        $total = count($children);
        $has_unknown = false;
        foreach ($children as $child) {
            if ($child instanceof Node && $child->kind === ast\AST_UNPACK) {
                [$min_size, $child_has_unknown] = self::estimateMinArraySize($code_base, $context, $child->children['expr']);
                $total += $min_size - 1;
                $has_unknown = $has_unknown || $child_has_unknown;
            }
        }
        return [$total, $has_unknown];
    }

    private static function shouldSuppressParamTooFewUnpack(CodeBase $code_base, Context $context): bool
    {
        if (!$context->isInFunctionLikeScope()) {
            return false;
        }
        $function_like = $context->getFunctionLikeInScope($code_base);
        $node = $function_like->getNode();
        if (!$node instanceof Node) {
            return false;
        }
        // Suppress because we intentionally set this dynamic analyzer flag in a plugin.
        return !empty($node->__phan_skip_param_too_few_unpack);
    }

    /**
     * Determine the following:
     * 1. The minimum possible number of arguments from unpacking this array.
     * 2. Whether the exact number of arguments is unknown.
     *
     * @return array{0:int, 1:bool} [$min_size, $has_unknown]
     */
    private static function estimateMinArraySize(CodeBase $code_base, Context $context, Node|float|int|string $expr): array
    {
        if (!$expr instanceof Node) {
            return [0, false];
        }
        $lowest_count = null;
        $union_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr);
        $has_unknown = false;
        foreach ($union_type->getTypeSet() as $type) {
            if (!$type instanceof ArrayType) {
                return [0, true];
            }

            if ($type instanceof ArrayShapeType) {
                $count = 0;
                foreach ($type->getFieldTypes() as $field) {
                    if ($field->isPossiblyUndefined()) {
                        $has_unknown = true;
                    } else {
                        $count++;
                    }
                }
            } else {
                if ($type->isPossiblyFalsey()) {
                    return [0, true];
                }
                $count = 1;
                $has_unknown = true;
            }
            if (is_null($lowest_count) || $count < $lowest_count) {
                if ($count <= 0 && $has_unknown) {
                    return [0, true];
                }
                $lowest_count = $count;
            }
        }
        if (is_null($lowest_count)) {
            return [0, true];
        }
        return [$lowest_count, $has_unknown];
    }

    /**
     * @param FunctionInterface $method
     * The function/method we're analyzing arguments for
     *
     * @param list<Node|string|int|float> $arg_nodes $node
     * The node holding the arguments of the call we're looking at
     *
     * @param Context $context
     * The context in which we see the call
     *
     * @param CodeBase $code_base
     * The global code base
     *
     * @param Closure $get_argument_type (Node|string|int $node, int $i) -> UnionType
     * Fetches the types of individual arguments.
     *
     * @param ?Closure(UnionType):UnionType $type_transformer Optional transformer to apply to types
     *        when analyzing ternary branches. For array_map, this should extract element types.
     */
    public static function analyzeForCallback(
        FunctionInterface $method,
        array $arg_nodes,
        Context $context,
        CodeBase $code_base,
        Closure $get_argument_type,
        ?Closure $type_transformer = null
    ): void {
        // Special common cases where we want slightly
        // better multi-signature error messages
        self::checkIsDeprecatedOrInternal($code_base, $context, $method);
        // TODO: analyzeInternalArgumentType

        $argcount = \count($arg_nodes);

        // Make sure we have enough arguments
        if ($argcount < $method->getNumberOfRequiredParameters() && !self::isUnpack($arg_nodes)) {
            $alternate_found = false;
            foreach ($method->alternateGenerator($code_base) as $alternate_method) {
                if ($argcount >= $alternate_method->getNumberOfRequiredParameters()) {
                    $alternate_found = true;
                    break;
                }
            }

            if (!$alternate_found) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::ParamTooFewCallable,
                    $context->getLineNumberStart(),
                    $argcount,
                    $method->getRepresentationForIssue(true),
                    $method->getNumberOfRequiredParameters(),
                    $method->getFileRef()->getFile(),
                    $method->getFileRef()->getLineNumberStart()
                );
            }
        }

        // Make sure we don't have too many arguments
        if ($argcount > $method->getNumberOfParameters() && !self::isVarargs($code_base, $method)) {
            $alternate_found = false;
            foreach ($method->alternateGenerator($code_base) as $alternate_method) {
                if ($argcount <= $alternate_method->getNumberOfParameters()) {
                    $alternate_found = true;
                    break;
                }
            }

            if (!$alternate_found) {
                $max = $method->getNumberOfParameters();
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::ParamTooManyCallable,
                    $context->getLineNumberStart(),
                    $argcount,
                    $method->getRepresentationForIssue(),
                    $max,
                    $method->getFileRef()->getFile(),
                    $method->getFileRef()->getLineNumberStart()
                );
            }
        }

        // Check the parameter types
        self::analyzeParameterListForCallback(
            $code_base,
            $method,
            $arg_nodes,
            $context,
            $get_argument_type,
            $type_transformer
        );
    }

    /**
     * @param CodeBase $code_base
     * The global code base
     *
     * @param FunctionInterface $method
     * The method we're analyzing arguments for
     *
     * @param list<Node|string|int|float> $arg_nodes $node
     * The node holding the arguments of the call we're looking at
     *
     * @param Context $context
     * The context in which we see the call
     *
     * @param Closure $get_argument_type (Node|string|int $node, int $i) -> UnionType
     * @param ?Closure(UnionType):UnionType $type_transformer Optional transformer to apply to types
     *        when analyzing ternary branches.
     */
    private static function analyzeParameterListForCallback(
        CodeBase $code_base,
        FunctionInterface $method,
        array $arg_nodes,
        Context $context,
        Closure $get_argument_type,
        ?Closure $type_transformer = null
    ): void {
        // There's nothing reasonable we can do here
        if ($method instanceof Method) {
            if ($method->isMagicCall() || $method->isMagicCallStatic()) {
                return;
            }
        }
        $positions_used = null;
        $possibly_supplied = null;

        foreach ($arg_nodes as $original_i => $argument) {
            if (!\is_int($original_i)) {
                throw new AssertionError("Expected argument index to be an integer");
            }
            $i = $original_i;
            if ($argument instanceof Node && $argument->kind === ast\AST_NAMED_ARG) {
                ['name' => $argument_name, 'expr' => $argument_expression] = $argument->children;
                if ($argument_expression === null) {
                    throw new AssertionError("Expected argument to have an expression");
                }
                $found = false;
                // TODO: Could optimize for long lists by precomputing a map, probably not worth it
                foreach (self::getParameterListForNamedArguments($method) as $j => $parameter) {
                    if ($parameter->getName() === $argument_name) {
                        if ($parameter->isVariadic()) {
                            self::emitSuspiciousNamedArgumentForVariadic($code_base, $context, $method, $argument);
                        }
                        $found = true;
                        $i = $j;
                        break;
                    }
                }
                if (!isset($parameter)) {
                    self::emitUndeclaredNamedArgument($code_base, $context, $method, $argument);
                    continue;
                }

                if (!$found) {
                    if (!$parameter->isVariadic()) {
                        self::emitUndeclaredNamedArgument($code_base, $context, $method, $argument);
                    } elseif ($method->isPHPInternal()) {
                        self::emitSuspiciousNamedArgumentVariadicInternal($code_base, $context, $method, $argument);
                    }
                    continue;
                }
                if (!\is_array($positions_used)) {
                    [$positions_used, $possibly_supplied] = self::positionsUsedByArguments($code_base, $context, $method, \array_slice($arg_nodes, 0, $original_i));
                }
            } else {
                // Get the parameter associated with this argument
                $parameter = $method->getParameterForCaller($i);
                $argument_expression = $argument;
            }
            if (\is_array($positions_used)) {
                $reused_argument = $positions_used[$i] ?? null;
                if ($reused_argument !== null && $parameter && !$parameter->isVariadic()) {
                    if ($method->isPHPInternal()) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::DuplicateNamedArgumentInternal,
                            $argument->lineno ?? $context->getLineNumberStart(),
                            ASTReverter::toShortString($argument),
                            ASTReverter::toShortString($reused_argument),
                            $method->getRepresentationForIssue(true)
                        );
                    } else {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::DuplicateNamedArgument,
                            $argument->lineno ?? $context->getLineNumberStart(),
                            ASTReverter::toShortString($argument),
                            ASTReverter::toShortString($reused_argument),
                            $method->getRepresentationForIssue(true),
                            $method->getContext()->getFile(),
                            $method->getContext()->getLineNumberStart()
                        );
                    }
                } else {
                    $positions_used[$i] = $argument;
                }
            }

            // This issue should be caught elsewhere
            if (!$parameter) {
                continue;
            }

            // TODO: Warnings about call-by-reference are different for array_map, etc.

            // Get the type of the argument. We'll check it against
            // the parameter in a moment
            try {
                $argument_type = $get_argument_type($argument, $i);
            } catch (IssueException $e) {
                Issue::maybeEmitInstance($code_base, $context, $e->getIssueInstance());
                continue;
            }
            $lineno = $argument->lineno ?? $context->getLineNumberStart();
            self::analyzeParameter(
                $code_base,
                $context,
                $method,
                $argument_type,
                $lineno,
                $i,
                $argument,
                new ast\Node(ast\AST_ARG_LIST, 0, $arg_nodes, $lineno),
                $type_transformer
            );
            if ($parameter->isPassByReference()) {
                if ($argument instanceof Node) {
                    // @phan-suppress-next-line PhanUndeclaredProperty this is added for analyzers
                    $argument->is_reference = true;
                }
            }
        }
        if (\is_array($positions_used)) {
            self::checkAllNamedArgumentsPassed($code_base, $context, $context->getLineNumberStart(), $method, $positions_used, $possibly_supplied);
        }
    }

    /**
     * For the checks of duplicate and missing named arguments, returns what the arguments before the first named argument supply:
     *
     * 0. The parameter positions that they definitely supply (to the argument that supplies each). An unpacked argument (`...$args`)
     *    definitely supplies the positions of the elements that it is known to have (the elements of a literal array or the required
     *    fields of an array shape after the positions before it, the first element of a non-empty list), and the parameters named by its
     *    known string keys (PHP 8.1+). After an unpacking whose number of elements is not known exactly, the positions are not known.
     * 1. What they may supply in addition: [the first position from which every position may be supplied (or null),
     *    whether any parameter may be supplied by name, the names that may be supplied].
     *
     * `f(...$list, a: 'x')` is not a duplicate when `$list` may be empty, and `f(...$list, b: 'y')` does not miss `$a`.
     *
     * @param array<int,mixed> $arguments
     * @return array{0:array<int,mixed>,1:array{0:?int,1:bool,2:array<string,true>}}
     */
    private static function positionsUsedByArguments(CodeBase $code_base, Context $context, FunctionInterface $method, array $arguments): array
    {
        $definite = [];
        $offset = 0;  // the number of positional values supplied so far, if $offset_is_exact
        $offset_is_exact = true;
        $possible_from = null;
        $any_name = false;
        $possible_names = [];
        $definite_names = [];
        foreach ($arguments as $argument) {
            if (!($argument instanceof Node) || $argument->kind !== ast\AST_UNPACK) {
                if ($offset_is_exact) {
                    $definite[$offset] = $argument;
                }
                $offset++;
                continue;
            }
            [$positional_min, $positional_is_exact, $names, $names_are_exact] = self::describeUnpackedArgument($code_base, $context, $argument->children['expr']);
            if ($offset_is_exact) {
                for ($j = 0; $j < $positional_min; $j++) {
                    $definite[$offset + $j] = $argument;
                }
            }
            if (!$positional_is_exact) {
                $possible_from ??= $offset + $positional_min;
                $offset_is_exact = false;
            }
            $offset += $positional_min;
            foreach ($names as $name => $is_definite) {
                if ($is_definite) {
                    $definite_names[$name] = $argument;
                }
                $possible_names[$name] = true;
            }
            if (!$names_are_exact) {
                $any_name = true;
            }
        }
        if ($definite_names) {
            foreach (self::getParameterListForNamedArguments($method) as $i => $parameter) {
                $argument = $definite_names[$parameter->getName()] ?? null;
                if ($argument !== null && !$parameter->isVariadic()) {
                    $definite[$i] ??= $argument;
                }
            }
        }
        return [$definite, [$possible_from, $any_name, $possible_names]];
    }

    /**
     * Describes the arguments that unpacking $expr supplies:
     * [the number of leading positional values that it definitely has, whether it has exactly that many,
     *  the string keys that it may have (true if it definitely has them), whether it has no other string keys]
     *
     * @param Node|string|int|float|null $expr
     * @return array{0:int,1:bool,2:array<string,bool>,3:bool}
     */
    private static function describeUnpackedArgument(CodeBase $code_base, Context $context, Node|string|int|float|null $expr): array
    {
        if (!$expr instanceof Node) {
            return [0, false, [], false];
        }
        if ($expr->kind === ast\AST_ARRAY) {
            $count = 0;
            $names = [];
            foreach ($expr->children as $element) {
                if (!$element instanceof Node || $element->kind !== ast\AST_ARRAY_ELEM || ($element->flags & ast\flags\ARRAY_ELEM_REF)) {
                    // e.g. `...$other` in the array: anything else may follow
                    return [$count, false, $names, false];
                }
                $key = $element->children['key'];
                if ($key === null) {
                    if ($names) {
                        // A positional value after a named one is an error: don't guess
                        return [$count, false, $names, false];
                    }
                    $count++;
                } elseif (\is_string($key) && (string)(int)$key !== $key) {
                    $names[$key] = true;
                } else {
                    // An integer key, or a string that PHP converts to an integer key (`'0' => $x`)
                    return [$count, false, $names, false];
                }
            }
            return [$count, true, $names, true];
        }
        try {
            $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr, false);
        } catch (\Exception) {
            return [0, false, [], false];
        }
        $type_set = $type->getTypeSet();
        if (!$type_set) {
            return [0, false, [], false];
        }
        $min = null;
        $is_exact = true;
        $names_are_exact = true;
        $names = null;
        foreach ($type_set as $type_part) {
            if ($type_part instanceof ArrayShapeType) {
                $count = 0;
                $field_types = $type_part->getFieldTypes();
                while (isset($field_types[$count]) && !$field_types[$count]->isPossiblyUndefined()) {
                    $count++;
                }
                $part_names = [];
                foreach ($field_types as $key => $field_type) {
                    if (\is_string($key)) {
                        $part_names[$key] = !$field_type->isPossiblyUndefined();
                    } elseif ($key < 0 || $key >= $count) {
                        // An optional, negative or non-consecutive integer key
                        $is_exact = false;
                    }
                }
            } else {
                $count = $type_part instanceof NonEmptyListType ? 1 : 0;
                $is_exact = false;
                // No string key is definite in this part of the union type (`array{a:string}|list<string>`)
                $part_names = [];
                if (!$type_part instanceof ListType) {
                    // e.g. array<string,mixed> or array: any parameter may be supplied by name
                    $names_are_exact = false;
                }
            }
            if ($names === null) {
                $names = $part_names;
            } else {
                // Definite only if definite in every part of the union type
                foreach ($part_names as $key => $is_definite) {
                    $names[$key] = isset($names[$key]) ? ($names[$key] && $is_definite) : false;
                }
                foreach ($names as $key => $_) {
                    if (!isset($part_names[$key])) {
                        $names[$key] = false;
                    }
                }
            }
            if ($min !== null && $min !== $count) {
                $is_exact = false;
            }
            $min = $min === null ? $count : \min($min, $count);
        }
        return [$min ?? 0, $is_exact, $names, $names_are_exact];
    }

    /**
     * These node types are guaranteed to be usable as references
     * @internal
     */
    public const REFERENCE_NODE_KINDS = [
        ast\AST_VAR,
        ast\AST_DIM,
        ast\AST_PROP,
        ast\AST_STATIC_PROP,
    ];

    /**
     * @param CodeBase $code_base
     * The global code base
     *
     * @param FunctionInterface $method
     * The method we're analyzing arguments for
     *
     * @param Node $node
     * The node holding the arguments of the function/method call we're looking at
     *
     * @param Context $context
     * The context in which we see the call
     */
    private static function analyzeParameterList(
        CodeBase $code_base,
        FunctionInterface $method,
        Node $node,
        Context $context
    ): void {
        // There's nothing reasonable we can do here
        if ($method instanceof Method) {
            if ($method->isMagicCall() || $method->isMagicCallStatic()) {
                return;
            }
        }
        $positions_used = null;
        $possibly_supplied = null;

        foreach ($node->children as $original_i => $argument) {
            if (!\is_int($original_i)) {
                throw new AssertionError("Expected argument index to be an integer");
            }
            $i = $original_i;
            if ($argument instanceof Node && $argument->kind === ast\AST_NAMED_ARG) {
                if ($method->hasNoNamedArguments()) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::NoNamedArgument,
                        $argument->lineno ?? $node->lineno,
                        ASTReverter::toShortString($argument),
                        $method->getRepresentationForIssue(true),
                        '@no-named-arguments',
                        $method->getContext()->getFile(),
                        $method->getContext()->getLineNumberStart()
                    );
                }
                ['name' => $argument_name, 'expr' => $argument_expression] = $argument->children;
                if ($argument_expression === null) {
                    throw new AssertionError("Expected argument to have an expression");
                }
                $found = false;
                // TODO: Could optimize for long lists by precomputing a map, probably not worth it
                foreach (self::getParameterListForNamedArguments($method) as $j => $parameter) {
                    if ($parameter->getName() === $argument_name) {
                        if ($parameter->isVariadic()) {
                            self::emitSuspiciousNamedArgumentForVariadic($code_base, $context, $method, $argument);
                        }
                        $found = true;
                        $i = $j;
                        break;
                    }
                }

                if (!isset($parameter)) {
                    self::emitUndeclaredNamedArgument($code_base, $context, $method, $argument);
                    continue;
                }
                if (!$found) {
                    if (!$parameter->isVariadic()) {
                        self::emitUndeclaredNamedArgument($code_base, $context, $method, $argument);
                    } elseif ($method->isPHPInternal()) {
                        self::emitSuspiciousNamedArgumentVariadicInternal($code_base, $context, $method, $argument);
                    }
                    continue;
                }
                if (!\is_array($positions_used)) {
                    [$positions_used, $possibly_supplied] = self::positionsUsedByArguments($code_base, $context, $method, \array_slice($node->children, 0, $original_i));
                }
            } else {
                // Get the parameter associated with this argument
                $parameter = $method->getParameterForCaller($i);
                $argument_expression = $argument;
            }
            if (\is_array($positions_used)) {
                $reused_argument = $positions_used[$i] ?? null;
                if ($reused_argument !== null && $parameter && !$parameter->isVariadic()) {
                    if ($method->isPHPInternal()) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::DuplicateNamedArgumentInternal,
                            $argument->lineno ?? $node->lineno,
                            ASTReverter::toShortString($argument),
                            ASTReverter::toShortString($reused_argument),
                            $method->getRepresentationForIssue(true)
                        );
                    } else {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::DuplicateNamedArgument,
                            $argument->lineno ?? $node->lineno,
                            ASTReverter::toShortString($argument),
                            ASTReverter::toShortString($reused_argument),
                            $method->getRepresentationForIssue(true),
                            $method->getContext()->getFile(),
                            $method->getContext()->getLineNumberStart()
                        );
                    }
                } else {
                    $positions_used[$i] = $argument;
                }
            }


            // This issue should be caught elsewhere
            if (!$parameter) {
                $argument_type = UnionTypeVisitor::unionTypeFromNode(
                    $code_base,
                    $context,
                    $argument_expression,
                    true
                );
                if ($argument_type->isVoidType()) {
                    self::warnVoidTypeArgument($code_base, $context, $argument_expression, $node);
                }
                continue;
            }

            if (PartialApplication::isPlaceholder($argument_expression)) {
                // `?` in partial function application: the argument is checked when the closure is called.
                continue;
            }

            $argument_kind = $argument->kind ?? 0;

            // If this is a pass-by-reference parameter, make sure
            // we're passing an allowable argument
            if ($parameter->isPassByReference()) {
                if ((!$argument_expression instanceof Node) || !\in_array($argument_kind, self::REFERENCE_NODE_KINDS, true)) {
                    $is_possible_reference = self::isPreferRefParameter($method, $parameter) ||
                        self::isExpressionReturningReference($code_base, $context, $argument_expression);

                    if (!$is_possible_reference) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::TypeNonVarPassByRef,
                            $argument->lineno ?? $node->lineno ?? 0,
                            ($i + 1),
                            $method->getRepresentationForIssue(true)
                        );
                    }
                } else {
                    $variable_name = (new ContextNode(
                        $code_base,
                        $context,
                        $argument_expression
                    ))->getVariableName();

                    if (Type::isSelfTypeString($variable_name)
                        && !$context->isInClassScope()
                        && ($argument_kind === ast\AST_STATIC_PROP || $argument_kind === ast\AST_PROP)
                    ) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::ContextNotObject,
                            $argument->lineno ?? $node->lineno,
                            "$variable_name"
                        );
                    }
                }
            }

            // Get the type of the argument. We'll check it against
            // the parameter in a moment
            $argument_type = UnionTypeVisitor::unionTypeFromNode(
                $code_base,
                $context,
                $argument_expression,
                true
            );
            if ($argument_type->isVoidType()) {
                self::warnVoidTypeArgument($code_base, $context, $argument_expression, $node);
            }
            self::analyzeParameter($code_base, $context, $method, $argument_type, $argument->lineno ?? $node->lineno, $i, $argument_expression, $node);
            if ($parameter->isPassByReference()) {
                if ($argument_expression instanceof Node) {
                    // @phan-suppress-next-line PhanUndeclaredProperty this is added for analyzers
                    $argument_expression->is_reference = true;
                }
            }
            if ($argument_kind === ast\AST_UNPACK && $argument_expression instanceof Node) {
                self::analyzeUnpackedParametersForVariadic($code_base, $context, $method, $i + 1, $node, $argument_expression, $argument_type);
            }
        }
        if (\is_array($positions_used)) {
            self::checkAllNamedArgumentsPassed($code_base, $context, $node->lineno, $method, $positions_used, $possibly_supplied);
        }
    }

    private static function emitSuspiciousNamedArgumentForVariadic(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        Node $argument
    ): void {
        $argument_name = $argument->children['name'];
        Issue::maybeEmit(
            $code_base,
            $context,
            Issue::SuspiciousNamedArgumentForVariadic,
            $argument->lineno,
            $argument_name,
            $method->getRepresentationForIssue(true),
            $argument_name
        );
    }

    /**
     * Returns the parameters to match the names of named arguments against: the real parameters,
     * or for an internal function that the running PHP does not have (so Reflection gives no parameters),
     * the parameters of Phan's signature map (e.g. `imagewebp()` without WebP support in GD).
     *
     * @return list<Parameter>
     */
    public static function getParameterListForNamedArguments(FunctionInterface $method): array
    {
        $parameter_list = $method->getRealParameterList();
        if (!$parameter_list && $method->isPHPInternal()) {
            return $method->getParameterList();
        }
        return $parameter_list;
    }

    private static function emitUndeclaredNamedArgument(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        Node $argument
    ): void {
        $parameter_suggestions = [];
        foreach (self::getParameterListForNamedArguments($method) as $parameter) {
            if (!$parameter->isVariadic()) {
                $name = $parameter->getName();
                $parameter_suggestions[$name] = $name;
            }
        }
        $argument_name = $argument->children['name'];
        $suggested_arguments = IssueFixSuggester::getSuggestionsForStringSet($argument_name, $parameter_suggestions);
        $suggestion = $suggested_arguments ? Suggestion::fromString('Did you mean ' . \implode(' ', $suggested_arguments)) : null;

        if ($method->isPHPInternal()) {
            Issue::maybeEmitWithParameters(
                $code_base,
                $context,
                Issue::UndeclaredNamedArgumentInternal,
                $argument->lineno,
                [ASTReverter::toShortString($argument), $method->getRepresentationForIssue(true)],
                $suggestion
            );
        } else {
            Issue::maybeEmitWithParameters(
                $code_base,
                $context,
                Issue::UndeclaredNamedArgument,
                $argument->lineno,
                [
                    ASTReverter::toShortString($argument),
                    $method->getRepresentationForIssue(true),
                    $method->getContext()->getFile(),
                    $method->getContext()->getLineNumberStart(),
                ],
                $suggestion
            );
        }
    }

    /**
     * Warn about using named arguments with internal functions,
     * ignoring known exceptions such as call_user_func, ReflectionMethod->invoke, etc.
     * @param FunctionInterface $method an internal function
     * @param Node $argument a node of kind ast\AST_NAMED_ARG
     */
    private static function emitSuspiciousNamedArgumentVariadicInternal(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        Node $argument
    ): void {
        $fqsen = $method instanceof Method ? $method->getRealDefiningFQSEN() : $method->getFQSEN();
        if (!\in_array($fqsen->__toString(), [
            '\call_user_func',
            '\ReflectionMethod::invoke',
            '\ReflectionMethod::newInstance',
            '\ReflectionFunction::invoke',
            '\ReflectionFunction::newInstance',
            '\ReflectionFunctionAbstract::invoke',
            '\ReflectionFunctionAbstract::newInstance',
            '\Closure::call',
            '\Closure::__invoke',
        ], true)) {
            Issue::maybeEmitWithParameters(
                $code_base,
                $context,
                Issue::SuspiciousNamedArgumentVariadicInternal,
                $argument->lineno,
                [
                    ASTReverter::toShortString($argument),
                    $method->getRepresentationForIssue(true),
                ]
            );
        }
    }

    /**
     * @param array<int,mixed> $positions_used
     * @param ?array{0:?int,1:bool,2:array<string,true>} $possibly_supplied what unpacked arguments may supply (see positionsUsedByArguments())
     */
    private static function checkAllNamedArgumentsPassed(
        CodeBase $code_base,
        Context $context,
        int $lineno,
        FunctionInterface $method,
        array $positions_used,
        ?array $possibly_supplied = null
    ): void {
        if (self::$allow_missing_named_arguments) {
            return;
        }
        [$possible_from, $any_name, $possible_names] = $possibly_supplied ?? [null, false, []];
        if ($any_name) {
            // An unpacked array with unknown string keys may supply any parameter
            return;
        }
        foreach (self::getParameterListForNamedArguments($method) as $i => $parameter) {
            if ($parameter->isOptional() || $parameter->isVariadic()) {
                continue;
            }
            if (isset($positions_used[$i])) {
                continue;
            }
            if (($possible_from !== null && $i >= $possible_from) || isset($possible_names[$parameter->getName()])) {
                // An unpacked argument may supply it
                continue;
            }
            if ($method->isPHPInternal()) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::MissingNamedArgumentInternal,
                    $lineno,
                    $parameter,
                    $method->getRepresentationForIssue(true)
                );
            } else {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::MissingNamedArgument,
                    $lineno,
                    $parameter,
                    $method->getRepresentationForIssue(true),
                    $method->getContext()->getFile(),
                    $method->getContext()->getLineNumberStart()
                );
            }
        }
    }

    /**
     * @param Node|string|int|float|null $argument
     */
    private static function warnVoidTypeArgument(
        CodeBase $code_base,
        Context $context,
        Node|float|int|null|string $argument,
        Node $node
    ): void {
        Issue::maybeEmit(
            $code_base,
            $context,
            Issue::TypeVoidArgument,
            $argument->lineno ?? $node->lineno,
            ASTReverter::toShortString($argument)
        );
    }

    private static function analyzeUnpackedParametersForVariadic(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        int $start_index,
        Node $node,
        Node $argument,
        UnionType $argument_type
    ): void {
        if ($method->hasNoNamedArguments() || $method->isPHPInternal()) {
            $iterable_type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $argument->children['expr']);
            $key_type = $iterable_type->iterableKeyUnionType($code_base);
            if ((!$key_type->isEmpty() && !$key_type->hasTypeMatchingCallback(static function (Type $type): bool {
                if ($type instanceof IntType || $type instanceof MixedType) {
                    return true;
                }
                return false; // e.g. StringType
            }))) {
                if ($method->isPHPInternal()) {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::SuspiciousNamedArgumentVariadicInternalUnpack,
                        $argument->lineno,
                        ASTReverter::toShortString($argument),
                        $iterable_type,
                        $method->getRepresentationForIssue(true)
                    );
                } else {
                    Issue::maybeEmit(
                        $code_base,
                        $context,
                        Issue::NoNamedArgumentVariadic,
                        $argument->lineno,
                        ASTReverter::toShortString($argument),
                        $iterable_type,
                        $method->getRepresentationForIssue(true),
                        '@no-named-arguments',
                        $method->getContext()->getFile(),
                        $method->getContext()->getLineNumberStart()
                    );
                }
            }
        }
        // Check the remaining required parameters for this variadic argument.
        // To avoid false positives, don't check optional parameters for now.

        // TODO: Could do better (e.g. warn about too few/many params, warn about individual types)
        // if the array shape type is known or available in phpdoc.
        $param_count = $method->getNumberOfRequiredParameters();
        for ($i = $start_index; $i < $param_count; $i++) {
            // Get the parameter associated with this argument
            $parameter = $method->getParameterForCaller($i);

            // Shouldn't be possible?
            if (!$parameter) {
                return;
            }

            if (PartialApplication::isPlaceholder($argument)) {
                // `?` in partial function application: the argument is checked when the closure is called.
                continue;
            }

            $argument_kind = $argument->kind;

            // If this is a pass-by-reference parameter, make sure
            // we're passing an allowable argument
            if ($parameter->isPassByReference()) {
                if (!\in_array($argument_kind, self::REFERENCE_NODE_KINDS, true)) {
                    $is_possible_reference = self::isPreferRefParameter($method, $parameter) ||
                        self::isExpressionReturningReference($code_base, $context, $argument);

                    if (!$is_possible_reference) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::TypeNonVarPassByRef,
                            $argument->lineno ?? $node->lineno ?? 0,
                            ($i + 1),
                            $method->getRepresentationForIssue(true)
                        );
                    }
                }
                // Omit ContextNotObject check, this was checked for the first matching parameter
            }

            self::analyzeParameter($code_base, $context, $method, $argument_type, $argument->lineno, $i, $argument, $node);
            if ($parameter->isPassByReference()) {
                // @phan-suppress-next-line PhanUndeclaredProperty this is added for analyzers
                $argument->is_reference = true;
            }
        }
    }

    /**
     * Analyze passing the an argument of type $argument_type to the ith parameter of the (possibly variadic) method $method,
     * for a call made from the line $lineno.
     *
     * @param int $i the index of the parameter.
     * @param Node|string|int|float|null $argument_node
     * @param ?Node $node the node of the call TODO: Default
     * @param ?Closure(UnionType):UnionType $type_transformer Optional transformer to apply to types
     *        (e.g., for array_map callback analysis, this extracts element types from array types)
     */
    public static function analyzeParameter(CodeBase $code_base, Context $context, FunctionInterface $method, UnionType $argument_type, int $lineno, int $i, Node|float|int|string|null $argument_node, ?Node $node, ?Closure $type_transformer = null): void
    {
        // Special handling for ternary expressions: check each branch individually
        // to catch type mismatches that would be hidden by union type merging.
        // See https://github.com/phan/phan/issues/4775
        if ($argument_node instanceof Node && $argument_node->kind === ast\AST_CONDITIONAL) {
            // Only analyze branches individually if the condition is not a known constant.
            // For constant conditions, let normal type inference handle it.
            $cond_node = $argument_node->children['cond'];
            $cond_truthiness = UnionTypeVisitor::checkCondUnconditionalTruthiness($cond_node);
            if ($cond_truthiness === null) {
                // Condition is not constant, analyze branches individually
                self::analyzeConditionalArgumentBranches($code_base, $context, $method, $argument_node, $lineno, $i, $node, $type_transformer);
                return;  // Skip normal analysis to avoid duplicate warnings
            }
        }

        // Expand it to include all parent types up the chain
        try {
            $argument_type_resolved = $argument_type->withStaticResolvedInContext($context);
            $argument_type_expanded_resolved = $argument_type_resolved->asExpandedTypes($code_base);
        } catch (RecursionDepthException) {
            return;
        }

        // Check the method to see if it has the correct
        // parameter types. If not, keep hunting through
        // alternates of the method until we find one that
        // takes the correct types
        $alternate_parameter = null;
        $alternate_parameter_type = null;  // TODO: Properly merge "possibly undefined" union types - without this, undefined is inferred instead of possibly undefined

        // Check ArrayObject and ArrayIterator
        // (The FQSEN factories always return the same instances, so these are only created once)
        static $array_object_constructor_fqsen = null;
        static $array_iterator_constructor_fqsen = null;
        if ($array_object_constructor_fqsen === null) {
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $arrayObj = FullyQualifiedClassName::make('', 'ArrayObject');
            // @phan-suppress-next-line PhanThrowTypeAbsentForCall
            $arrayIter = FullyQualifiedClassName::make('', 'ArrayIterator');
            $array_object_constructor_fqsen = FullyQualifiedMethodName::make($arrayObj, '__construct');
            $array_iterator_constructor_fqsen = FullyQualifiedMethodName::make($arrayIter, '__construct');
        }
        $method_fqsen = $method->getFQSEN();
        $deprecatedParam = $method_fqsen === $array_object_constructor_fqsen
            || $method_fqsen === $array_iterator_constructor_fqsen;

        $arg_count_info = null;
        foreach ($method->alternateGenerator($code_base) as $alternate_method) {
            // Get the parameter associated with this argument
            $candidate_alternate_parameter = $alternate_method->getParameterForCaller($i);
            if (\is_null($candidate_alternate_parameter)) {
                continue;
            }
            if ($alternate_parameter && $node) {
                // If another function was already checked which had the right number of alternate parameters, don't bother allowing checks with param
                $arglist = $node->kind === ast\AST_ARG_LIST ? $node : ($node->children['args'] ?? null);
                if ($arglist) {
                    // This accounts for argument unpacking: f($a, ...['x', 'y']) passes exactly 3 arguments,
                    // but the argument count is unknown when unpacking an array of unknown size.
                    [$argcount, $has_unknown_argcount] = $arg_count_info ??= self::getArgCount($code_base, $context, $arglist->children);

                    if (!$has_unknown_argcount) {
                        // Make sure we have enough arguments
                        if ($argcount < $alternate_method->getNumberOfRequiredParameters()) {
                            continue;
                        }
                        // Make sure this alternate can accept this many arguments.
                        // Otherwise, an alternate with fewer parameters (e.g. array_udiff(array $array, callable $data_comp_func))
                        // would accept a callable in a position where the alternates matching the argument count require an array.
                        if ($argcount > $alternate_method->getNumberOfParameters() && \is_null($alternate_method->getParameterForCaller($argcount - 1))) {
                            continue;
                        }
                    }
                }
            }

            $alternate_parameter = $candidate_alternate_parameter;
            $alternate_parameter_type = $alternate_parameter->getNonVariadicUnionType()->withStaticResolvedInFunctionLike($alternate_method);

            if ($alternate_parameter_type->hasTemplateTypeRecursive()) {
                self::enforceTemplateArgumentConstraints(
                    $code_base,
                    $context,
                    $method,
                    $alternate_parameter_type,
                    $argument_type_resolved,
                    $lineno,
                    $node,
                    $alternate_method->getPHPDocParameterTypeMap()[$alternate_parameter->getName()] ?? null
                );
            }

            // See if the argument can be cast to the parameter.
            if ($argument_type_resolved->canCastToUnionType($alternate_parameter_type, $code_base)) {
                if (self::hasIncompatibleEmptyAndNonEmptyArray($code_base, $argument_type_resolved, $alternate_parameter_type)) {
                    continue;
                }
                if ($alternate_parameter_type->hasRealTypeSet() && $argument_type->hasRealTypeSet()) {
                    $real_parameter_type = $alternate_parameter_type->getRealUnionType();
                    $real_argument_type = $argument_type->getRealUnionType();
                    $real_argument_type_resolved = $real_argument_type->withStaticResolvedInContext($context);
                    if (!$real_argument_type_resolved->canCastToDeclaredType($code_base, $context, $real_parameter_type)) {
                        $real_argument_type_resolved_nonnull = $real_argument_type_resolved->nonNullableClone();
                        if ($real_argument_type_resolved_nonnull->isEmpty() ||
                            !$real_argument_type_resolved_nonnull->canCastToDeclaredType($code_base, $context, $real_parameter_type)) {
                            // We know that the inferred real types don't match with the strict_types setting of the caller
                            // (e.g. null -> any non-null type)
                            // Try checking any other alternates, and emit PhanTypeMismatchArgumentReal if that fails.
                            //
                            // Don't emit PhanTypeMismatchArgumentReal if the only reason that they failed was due to nullability of individual types,
                            // e.g. allow ?array -> iterable
                            continue;
                        }
                    }
                }
                if (Config::get_strict_param_checking() && $argument_type->typeCount() > 1 && $argument_node !== null) {
                    self::analyzeParameterStrict($code_base, $context, $method, $argument_node, $argument_type, $alternate_parameter, $alternate_parameter_type, $lineno, $i);
                }
                if ($alternate_parameter->shouldWarnIfProvided()) {
                    self::maybeWarnProvidingUnusedParameter($code_base, $context, $lineno, $method, $alternate_parameter, $i);
                }
                if ($deprecatedParam && $i === 0) {
                    // Only emit this warning if targeting PHP 8.5+ (where passing objects to internal constructors was deprecated)
                    if (Config::get_closest_target_php_version_id() >= 80500) {
                        if (!$argument_type_expanded_resolved->objectTypes()->isEmpty()) {
                            Issue::maybeEmit(
                                $code_base,
                                $context,
                                Issue::DeprecatedConstructorObjectParamInternal,
                                $lineno,
                                ($i + 1),
                                $alternate_parameter->getName(),
                                $argument_type_resolved,
                                $method->getRepresentationForIssue()
                            );
                        }
                    }
                }
                return;
            }
        }

        if (!($alternate_parameter instanceof Parameter)) {
            return;  // skip type check - is this possible?
        }
        if (!isset($alternate_parameter_type)) {
            throw new AssertionError('Impossible - should be set if $alternate_parameter is set');
        }
        if ($alternate_parameter->shouldWarnIfProvided()) {
            self::maybeWarnProvidingUnusedParameter($code_base, $context, $lineno, $method, $alternate_parameter, $i);
        }

        if ($alternate_parameter->isPassByReference() && $alternate_parameter->getReferenceType() === Parameter::REFERENCE_WRITE_ONLY) {
            return;
        }

        if ($alternate_parameter_type->hasTemplateTypeRecursive()) {
            if (
                $argument_type_resolved->hasTemplateTypeRecursive() &&

                // The caller function and the called function both are methods belonging to the same class
                $context->isInMethodScope() &&
                $method instanceof Method &&
                $context->getClassInScope($code_base) === $method->getClass($code_base) &&

                // None of template types in the argument or the parameter come from their methods
                // (so they must come from the class instead)
                !self::hasTemplateTypeFromFunctionRecursive($alternate_parameter_type, $method) &&
                !self::hasTemplateTypeFromFunctionRecursive($argument_type_resolved, $context->getFunctionLikeInScope($code_base))
            ) {
                // Continue, we can warn about these generic types not matching, as they're both from the same class.

            } else {
                // Don't worry about **unresolved** template types.
                // We resolve them if possible in ContextNode->getMethod()
                //
                // TODO: Warn about the type without the templates?
                return;
            }
        }
        // FIXME: This may be obsolete after changing canCastToDeclaredType
        if ($alternate_parameter_type->hasTemplateParameterTypes()) {
            // TODO: Make the check for templates recursive
            $argument_type_expanded_templates = $argument_type->asExpandedTypesPreservingTemplate($code_base);
            if ($argument_type_expanded_templates->canCastToUnionType($alternate_parameter_type, $code_base)) {
                // - can cast MyClass<\stdClass> to MyClass<mixed>
                // - can cast Some<\stdClass> to Option<\stdClass>
                // - cannot cast Some<\SomeOtherClass> to Option<\stdClass>
                return;
            }
            // echo "Debug: $argument_type $argument_type_expanded_templates cannot cast to $parameter_type\n";
        }

        if ($method->isPHPInternal()) {
            // If we are not in strict mode and we accept a string parameter
            // and the argument we are passing has a __toString method then it is ok
            if (!$context->isStrictTypes() && $alternate_parameter_type->hasNonNullStringType()) {
                try {
                    foreach ($argument_type_resolved->asClassList($code_base, $context) as $clazz) {
                        if ($clazz->hasMethodWithName($code_base, "__toString", true)) {
                            return;
                        }
                    }
                } catch (CodeBaseException) {
                    // Swallow "Cannot find class", go on to emit issue
                }
            }
        }
        // Check suppressions and emit the issue
        if ($argument_node !== null) {
            self::warnInvalidArgumentType($code_base, $context, $method, $alternate_parameter, $alternate_parameter_type, $argument_node, $argument_type, $argument_type_resolved, $argument_type_expanded_resolved, $lineno, $i);
        }
    }

    private static function enforceTemplateArgumentConstraints(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $function,
        UnionType $parameter_union_type,
        UnionType $argument_union_type,
        int $lineno,
        ?Node $call_node,
        ?UnionType $declared_parameter_union_type = null
    ): void {
        if (!$parameter_union_type->hasTemplateTypeRecursive()) {
            return;
        }
        $location_context = $call_node instanceof Node ? $context->withLineNumberStart($call_node->lineno ?? $lineno) : $context;
        $argument_fragment_cache = [];
        $seen = [];
        foreach ($parameter_union_type->getTypesRecursively() as $type) {
            if (!($type instanceof TemplateType)) {
                continue;
            }
            $name = $type->getName();
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $constraint = $type->getBoundUnionType();
            if (!$constraint || $constraint->isEmpty()) {
                continue;
            }
            $argument_fragment = $argument_fragment_cache[$name] ?? null;
            if ($argument_fragment === null) {
                // Look up the extractor for the non-nullable template type, so that for `@param ?T $x`
                // the extractor strips null from the argument instead of treating null as T.
                // (The types other than the template type in the declared type of the parameter, such as `null` in `(at)param T|null $x`,
                // are not candidates for the template type)
                $extractor = $parameter_union_type->getTemplateTypeExtractorClosure($code_base, $type->withIsNullable(false), $declared_parameter_union_type);
                if ($extractor) {
                    $argument_fragment = $extractor($argument_union_type, $context);
                } else {
                    $argument_fragment = $argument_union_type;
                }
                $argument_fragment_cache[$name] = $argument_fragment;
            }
            $constraint = TemplateType::boundForFunction($constraint, $function);
            if (!TemplateType::unionTypeSatisfiesBound($code_base, $argument_fragment, $constraint, [], TemplateType::getTemplateParameterTypeMapForFunction($function))) {
                $usage = 'call to ' . $function->getRepresentationForIssue();
                Issue::maybeEmit(
                    $code_base,
                    $location_context,
                    Issue::TemplateTypeConstraintViolation,
                    $lineno,
                    $name,
                    $function->getRepresentationForIssue(),
                    (string)$constraint,
                    (string)$argument_fragment,
                    $usage
                );
            }
        }
    }

    /**
     * Analyze each branch of a ternary expression used as an argument.
     * This catches type mismatches that would be hidden when branches are merged into a union type.
     *
     * @param Node $conditional_node A node of kind AST_CONDITIONAL
     * @param int $i Parameter index
     * @param ?Node $call_node The call node
     * @param ?Closure(UnionType):UnionType $type_transformer Optional transformer to apply to types
     *        (e.g., for array_map callback analysis, this extracts element types from array types)
     */
    private static function analyzeConditionalArgumentBranches(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        Node $conditional_node,
        int $lineno,
        int $i,
        ?Node $call_node,
        ?Closure $type_transformer = null
    ): void {
        $cond_node = $conditional_node->children['cond'];
        $true_node = $conditional_node->children['true'] ?? $cond_node;  // Handle shorthand ?: syntax
        $false_node = $conditional_node->children['false'];

        // Use condition visitors to get the proper context for each branch,
        // accounting for type narrowing from the condition
        if ($cond_node instanceof Node) {
            $true_context = (new \Phan\Analysis\ConditionVisitor($code_base, $context))->__invoke($cond_node);
            $false_context = (new \Phan\Analysis\NegatedConditionVisitor($code_base, $context))->__invoke($cond_node);
        } else {
            $true_context = $context;
            $false_context = $context;
        }

        // A side that cannot run on any targeted PHP version (e.g. in `PHP_VERSION_ID < 80000 ? each($a) : null`)
        // is checked with issues hidden, so that its suppressions still count as used.
        $version_guard = PHPVersionGuard::evaluate($code_base, $context, $cond_node);

        // Analyze the true branch with the narrowed context
        if ($true_node !== null) {
            $analyze_true_branch = static function () use ($code_base, $true_context, $true_node, $conditional_node, $type_transformer, $method, $lineno, $i, $call_node): void {
                $true_type = UnionTypeVisitor::unionTypeFromNode($code_base, $true_context, $true_node, false);

                // For shorthand ternary ($a ?: $b), the true branch value must be non-falsey
                // Remove falsey types (null, false, 0, '', etc.) from the union
                if (!isset($conditional_node->children['true'])) {
                    $true_type = $true_type->nonFalseyClone();
                }

                // Apply type transformer if provided (e.g., extract element types for array_map)
                if ($type_transformer !== null) {
                    $true_type = $type_transformer($true_type);
                }

                if (!$true_type->isEmpty()) {
                    // Recursively analyze this branch as if it were the argument
                    self::analyzeParameter($code_base, $true_context, $method, $true_type, $true_node->lineno ?? $lineno, $i, $true_node, $call_node, $type_transformer);
                }
            };
            if ($version_guard === false) {
                self::analyzeBranchWithHiddenIssues($code_base, $true_context, $analyze_true_branch);
            } else {
                $analyze_true_branch();
            }
        }

        // Analyze the false branch with the narrowed context
        if ($false_node !== null) {
            $analyze_false_branch = static function () use ($code_base, $false_context, $false_node, $type_transformer, $method, $lineno, $i, $call_node): void {
                $false_type = UnionTypeVisitor::unionTypeFromNode($code_base, $false_context, $false_node, false);

                // Apply type transformer if provided (e.g., extract element types for array_map)
                if ($type_transformer !== null) {
                    $false_type = $type_transformer($false_type);
                }

                if (!$false_type->isEmpty()) {
                    // Recursively analyze this branch as if it were the argument
                    self::analyzeParameter($code_base, $false_context, $method, $false_type, $false_node->lineno ?? $lineno, $i, $false_node, $call_node, $type_transformer);
                }
            };
            if ($version_guard === true) {
                self::analyzeBranchWithHiddenIssues($code_base, $false_context, $analyze_false_branch);
            } else {
                $analyze_false_branch();
            }
        }
    }

    /**
     * Runs the check of a side of a ternary argument that cannot run on any targeted PHP version, with issues hidden.
     * An IssueException is emitted (hidden) here, so that it is not reported by a caller after the issues are visible again.
     *
     * @param Closure():void $analyze
     */
    private static function analyzeBranchWithHiddenIssues(CodeBase $code_base, Context $context, Closure $analyze): void
    {
        PHPVersionGuard::withHiddenIssues(static function () use ($code_base, $context, $analyze): void {
            try {
                $analyze();
            } catch (IssueException $exception) {
                Issue::maybeEmitInstance($code_base, $context, $exception->getIssueInstance());
            }
        });
    }

    private static function hasTemplateTypeFromFunctionRecursive(UnionType $union_type, FunctionInterface $function): bool {
        foreach ($union_type->getTypesRecursively() as $type) {
            if ($type instanceof TemplateType && $function->declaresTemplateTypeInComment($type)) {
                return true;
            }
        }
        return false;
    }

    private static function hasIncompatibleEmptyAndNonEmptyArray(CodeBase $code_base, UnionType $argument_type, UnionType $parameter_type): bool
    {
        if ($parameter_type->typeCount() !== 1) {
            return false;
        }
        $param_type = $parameter_type->getTypeSet()[0] ?? null;
        if (!($param_type instanceof GenericArrayType)) {
            return false;
        }
        $types = $argument_type->getTypeSet();
        if (count($types) !== 2) {
            return false;
        }
        $saw_empty_array = false;
        $non_empty_array = null;
        foreach ($types as $type) {
            if ($type instanceof ArrayShapeType && !$type->getFieldTypes()) {
                $saw_empty_array = true;
                continue;
            }
            if ($type instanceof NonEmptyArrayInterface) {
                if ($non_empty_array !== null) {
                    return false;
                }
                $non_empty_array = $type;
                continue;
            }
            return false;
        }
        if (!$saw_empty_array || !$non_empty_array) {
            return false;
        }
        $possibly_empty = $non_empty_array->asPossiblyEmptyArrayType();
        if (!($possibly_empty instanceof GenericArrayType)) {
            return false;
        }
        if ($possibly_empty->getKeyType() !== $param_type->getKeyType()) {
            return false;
        }
        $element_union = $possibly_empty->genericArrayElementUnionType();
        $target_element_union = $param_type->genericArrayElementUnionType();
        if (!$element_union->canCastToUnionType($target_element_union, $code_base)) {
            if (!$target_element_union->canCastToUnionType($element_union, $code_base)) {
                return true;
            }
        }
        return false;
    }

    private static function maybeWarnProvidingUnusedParameter(
        CodeBase $code_base,
        Context $context,
        int $lineno,
        FunctionInterface $method,
        Parameter $parameter,
        int $i
    ): void {
        if ($method->getNumberOfRequiredParameters() > $i) {
            // handle required parameter after optional
            return;
        }
        if ($method->isPHPInternal()) {
            // not supported for stubs
            return;
        }
        $fqsen = $method->getFQSEN();
        if ($fqsen->getAlternateId() > 0) {
            return;
        }
        if ($method instanceof Method) {
            if ($method->isOverriddenByAnother() || $code_base->hasMethodWithFQSEN($fqsen->withAlternateId(1))) {
                return;
            }
        }
        $issue_type = $method instanceof Func && $method->isClosure() ? Issue::ProvidingUnusedParameterOfClosure : Issue::ProvidingUnusedParameter;
        if ($method->hasSuppressIssue($issue_type)) {
            // For convenience, allow suppressing it on the method definition as well.
            return;
        }
        Issue::maybeEmit(
            $code_base,
            $context,
            $issue_type,
            $lineno,
            $parameter->getName(),
            $method->getRepresentationForIssue(true),
            $method->getFileRef()->getFile(),
            $method->getFileRef()->getLineNumberStart()
        );
    }

    private static function warnInvalidArgumentType(
        CodeBase $code_base,
        Context $context,
        FunctionInterface $method,
        Parameter $alternate_parameter,
        UnionType $alternate_parameter_type,
        Node|float|int|string $argument_node,
        UnionType $argument_type,
        UnionType $argument_type_resolved,
        UnionType $argument_type_expanded_resolved,
        int $lineno,
        int $i
    ): void {
        $context = (clone $context)->withLineNumberStart($lineno);
        /**
         * @return ?string
         */
        $choose_issue_type = static function (string $issue_type, string $nullable_issue_type, string $real_issue_type) use ($argument_type, $argument_type_expanded_resolved, $alternate_parameter_type, $code_base, $context, $lineno): ?string {
            if ($context->hasSuppressIssue($code_base, $real_issue_type)) {
                // Suppressing the most severe argument type mismatch error will suppress related issues.
                // Record that the most severe issue type suppression was used and don't emit any issue.
                return null;
            }
            if ($argument_type_expanded_resolved->isNull() ||
                    !($argument_type_expanded_resolved->containsNullable() && $argument_type_expanded_resolved->canCastToUnionTypeIfNonNull($alternate_parameter_type, $code_base))) {
                if ($argument_type->hasRealTypeSet() && $alternate_parameter_type->hasRealTypeSet()) {
                    $real_arg_type = $argument_type->getRealUnionType();
                    $real_parameter_type = $alternate_parameter_type->getRealUnionType();
                    if (!$real_arg_type->canCastToDeclaredType($code_base, $context, $real_parameter_type)) {
                        return $real_issue_type;
                    }
                }
                return $issue_type;
            }
            // Intended postcondition: The expanded argument type contains null but isn't exclusively null, or the nullability doesn't affect the issue.
            if (Issue::shouldSuppressIssue($code_base, $context, $issue_type, $lineno, [])) {
                return null;
            }
            return $nullable_issue_type;
        };

        if ($method->isPHPInternal()) {
            $issue_type = $choose_issue_type(Issue::TypeMismatchArgumentInternal, Issue::TypeMismatchArgumentNullableInternal, Issue::TypeMismatchArgumentInternalReal);
            if (!is_string($issue_type)) {
                return;
            }
            if ($issue_type === Issue::TypeMismatchArgumentInternal) {
                if ($argument_type->hasRealTypeSet() &&
                    !$argument_type->getRealUnionType()->canCastToDeclaredType($code_base, $context, $alternate_parameter_type)) {
                    // XXX: There are edge cases, e.g. some php functions will allow passing in null depending on the parameter parsing API used, without warning.
                    $issue_type = Issue::TypeMismatchArgumentInternalProbablyReal;
                } else {
                    if ($context->hasSuppressIssue($code_base, Issue::TypeMismatchArgumentInternalProbablyReal)) {
                        // Suppressing ProbablyReal also suppresses the less severe version.
                        return;
                    }
                }
            }
            // Skip argument type mismatch errors when recursively analyzing stored conditional expressions.
            // This prevents false positives when types are inferred from variables in a different scope.
            if (\Phan\Analysis\ConditionVisitor::isInRecursiveConditionalAnalysis()) {
                return;
            }
            if (\in_array($issue_type, [Issue::TypeMismatchArgumentInternalReal, Issue::TypeMismatchArgumentInternalProbablyReal], true)) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    $issue_type,
                    $lineno,
                    ($i + 1),
                    $alternate_parameter->getName(),
                    ASTReverter::toShortString($argument_node),
                    self::toMismatchMessageString($argument_type, $alternate_parameter_type),
                    PostOrderAnalysisVisitor::toDetailsForRealTypeMismatch($argument_type),
                    $method->getRepresentationForIssue(),
                    self::toMismatchMessageString($alternate_parameter_type, $argument_type),
                    $issue_type === Issue::TypeMismatchArgumentInternalReal ? PostOrderAnalysisVisitor::toDetailsForRealTypeMismatch($alternate_parameter_type) : ''
                );
                return;
            }
            Issue::maybeEmit(
                $code_base,
                $context,
                $issue_type,
                $lineno,
                ($i + 1),
                $alternate_parameter->getName(),
                ASTReverter::toShortString($argument_node),
                self::toMismatchMessageString($argument_type, $alternate_parameter_type),
                $method->getRepresentationForIssue(),
                self::toMismatchMessageString($alternate_parameter_type, $argument_type)
            );
            return;
        }
        $issue_type = $choose_issue_type(Issue::TypeMismatchArgument, Issue::TypeMismatchArgumentNullable, Issue::TypeMismatchArgumentReal);
        if (!is_string($issue_type)) {
            return;
        }

        if ($issue_type === Issue::TypeMismatchArgumentReal) {
            Issue::maybeEmit(
                $code_base,
                $context,
                $issue_type,
                $lineno,
                ($i + 1),
                $alternate_parameter->getName(),
                ASTReverter::toShortString($argument_node),
                self::toMismatchMessageString($argument_type->withUnionType($argument_type_resolved), $alternate_parameter_type),
                PostOrderAnalysisVisitor::toDetailsForRealTypeMismatch($argument_type),
                $method->getRepresentationForIssue(),
                self::toMismatchMessageString($alternate_parameter_type, $argument_type),
                PostOrderAnalysisVisitor::toDetailsForRealTypeMismatch($alternate_parameter_type),
                $method->getFileRef()->getFile(),
                $method->getFileRef()->getLineNumberStart()
            );
            return;
        }
        if ($context->hasSuppressIssue($code_base, Issue::TypeMismatchArgumentProbablyReal)) {
            // Suppressing ProbablyReal also suppresses the less severe version.
            return;
        }
        if ($issue_type === Issue::TypeMismatchArgument) {
            if ($argument_type->hasRealTypeSet() &&
                !$argument_type->getRealUnionType()->canCastToDeclaredType($code_base, $context, $alternate_parameter_type)) {
                // The argument's real type is completely incompatible with the documented phpdoc type.
                //
                // Either the phpdoc type is wrong or the argument is likely wrong.
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypeMismatchArgumentProbablyReal,
                    $lineno,
                    ($i + 1),
                    $alternate_parameter->getName(),
                    ASTReverter::toShortString($argument_node),
                    self::toMismatchMessageString($argument_type, $alternate_parameter_type),
                    PostOrderAnalysisVisitor::toDetailsForRealTypeMismatch($argument_type),
                    $method->getRepresentationForIssue(),
                    self::toMismatchMessageString($alternate_parameter_type, $argument_type),
                    PostOrderAnalysisVisitor::toDetailsForRealTypeMismatch($alternate_parameter_type),
                    $method->getFileRef()->getFile(),
                    $method->getFileRef()->getLineNumberStart()
                );
                return;
            }
            if ($context->hasSuppressIssue($code_base, Issue::TypeMismatchArgument)) {
                // Suppressing ProbablyReal also suppresses the less severe version.
                return;
            }
            if (PostOrderAnalysisVisitor::doesExpressionHaveSuperClassOfTargetType(
                $code_base,
                $argument_type,
                $alternate_parameter_type
            )) {
                Issue::maybeEmit(
                    $code_base,
                    $context,
                    Issue::TypeMismatchArgumentSuperType,
                    $lineno,
                    ($i + 1),
                    $alternate_parameter->getName(),
                    ASTReverter::toShortString($argument_node),
                    self::toMismatchMessageString($argument_type->withUnionType($argument_type_resolved), $alternate_parameter_type),
                    $method->getRepresentationForIssue(),
                    self::toMismatchMessageString($alternate_parameter_type, $argument_type),
                    $method->getFileRef()->getFile(),
                    $method->getFileRef()->getLineNumberStart()
                );
                return;
            }
        }
        Issue::maybeEmit(
            $code_base,
            $context,
            $issue_type,
            $lineno,
            ($i + 1),
            $alternate_parameter->getName(),
            ASTReverter::toShortString($argument_node),
            self::toMismatchMessageString($argument_type->withUnionType($argument_type_resolved), $alternate_parameter_type),
            $method->getRepresentationForIssue(),
            self::toMismatchMessageString($alternate_parameter_type, $argument_type),
            $method->getFileRef()->getFile(),
            $method->getFileRef()->getLineNumberStart()
        );
    }

    /**
     * The type for an argument type mismatch message.
     * Literal strings are usually shown as `string`, but when both the argument and the parameter have literal string types,
     * the mismatch is about the values, so show them (e.g. `'DESC'` for a parameter of type `'asc'|'desc'`).
     */
    private static function toMismatchMessageString(UnionType $type, UnionType $other_type): string
    {
        if (!self::hasLiteralStringType($type) || !self::hasLiteralStringType($other_type)) {
            return $type->toErrorMessageString();
        }
        $parts = [];
        $has_null = false;
        foreach ($type->getTypeSet() as $inner_type) {
            if ($inner_type instanceof NullType) {
                $has_null = true;
                continue;
            }
            if ($inner_type->isNullable()) {
                $has_null = true;
                $inner_type = $inner_type->withIsNullable(false);
            }
            $parts[] = $inner_type instanceof LiteralStringType
                ? "'" . \addcslashes($inner_type->getValue(), "\0..\37'\\\177") . "'"
                : $inner_type->toErrorMessageString();
        }
        if ($has_null) {
            $parts[] = 'null';
        }
        $parts = \array_unique($parts);
        \sort($parts);
        return \implode('|', $parts);
    }

    private static function hasLiteralStringType(UnionType $type): bool
    {
        foreach ($type->getTypeSet() as $inner_type) {
            if ($inner_type instanceof LiteralStringType) {
                return true;
            }
        }
        return false;
    }

    private static function analyzeParameterStrict(CodeBase $code_base, Context $context, FunctionInterface $method, Node|float|int|string $argument_node, UnionType $argument_type, Variable $alternate_parameter, UnionType $parameter_type, int $lineno, int $i): void
    {
        if ($alternate_parameter instanceof Parameter && $alternate_parameter->isPassByReference() && $alternate_parameter->getReferenceType() === Parameter::REFERENCE_WRITE_ONLY) {
            return;
        }
        $type_set = $argument_type->getTypeSet();
        if (\count($type_set) < 2) {
            throw new AssertionError("Expected to have at least two parameter types when checking if parameter types match in strict mode");
        }

        $mismatch_type_set = UnionType::empty();
        $mismatch_resolved_types = null;

        // For the strict
        foreach ($type_set as $type) {
            // Expand it to include all parent types up the chain
            $type_resolved = $type->withStaticResolvedInContext($context)->asPHPDocUnionType();

            // See if the argument can be cast to the
            // parameter
            if (!$type_resolved->canCastToUnionType(
                $parameter_type,
                $code_base
            )) {
                if ($method->isPHPInternal()) {
                    // If we are not in strict mode and we accept a string parameter
                    // and the argument we are passing has a __toString method then it is ok
                    if (!$context->isStrictTypes() && $parameter_type->hasNonNullStringType()) {
                        if ($type_resolved->hasClassWithToStringMethod($code_base, $context)) {
                            continue;  // don't warn about $type
                        }
                    }
                }
                $mismatch_type_set = $mismatch_type_set->withType($type);
                if ($mismatch_resolved_types === null) {
                    // Warn about the first type
                    $mismatch_resolved_types = $type_resolved;
                }
            }
        }


        if ($mismatch_resolved_types === null) {
            // No mismatches
            return;
        }

        if ($method->isPHPInternal()) {
            Issue::maybeEmit(
                $code_base,
                $context,
                self::getStrictArgumentIssueType($mismatch_type_set, true),
                $lineno,
                ($i + 1),
                $alternate_parameter->getName(),
                ASTReverter::toShortString($argument_node),
                $argument_type->toErrorMessageString(),
                $method->getRepresentationForIssue(),
                $parameter_type->toErrorMessageString(),
                $mismatch_resolved_types->asExpandedTypes($code_base)->toErrorMessageString()
            );
            return;
        }
        Issue::maybeEmit(
            $code_base,
            $context,
            self::getStrictArgumentIssueType($mismatch_type_set, false),
            $lineno,
            ($i + 1),
            $alternate_parameter->getName(),
            ASTReverter::toShortString($argument_node),
            $argument_type->toErrorMessageString(),
            $method->getRepresentationForIssue(),
            $parameter_type->toErrorMessageString(),
            $mismatch_resolved_types->asExpandedTypes($code_base)->toErrorMessageString(),
            $method->getFileRef()->getFile(),
            $method->getFileRef()->getLineNumberStart()
        );
    }

    private static function getStrictArgumentIssueType(UnionType $union_type, bool $is_internal): string
    {
        if ($union_type->typeCount() === 1) {
            $type = $union_type->getTypeSet()[0];
            if ($type instanceof NullType) {
                return $is_internal ? Issue::PossiblyNullTypeArgumentInternal : Issue::PossiblyNullTypeArgument;
            }
            if ($type instanceof FalseType) {
                return $is_internal ? Issue::PossiblyFalseTypeArgumentInternal : Issue::PossiblyFalseTypeArgument;
            }
        }
        return $is_internal ? Issue::PartialTypeMismatchArgumentInternal : Issue::PartialTypeMismatchArgument;
    }

    /**
     * Returns true for the by-reference parameters that PHP declares as "prefer-ref" (ZEND_SEND_PREFER_REF):
     * they are passed by reference if the argument is a variable, and by value otherwise (e.g. `extract(f())`).
     */
    private static function isPreferRefParameter(FunctionInterface $method, Parameter $parameter): bool
    {
        if (!$method->isPHPInternal() || !$method instanceof Func || $parameter->getName() !== 'array') {
            return false;
        }
        $name = \strtolower($method->getFQSEN()->getNamespacedName());
        return $name === 'extract' || $name === 'array_multisort';
    }

    /**
     * Used to check if a place expecting a reference is actually getting a reference from a node.
     * Obvious types which are always references (properties, variables) must be checked for before calling this.
     *
     * @param Node|string|int|float|null $node
     *
     * @return bool - True if this node is a call to a function that may return a reference?
     */
    public static function isExpressionReturningReference(CodeBase $code_base, Context $context, Node|float|int|null|string $node): bool
    {
        if (!($node instanceof Node)) {
            return false;
        }
        $node_kind = $node->kind;
        if (\in_array($node_kind, self::REFERENCE_NODE_KINDS, true)) {
            return true;
        }
        if ($node_kind === ast\AST_UNPACK) {
            return self::isExpressionReturningReference($code_base, $context, $node->children['expr']);
        }
        if ($node_kind === ast\AST_CALL) {
            foreach ((new ContextNode(
                $code_base,
                $context,
                $node->children['expr']
            ))->getFunctionFromNode() as $function) {
                if ($function->returnsRef()) {
                    return true;
                }
            }
        } elseif (\in_array($node_kind, [ast\AST_STATIC_CALL, ast\AST_METHOD_CALL, ast\AST_NULLSAFE_METHOD_CALL], true)) {
            $method_name = $node->children['method'] ?? null;
            if (is_string($method_name)) {
                $class_node = $node->children['class'] ?? $node->children['expr'];
                if (!($class_node instanceof Node)) {
                    return false;
                }
                try {
                    foreach (UnionTypeVisitor::classListFromNodeAndContext(
                        $code_base,
                        $context,
                        $class_node,
                        $node_kind === ast\AST_STATIC_CALL
                    ) as $class) {
                        if (!$class->hasMethodWithName(
                            $code_base,
                            $method_name,
                            true
                        )) {
                            continue;
                        }

                        $method = $class->getMethodByName(
                            $code_base,
                            $method_name
                        );
                        // Return true if any of the possible methods (expect that just one is found) returns a reference.
                        if ($method->returnsRef()) {
                            return true;
                        }
                    }
                } catch (IssueException) {
                    // Swallow any issue exceptions here. They'll be caught elsewhere.
                }
            }
        }
        return false;
    }

    /**
     * Determines whether to suppress parameter validation (too many/few parameters)
     * when the called node represents a union type containing mixed.
     *
     * @param CodeBase $code_base
     * @param Context $context
     * @param Node $node The call/new expression node
     * @return bool True if parameter validation should be suppressed
     */
    private static function shouldSuppressParamValidationForNode(
        CodeBase $code_base,
        Context $context,
        Node $node
    ): bool {
        // For method/static calls, check the class/object type
        if ($node->kind === ast\AST_METHOD_CALL || $node->kind === ast\AST_NULLSAFE_METHOD_CALL) {
            $expr = $node->children['expr'];
            if ($expr instanceof Node) {
                try {
                    $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr);
                    return $type->hasMixedOrNonEmptyMixedType();
                } catch (Exception) {
                    // Ignore errors, don't suppress validation
                }
            }
        } elseif ($node->kind === ast\AST_STATIC_CALL) {
            // For static calls, check if the class is a string variable with mixed type
            $class_node = $node->children['class'];
            if ($class_node instanceof Node && $class_node->kind === ast\AST_VAR) {
                try {
                    $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $class_node);
                    return $type->hasMixedOrNonEmptyMixedType();
                } catch (Exception) {
                    // Ignore errors, don't suppress validation
                }
            }
        } elseif ($node->kind === ast\AST_NEW) {
            // For new expressions, check the class expression type
            $class_node = $node->children['class'];
            if ($class_node instanceof Node) {
                try {
                    $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $class_node);
                    return $type->hasMixedOrNonEmptyMixedType();
                } catch (Exception) {
                    // Ignore errors, don't suppress validation
                }
            }
        } elseif ($node->kind === ast\AST_CALL) {
            // For function calls, check if the expression is a variable with mixed type
            $expr = $node->children['expr'];
            // (Not for the name of a function: it is not a class name, and its type would create a class type with the spelling of the function)
            if ($expr instanceof Node && $expr->kind !== ast\AST_NAME) {
                try {
                    $type = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $expr);
                    return $type->hasMixedOrNonEmptyMixedType() || self::hasCallableTypeWithUnknownSignature($code_base, $context, $type);
                } catch (Exception) {
                    // Ignore errors, don't suppress validation
                }
            }
        }

        return false;
    }

    /**
     * Returns true for `\Closure|Closure():void`, `callable|Closure():void`, etc.
     * The called value may be a callable with any number of parameters,
     * so the parameter count of the other callables in the union should not be checked.
     */
    private static function hasCallableTypeWithUnknownSignature(CodeBase $code_base, Context $context, UnionType $union_type): bool
    {
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ClosureType ||
                $type instanceof CallableType ||
                $type instanceof CallableObjectType ||
                $type instanceof CallableStringType ||
                $type instanceof CallableArrayType) {
                if (!$type->asFunctionInterfaceOrNull($code_base, $context, false)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Normalize a raw argument list so that named arguments are placed at their
     * declaration-order positions and unwrapped from AST_NAMED_ARG nodes.
     *
     * For purely positional calls this returns the input unchanged (fast path).
     * Gaps for unspecified optional parameters are left absent — callers
     * should continue using `$args[$i] ?? null`.
     * Unmatched named arguments, and an `...$unpack` that a named argument replaced,
     * are appended after the matched positions.
     *
     * @param list<Node|int|string|float> $args Raw argument nodes from $node->children['args']->children
     * @param FunctionInterface $method The function/method being called
     * @return array<int, Node|int|string|float> Arguments reordered to declaration order
     */
    public static function normalizeNamedArgs(array $args, FunctionInterface $method): array
    {
        // Fast path: if no named arguments, return as-is
        $has_named = false;
        foreach ($args as $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                $has_named = true;
                break;
            }
        }
        if (!$has_named) {
            return $args;
        }

        // Build a name-to-position map from the parameter list
        $name_to_position = [];
        foreach ($method->getParameterList() as $i => $parameter) {
            $name_to_position[$parameter->getName()] = $i;
        }

        $result = [];
        $unmatched = [];
        foreach ($args as $i => $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                $name = $arg->children['name'];
                if (isset($name_to_position[$name])) {
                    $position = $name_to_position[$name];
                    $existing = $result[$position] ?? null;
                    if ($existing instanceof Node && $existing->kind === ast\AST_UNPACK) {
                        // `f(...$args, x: 1)`: any call that doesn't throw passes `1` for `x` (an `x` in the unpacked
                        // array would be an error), but the unpack may still fill the later parameters.
                        // Keep the unpack node (after the matched positions) so callers know that.
                        $unmatched[] = $existing;
                    }
                    $result[$position] = $arg->children['expr'];
                } else {
                    // Keep unmatched named args (e.g. forwarded via variadic) as-is
                    $unmatched[] = $arg;
                }
            } else {
                $result[$i] = $arg;
            }
        }

        // Append unmatched named args after all matched positions to avoid collisions
        if ($unmatched) {
            $next = $result ? max(array_keys($result)) + 1 : 0;
            foreach ($unmatched as $arg) {
                $result[$next++] = $arg;
            }
        }

        ksort($result);
        return $result;
    }
}
