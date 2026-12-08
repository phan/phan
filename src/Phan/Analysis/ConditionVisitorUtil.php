<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Closure;
use Exception;
use Phan\Analysis\ConditionVisitor\BinaryCondition;
use Phan\Analysis\ConditionVisitor\ComparisonCondition;
use Phan\Analysis\ConditionVisitor\EqualsCondition;
use Phan\Analysis\ConditionVisitor\IdenticalCondition;
use Phan\Analysis\ConditionVisitor\NotEqualsCondition;
use Phan\Analysis\ConditionVisitor\NotIdenticalCondition;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\AST\PhanAnnotationAdder;
use Phan\AST\UnionTypeVisitor;
use Phan\BlockAnalysisVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\FQSENException;
use Phan\Exception\IssueException;
use Phan\Issue;
use Phan\IssueFixSuggester;
use Phan\Language\Context;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\FQSEN\FullyQualifiedFunctionName;
use Phan\Language\Type;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\LiteralTypeInterface;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NonEmptyStringType;
use Phan\Language\Type\NonZeroIntType;
use Phan\Language\Type\CallableInterface;
use Phan\Language\Type\ClosureType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ResourceType;
use Phan\Language\Type\ScalarType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TrueType;
use Phan\Language\Type\VoidType;
use Phan\Language\UnionType;
use Phan\Library\StringUtil;
use Phan\Parse\ParseVisitor;

use function is_int;
use function is_string;

/**
 * This implements common functionality to update variables based on checks within a conditional (of an if/elseif/else/while/for/assert(), etc.)
 *
 * Classes implementing this must also implement ConditionVisitorInterface
 *
 * @see ConditionVisitor
 * @see NegatedConditionVisitor
 * @see ConditionVisitorInterface
 */
trait ConditionVisitorUtil
{
    /** @var CodeBase The code base within which we're operating */
    protected $code_base;

    /**
     * @var bool true while this visitor analyzes the operand of `!== false` or `!== true` (analyzeOperandOfStrictInequality()).
     * The closures of ConditionalCallCapability plugins then only run for a function or method that returns a bool.
     */
    private $is_operand_of_strict_inequality = false;

    /**
     * @var Context
     * The context in which the node we're going to be looking
     * at exists.
     */
    protected $context;

    /**
     * Remove any types which are definitely truthy from that variable (objects, TrueType, ResourceType, etc.)
     * E.g. if (empty($x)) {} would result in this.
     * Note that Phan can't know some scalars are not an int/string/float, since 0/""/"0"/0.0/[] are empty.
     * (Remove arrays anyway)
     */
    final protected function removeTruthyFromVariable(Node $var_node, Context $context, bool $suppress_issues, bool $check_empty): Context
    {
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            /**
             * @suppress PhanUndeclaredProperty did_check_redundant_condition
             */
            function (UnionType $type) use ($var_node, $context, $suppress_issues): bool {
                $contains_truthy = $type->containsTruthy();
                if (!$suppress_issues) {
                    if (Config::getValue('redundant_condition_detection') && $type->hasRealTypeSet()) {
                        // Here, we only perform the redundant condition checks on whichever ran first, to avoid warning about both impossible and redundant conditions
                        if (isset($var_node->did_check_redundant_condition)) {
                            return $contains_truthy;
                        }
                        $var_node->did_check_redundant_condition = true;
                        // Here, we only perform the redundant condition checks on the ConditionVisitor to avoid warning about both impossible and redundant conditions
                        // for the same expression
                        if ($contains_truthy) {
                            if (!$type->getRealUnionType()->containsFalsey()) {
                                RedundantCondition::emitInstance(
                                    $var_node,
                                    $this->code_base,
                                    $context,
                                    Issue::ImpossibleCondition,
                                    [
                                        ASTReverter::toShortString($var_node),
                                        $type->getRealUnionType(),
                                        'falsey',
                                    ],
                                    static function (UnionType $type): bool {
                                        return !$type->containsFalsey();
                                    }
                                );
                            }
                        } else {
                            if (!$type->getRealUnionType()->containsTruthy()) {
                                RedundantCondition::emitInstance(
                                    $var_node,
                                    $this->code_base,
                                    $context,
                                    Issue::RedundantCondition,
                                    [
                                        ASTReverter::toShortString($var_node),
                                        $type->getRealUnionType(),
                                        'falsey',
                                    ],
                                    static function (UnionType $type): bool {
                                        return !$type->containsTruthy();
                                    }
                                );
                            }
                        }
                    }
                    if (Config::getValue('error_prone_truthy_condition_detection')) {
                        $this->checkErrorProneTruthyCast($var_node, $context, $type);
                    }
                }
                return $contains_truthy;
            },
            function (UnionType $union_type) use ($var_node, $context): UnionType {
                if ($union_type->hasRealTypeSet() && !$union_type->isPossiblyUndefined() && !$union_type->getRealUnionType()->containsFalsey()) {
                    // The value is defined and its real type cannot be falsey (e.g. `Foo $x`): this branch cannot be taken,
                    // and the value keeps its type there (instead of the fallback falsey types, which would widen its type after the branches merge).
                    return $union_type;
                }
                $result = $union_type->nonTruthyClone();
                if ($result->isEmpty()) {
                    return $this->getFalseyTypesFallback($var_node, $context);
                }
                if (!$result->hasRealTypeSet()) {
                    return $result->withRealTypeSet($this->getFalseyTypesFallback($var_node, $context)->getRealTypeSet());
                }
                return $result;
            },
            $suppress_issues,
            $check_empty
        );
    }

    final protected function getFalseyTypesFallback(Node $var_node, Context $context): UnionType
    {
        static $default_empty;
        if (\is_null($default_empty)) {
            $default_empty = UnionType::fromFullyQualifiedRealString("?0|?''|?'0'|?0.0|?array{}|?false");
        }
        $fallback_type = $this->getTypesFallback($var_node, $context);
        if (!\is_object($fallback_type)) {
            return $default_empty;
        }
        $new_fallback = $fallback_type->nonTruthyClone();
        if ($new_fallback->isEmpty()) {
            return $default_empty;
        }
        if (!$new_fallback->hasRealTypeSet()) {
            return $new_fallback->withRealTypeSet($default_empty->getRealTypeSet());
        }
        return $new_fallback;
    }

    final protected function getTypesFallback(Node $var_node, Context $context): ?UnionType
    {
        if ($var_node->kind !== ast\AST_VAR) {
            return null;
        }
        $var_name = $var_node->children['name'];
        if (!is_string($var_name)) {
            return null;
        }
        if (!$context->getScope()->isInFunctionLikeScope()) {
            return null;
        }
        // Whether or not this is in a loop, try to find fallback types to narrow down reasonable types to expect.
        // E.g. https://github.com/phan/phan/issues/4550
        $function = $context->getFunctionLikeInScope($this->code_base);
        $result = $function->getVariableTypeFallbackMap($this->code_base)[$var_name] ?? null;
        if ($result && !$result->isEmpty()) {
            return $result;
        }
        return null;
    }

    /**
     * For `X ?? D` where X is a variable, property or array element and D is a literal that is always falsey
     * (null, false, 0, 0.0, '', '0' or []), the truthiness of the expression is the same as `!empty(X)`.
     *
     * @return ?Node a synthetic `empty(X)` node, or null if this is not such an expression
     * @suppress PhanSuspiciousTruthyString deliberate check that the literal is falsey, including '0'
     */
    final protected function coalesceWithFalseyDefaultAsEmptyNode(Node $node): ?Node
    {
        $left = $node->children['left'];
        if (!$left instanceof Node || !\in_array($left->kind, [ast\AST_VAR, ast\AST_DIM, ast\AST_PROP, ast\AST_STATIC_PROP], true)) {
            return null;
        }
        $right = $node->children['right'];
        if ($right instanceof Node) {
            if ($right->kind === ast\AST_CONST) {
                if (($right->children['name']->flags ?? null) === ast\flags\NAME_RELATIVE) {
                    // `namespace\false` is a constant of the namespace, not the built-in `false`
                    return null;
                }
                $name = $right->children['name']->children['name'] ?? null;
                if (!\is_string($name) || !\in_array(\strtolower($name), ['null', 'false'], true)) {
                    return null;
                }
            } elseif ($right->kind !== ast\AST_ARRAY || $right->children) {
                return null;
            }
        } elseif ($right) {
            return null;
        }
        $root = $left;
        while ($root->kind === ast\AST_DIM || $root->kind === ast\AST_PROP) {
            $root = $root->children['expr'];
            if (!$root instanceof Node) {
                return null;
            }
        }
        if ($root->kind === ast\AST_VAR) {
            $name = $root->children['name'];
            if (!\is_string($name)) {
                return null;
            }
            if (!$this->context->getScope()->hasVariableWithName($name) && !Variable::isHardcodedVariableInScopeWithName($name, $this->context->isInGlobalScope())) {
                // Don't define variables that are undefined (`$undef ?? null` already warns if needed)
                return null;
            }
        }
        return new Node(ast\AST_EMPTY, 0, ['expr' => $left], $node->lineno);
    }

    // Remove any types which are definitely falsey from that variable (NullType, FalseType)
    final protected function removeFalseyFromVariable(Node $var_node, Context $context, bool $suppress_issues): Context
    {
        if (self::isNullsafeAccessChain($var_node)) {
            // e.g. `$x?->prop` is only truthy if `$x` is non-null.
            $context = $this->removeNullFromNullsafeReceivers($var_node, $context);
            if ($var_node->kind === ast\AST_NULLSAFE_PROP) {
                // Now that the receiver is known to be non-null, narrow `$x?->prop` the same way as `$x->prop`.
                $var_node = new Node(ast\AST_PROP, $var_node->flags, $var_node->children, $var_node->lineno);
            } elseif (!self::isVariableLikeNode($var_node)) {
                return $context;
            }
        }
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            function (UnionType $type) use ($context, $var_node, $suppress_issues): bool {
                if (!$suppress_issues) {
                    if (Config::getValue('redundant_condition_detection') && $type->hasRealTypeSet()) {
                        $this->checkRedundantOrImpossibleTruthyCondition($var_node, $context, $type->getRealUnionType(), false);
                    }
                    if (Config::getValue('error_prone_truthy_condition_detection')) {
                        $this->checkErrorProneTruthyCast($var_node, $context, $type);
                    }
                }
                foreach ($type->getRealTypeSet() as $single_type) {
                    if ($single_type->isPossiblyFalsey()) {
                        return true;
                    }
                }
                return $type->containsFalsey() || !$type->hasRealTypeSet();
            },
            function (UnionType $type) use ($var_node, $context): UnionType {
                // nonFalseyClone will always be non-empty because it returns non-empty-mixed
                if ($type->containsTruthy()) {
                    return $type->nonFalseyClone();
                }
                $fallback = $this->getTypesFallback($var_node, $context);
                if (!$fallback) {
                    return $type->nonFalseyClone();
                }
                return $fallback->nonFalseyClone();
            },
            $suppress_issues,
            false
        );
    }

    /**
     * Warn about a scalar expression literal node that is always truthy or always falsey, in a place expecting a condition.
     */
    public function warnRedundantOrImpossibleScalar(float|int|string $node): void
    {
        // TODO: Add LiteralFloatType so that this can consistently warn about floats
        $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
    }

    /**
     * Check if the provided node has a comparison to truthy that's error prone.
     *
     * E.g. checking if an object|int is truthy - A more appropriate check may be is_object()
     *
     * @suppress PhanUndeclaredProperty did_check_redundant_condition
     */
    private function checkErrorProneTruthyCast(Node $node, Context $context, UnionType $union_type): void
    {
        // Here, we only perform the redundant condition checks on whichever ran first, to avoid warning about both impossible and redundant conditions
        if (isset($node->did_check_error_prone_truthy)) {
            return;
        }
        $node->did_check_error_prone_truthy = true;
        $has_array_or_object = false;
        $has_falsey = false;
        $has_truthy = false;
        $has_string = false;
        foreach ($union_type->getTypeSet() as $type) {
            if ($type->isObject() || $type instanceof IterableType) {
                $has_array_or_object = true;
                continue;
            }
            if ($type->isPossiblyTruthy()) {
                $has_truthy = true;
                $has_falsey = $has_falsey || $type->withIsNullable(false)->isPossiblyFalsey();
                if (\get_class($type) === StringType::class) {
                    $has_string = true;
                }
            } else {
                $has_falsey = $has_falsey || !($type instanceof NullType || $type instanceof FalseType);
            }
        }
        if ($has_truthy && $has_falsey && $has_array_or_object) {
            Issue::maybeEmit(
                $this->code_base,
                $context,
                Issue::SuspiciousTruthyCondition,
                $node->lineno,
                ASTReverter::toShortString($node),
                $union_type
            );
        }
        if ($has_string) {
            Issue::maybeEmit(
                $this->code_base,
                $context,
                Issue::SuspiciousTruthyString,
                $node->lineno,
                ASTReverter::toShortString($node),
                $union_type
            );
        }
    }

    /**
     * Check if the provided node has a redundant or impossible conditional.
     * @param Node|string|int|float $node
     * @suppress PhanUndeclaredProperty did_check_redundant_condition
     */
    public function checkRedundantOrImpossibleTruthyCondition($node, Context $context, ?UnionType $type, bool $is_negated): void
    {
        if ($node instanceof Node) {
            // Here, we only perform the redundant condition checks on whichever ran first, to avoid warning about both impossible and redundant conditions
            if (isset($node->did_check_redundant_condition)) {
                return;
            }
            $node->did_check_redundant_condition = true;
            // Skip redundant condition checks for static properties accessed via self/static/parent
            // These can change between requests and the check is a reasonable defensive pattern
            // See https://github.com/phan/phan/issues/4839 and https://github.com/phan/phan/issues/5423
            if ($node->kind === ast\AST_STATIC_PROP) {
                $class_node = $node->children['class'] ?? null;
                if ($class_node instanceof Node && $class_node->kind === ast\AST_NAME) {
                    $name = $class_node->children['name'] ?? null;
                    if (\is_string($name) && \in_array(\strtolower($name), ['self', 'static', 'parent'], true)) {
                        return;
                    }
                }
            }
        } elseif ($is_negated) {
            return;
        }
        if (!$type) {
            try {
                $type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node, false);
            } catch (Exception) {
                return;
            }
            if (!$type->hasRealTypeSet()) {
                return;
            }
            $type = $type->getRealUnionType();
        } elseif ($type->isEmpty()) {
            return;
        }
        // for the same expression
        if (!$type->containsTruthy()) {
            RedundantCondition::emitInstance(
                $node,
                $this->code_base,
                $context,
                $is_negated ? Issue::RedundantCondition : Issue::ImpossibleCondition,
                [
                    ASTReverter::toShortString($node),
                    $type->getRealUnionType(),
                    $is_negated ? 'falsey' : 'truthy'
                ],
                static function (UnionType $type): bool {
                    return !$type->containsTruthy();
                }
            );
        } elseif (!$type->containsFalsey()) {
            RedundantCondition::emitInstance(
                $node,
                $this->code_base,
                $context,
                $this->chooseIssueForUnconditionallyTrue($is_negated, $node),
                [
                    ASTReverter::toShortString($node),
                    $type->getRealUnionType(),
                    $is_negated ? 'falsey' : 'truthy'
                ],
                static function (UnionType $type): bool {
                    return !$type->containsFalsey();
                }
            );
        }
    }

    /**
     * Returns true if $node is a chain of property/method/array accesses containing at least one
     * nullsafe access (`?->`), e.g. `$x?->prop`, `$x?->method()['key']` or `$this->prop?->method()->other`.
     */
    final protected static function isNullsafeAccessChain(Node|float|int|string $node): bool
    {
        while ($node instanceof Node) {
            switch ($node->kind) {
                case ast\AST_NULLSAFE_METHOD_CALL:
                case ast\AST_NULLSAFE_PROP:
                    return true;
                case ast\AST_METHOD_CALL:
                case ast\AST_PROP:
                case ast\AST_DIM:
                    $node = $node->children['expr'];
                    break;
                default:
                    return false;
            }
        }
        return false;
    }

    /**
     * Returns true if updateVariableWithConditionalFilter() can narrow the type of $node
     * (a variable, or a property/array access/class constant treated like a variable).
     */
    private static function isVariableLikeNode(Node $node): bool
    {
        return \in_array($node->kind, [ast\AST_VAR, ast\AST_DIM, ast\AST_PROP, ast\AST_STATIC_PROP, ast\AST_CLASS_CONST], true);
    }

    /**
     * Returns a context where the receivers of the nullsafe accesses in $node are non-null.
     *
     * This is for conditions which imply that the expression $node evaluated to a non-null value:
     * `$x?->method()` evaluates to null when `$x` is null, so `if ($x?->method())`, `if ($x?->method() === true)`,
     * `if (isset($x?->prop))`, etc. imply that `$x` is not null.
     *
     * Only the receivers are narrowed (the variable `$x` in `$x?->prop?->method()`, and `$x->prop` when it is
     * a property of a variable); nothing is inferred about the result of the expression itself.
     */
    final protected function removeNullFromNullsafeReceivers(Node $node, Context $context): Context
    {
        while (true) {
            switch ($node->kind) {
                case ast\AST_NULLSAFE_METHOD_CALL:
                case ast\AST_NULLSAFE_PROP:
                    $expr = $node->children['expr'];
                    if (!$expr instanceof Node) {
                        return $context;
                    }
                    // The receiver is non-null. removeNullFromVariable handles nullsafe accesses within the receiver.
                    return $this->removeNullFromVariable($expr, $context, true);
                case ast\AST_METHOD_CALL:
                case ast\AST_PROP:
                case ast\AST_DIM:
                    $node = $node->children['expr'];
                    if (!$node instanceof Node) {
                        return $context;
                    }
                    break;
                default:
                    return $context;
            }
        }
    }

    /**
     * Returns true if the comparison `$condition` between an expression and $expr_node being true implies
     * that the expression is not null.
     *
     * e.g. `expr === true`, `expr == 'value'`, `expr !== null` and `expr != false` imply that expr is not null,
     * while `expr === null`, `expr == 0` (null == 0) and `expr != '0'` ('0' != null) do not.
     */
    private function doesConditionImplyNonNull(BinaryCondition $condition, Node|float|int|string $expr_node): bool
    {
        if ($condition instanceof IdenticalCondition || $condition instanceof EqualsCondition) {
            if (!$expr_node instanceof Node) {
                // An int/float/string literal is never identical to null, but 0, 0.0 and '' are loosely equal to null.
                return $condition instanceof IdenticalCondition || $expr_node != null;
            }
            $type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr_node);
            if ($type->isEmpty() || $type->containsNullableOrUndefined()) {
                // Note that mixed is treated as nullable, and that reading a possibly undefined variable can yield null.
                return false;
            }
            // For `==`, falsey values such as false, 0, '' and [] are loosely equal to null.
            return $condition instanceof IdenticalCondition || !$type->containsFalsey();
        }
        if ($condition instanceof NotIdenticalCondition || $condition instanceof NotEqualsCondition) {
            if (!$expr_node instanceof Node) {
                // `expr != 0` implies expr is not null because null == 0 (this is not the case for '0')
                return $condition instanceof NotEqualsCondition && $expr_node == null;
            }
            $type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr_node);
            if ($type->isEmpty()) {
                return false;
            }
            foreach ($type->getTypeSet() as $single_type) {
                if ($single_type instanceof NullType || $single_type instanceof VoidType) {
                    continue;
                }
                // `expr != false` implies expr is not null because null == false
                if ($condition instanceof NotEqualsCondition && $single_type instanceof FalseType) {
                    continue;
                }
                return false;
            }
            return true;
        }
        return false;
    }

    /**
     * overridden in subclasses
     * @param Node|mixed $node @unused-param
     */
    protected function chooseIssueForUnconditionallyTrue(bool $is_negated, mixed $node): string
    {
        return $is_negated ? Issue::ImpossibleCondition : Issue::RedundantCondition;
    }

    final protected function removeNullFromVariable(Node $var_node, Context $context, bool $suppress_issues): Context
    {
        if (self::isNullsafeAccessChain($var_node)) {
            // e.g. `$x?->prop` is only non-null if `$x` is non-null.
            $context = $this->removeNullFromNullsafeReceivers($var_node, $context);
            if ($var_node->kind === ast\AST_NULLSAFE_PROP) {
                // Now that the receiver is known to be non-null, narrow `$x?->prop` the same way as `$x->prop`.
                $var_node = new Node(ast\AST_PROP, $var_node->flags, $var_node->children, $var_node->lineno);
            } elseif (!self::isVariableLikeNode($var_node)) {
                return $context;
            }
        }
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $type): bool {
                return $type->containsNullableOrUndefined();
            },
            function (UnionType $type) use ($var_node, $context): UnionType {
                $result = $type->nonNullableClone()->withIsPossiblyUndefined(false);
                if (!$result->isEmpty()) {
                    return $result;
                }
                $fallback = $this->getTypesFallback($var_node, $context);
                if (!$fallback) {
                    return $result;
                }
                return $fallback->nonNullableClone();
            },
            $suppress_issues,
            false
        );
    }

    final protected function removeEmptyArrayFromVariable(Node $var_node, Context $context): Context
    {
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $type): bool {
                return $type->hasArray();
            },
            static function (UnionType $type): UnionType {
                return $type->asMappedUnionType(static function (Type $type): Type {
                    return $type instanceof ArrayType ? $type->asNonFalseyType() : $type;
                });
            },
            true,
            false
        );
    }

    /**
     * Returns the type after removing all types that are empty or don't support property or array access
     * @param 1|2|3|4 $access_type ConditionVisitor::ACCESS_IS_*
     * @param bool $keep_unsupported_real_type if true, a value with real types of which none support the access is returned unchanged (the check is always false)
     */
    public static function asTypeSupportingAccess(UnionType $type, int $access_type, bool $keep_unsupported_real_type = false): UnionType
    {
        $original_type = $type;
        $type = $type->asMappedListUnionType(/** @return list<Type> */ static function (Type $type) use ($access_type): array {
            if ($access_type === ConditionVisitor::ACCESS_IS_OBJECT) {
                if (!$type->isPossiblyObject()) {
                    return [];
                }
            }
            if (!$type->isPossiblyTruthy()) {
                // causes false positives when combining types
                if ($type instanceof ArrayShapeType) {
                    // Convert array{} -> non-empty-array, null -> no types
                    // (useful guess with loops or references)
                    return UnionType::typeSetFromString('non-empty-array');
                }
                return [];
            }
            if ($type instanceof ScalarType) {
                if ($type instanceof StringType) {
                    if (\in_array($access_type, [ConditionVisitor::ACCESS_IS_OBJECT, ConditionVisitor::ACCESS_ARRAY_KEY_EXISTS, ConditionVisitor::ACCESS_STRING_DIM_SET], true)) {
                        return [];
                    }
                    if ($type instanceof LiteralStringType && $type->getValue() === '') {
                        // Can't access an offset of ''
                        return [];
                    }
                    return [$type->withIsNullable(false)];
                }
                return [];
            }
            if ($type instanceof ResourceType) {
                return [];
            }
            return [$type->asNonFalseyType()];
        });
        if (!$type->hasRealTypeSet()) {
            if ($keep_unsupported_real_type && $original_type->hasRealTypeSet() && $original_type->getRealUnionType()->containsTruthy()) {
                // None of the real types support this access, e.g. `isset($s['x'])` for a `string $s` or `isset($i[0])` for an `int $i`:
                // the check is always false. Keep the type, instead of inventing `non-empty-array|object` for a branch that is never taken
                // (which would be merged into the type of the variable after the branch).
                // (Not in a loop, where the variable may be assigned an array later in the loop body: the body is analyzed with the type from before the loop.
                // And not for a value that is only falsey, such as a `$block = null;` placeholder.)
                return $original_type;
            }
            return $type->withRealTypeSet(UnionType::typeSetFromString(ConditionVisitor::DEFAULTS_FOR_ACCESS_TYPE[$access_type]));
        }
        return $type;
    }

    /**
     * Remove empty types not supporting 0 or more levels of array/property access from the variable.
     */
    final protected function removeTypesNotSupportingAccessFromVariable(Node $var_node, Context $context, int $access_type, bool $keep_unsupported_real_type = true): Context
    {
        $keep_unsupported_real_type = $keep_unsupported_real_type && !$context->isInLoop();
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $type) use ($access_type): bool {
                return $type->hasPhpdocOrRealTypeMatchingCallback(static function (Type $type) use ($access_type): bool {
                    if ($type->isPossiblyFalsey()) {
                        return true;
                    }
                    if ($access_type === ConditionVisitor::ACCESS_IS_OBJECT) {
                        if (!$type->isPossiblyObject()) {
                            return true;
                        }
                    }
                    if ($type instanceof ResourceType) {
                        return true;
                    }
                    // TODO: Remove arrays if this is an access to a property
                    if ($type instanceof ScalarType) {
                        return !($type instanceof StringType);
                    }
                    return false;
                });
            },
            static function (UnionType $type) use ($access_type, $keep_unsupported_real_type): UnionType {
                return self::asTypeSupportingAccess($type, $access_type, $keep_unsupported_real_type);
            },
            true,
            false
        );
    }

    final protected function removeLiteralScalarFromVariable(
        Node $var_node,
        Context $context,
        float|int|string $value,
        bool $strict_equality
    ): Context {
        if (!is_int($value) && !is_string($value)) {
            return $context;
        }
        if ($strict_equality) {
            if (is_int($value)) {
                $cb = static function (Type $type) use ($value): bool {
                    return $type instanceof LiteralIntType && $type->getValue() === $value;
                };
            } else { // string
                $cb = static function (Type $type) use ($value): bool {
                    return $type instanceof LiteralStringType && $type->getValue() === $value;
                };
            }
        } else {
            // Remove loosely equal types.
            // TODO: Does this properly remove null for `$var != 0`?
            $cb = static function (Type $type) use ($value): bool {
                return $type instanceof LiteralTypeInterface && $type->getValue() == $value;
            };
        }

        // Special case: non-zero integers and non-empty strings have their own types, so check them separately.
        if ($value === 0) {
            $nonfalsey_cb = static fn ( Type $t ): bool => get_class($t) === IntType::class;
            $nonfalsey_type_class = NonZeroIntType::class;
        } elseif ($value === '') {
            $nonfalsey_cb = static fn ( Type $t ): bool => get_class($t) === StringType::class;
            $nonfalsey_type_class = NonEmptyStringType::class;
        } else {
            $nonfalsey_cb = null;
            $nonfalsey_type_class = null;
        }
        // TODO: handle int-range

        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $union_type) use ($cb, $nonfalsey_cb): bool {
                return $union_type->hasPhpdocOrRealTypeMatchingCallback($cb) ||
                    ($nonfalsey_cb && $union_type->hasPhpdocOrRealTypeMatchingCallback($nonfalsey_cb));
            },
            function (UnionType $union_type) use ($cb, $var_node, $context, $nonfalsey_cb, $nonfalsey_type_class): UnionType {
                $has_nullable = false;
                foreach ($union_type->getTypeSet() as $type) {
                    if ($cb($type)) {
                        $union_type = $union_type->withoutType($type);
                        $has_nullable = $has_nullable || $type->isNullable();
                    }
                }
                if ($nonfalsey_cb && $nonfalsey_type_class) {
                    $union_type = $union_type->asMappedUnionType(
                        static fn ( Type $t ): Type => $nonfalsey_cb($t) ? $nonfalsey_type_class::instance($t->isNullable()) : $t
                    );
                }
                if ($has_nullable) {
                    if ($union_type->isEmpty()) {
                        return NullType::instance(false)->asPHPDocUnionType();
                    }
                    return $union_type->nullableClone();
                }
                if (!$union_type->isEmpty()) {
                    return $union_type;
                }

                // repeat for the fallback
                $fallback = $this->getTypesFallback($var_node, $context);
                if (!$fallback) {
                    return $union_type;
                }
                foreach ($fallback->getTypeSet() as $type) {
                    if ($cb($type)) {
                        $fallback = $fallback->withoutType($type);
                        $has_nullable = $has_nullable || $type->isNullable();
                    }
                }
                if ($nonfalsey_cb && $nonfalsey_type_class) {
                    $fallback = $fallback->asMappedUnionType(
                        static fn ( Type $t ): Type => $nonfalsey_cb($t) ? $nonfalsey_type_class::instance($t->isNullable()) : $t
                    );
                }
                if ($has_nullable) {
                    if ($fallback->isEmpty()) {
                        return NullType::instance(false)->asPHPDocUnionType();
                    }
                    return $fallback->nullableClone();
                }
                return $fallback;
            },
            false,
            false
        );
    }

    final protected function removeFalseFromVariable(Node $var_node, Context $context): Context
    {
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $type): bool {
                return $type->containsFalse();
            },
            function (UnionType $type) use ($var_node, $context): UnionType {
                $result = $type->nonFalseClone();
                if (!$result->isEmpty()) {
                    return $result;
                }
                $fallback = $this->getTypesFallback($var_node, $context);
                if (!$fallback) {
                    return $result;
                }
                return $fallback->nonFalseClone();
            },
            false,
            false
        );
    }

    final protected function removeTrueFromVariable(Node $var_node, Context $context): Context
    {
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $type): bool {
                return $type->containsTrue();
            },
            function (UnionType $type) use ($var_node, $context): UnionType {
                $result = $type->nonTrueClone();
                if (!$result->isEmpty()) {
                    return $result;
                }
                $fallback = $this->getTypesFallback($var_node, $context);
                if (!$fallback) {
                    return $result;
                }
                return $fallback->nonTrueClone();
            },
            false,
            false
        );
    }

    /**
     * If the inferred UnionType makes $should_filter_cb return true
     * (indicating there are Types to be removed from the UnionType or altered),
     * then replace the UnionType with the modified UnionType which $filter_union_type_cb returns,
     * and update the context.
     *
     * Note: It's expected that $should_filter_cb returns false on the new UnionType of that variable.
     *
     * @param Node $var_node a node of kind ast\AST_VAR, ast\AST_PROP, or ast\AST_DIM
     * @param Closure(UnionType):bool $should_filter_cb
     * @param Closure(UnionType):UnionType $filter_union_type_cb
     */
    final protected function updateVariableWithConditionalFilter(
        Node $var_node,
        Context $context,
        Closure $should_filter_cb,
        Closure $filter_union_type_cb,
        bool $suppress_issues,
        bool $check_empty
    ): Context {
        try {
            // Get the variable we're operating on
            $variable = $this->getVariableFromScope($var_node, $context);
            if (\is_null($variable)) {
                if ($var_node->kind === ast\AST_DIM) {
                    return $this->updateDimExpressionWithConditionalFilter($var_node, $context, $should_filter_cb, $filter_union_type_cb, $suppress_issues, $check_empty);
                } elseif ($var_node->kind === ast\AST_PROP) {
                    return $this->updatePropertyExpressionWithConditionalFilter($var_node, $context, $should_filter_cb, $filter_union_type_cb, $suppress_issues);
                } elseif ($var_node->kind === ast\AST_STATIC_PROP) {
                    return $this->updateStaticPropertyExpressionWithConditionalFilter($var_node, $context, $should_filter_cb, $filter_union_type_cb, $suppress_issues);
                } elseif ($var_node->kind === ast\AST_CLASS_CONST) {
                    return $this->updateClassConstExpressionWithConditionalFilter($var_node, $context, $should_filter_cb, $filter_union_type_cb, $suppress_issues);
                }
                return $context;
            }

            $union_type = $variable->getUnionType();
            if (!$should_filter_cb($union_type)) {
                return $context;
            }

            // Make a copy of the variable
            $variable = clone($variable);

            $variable->setUnionType(
                $filter_union_type_cb($union_type)
            );

            // Overwrite the variable with its new type in this
            // scope without overwriting other scopes
            $context = $context->withScopeVariable(
                $variable
            );
        } catch (IssueException $exception) {
            if (!$suppress_issues) {
                Issue::maybeEmitInstance($this->code_base, $context, $exception->getIssueInstance());
            }
        } catch (\Exception) {
            // Swallow it
        }
        return $context;
    }

    /**
     * @param Node $node a node of kind ast\AST_DIM
     */
    final protected function updateDimExpressionWithConditionalFilter(
        Node $node,
        Context $context,
        Closure $should_filter_cb,
        Closure $filter_union_type_cb,
        bool $suppress_issues,
        bool $check_empty
    ): Context {
        $var_node = $node->children['expr'];
        if (!($var_node instanceof Node)) {
            return $context;
        }
        $var_name = self::getVarNameOfDimNode($var_node);
        if (!is_string($var_name)) {
            // TODO: Allow acting on properties
            return $context;
        }
        // For `empty($x[$k])` and `isset($x[$k])` ($suppress_issues), reading the container and the field to narrow it must not report issues:
        // the expression itself is analyzed (without those issues) separately.
        // (Discarded, not hidden: a hidden issue would still mark a suppression of it as used.)
        $was_discarding_issues = Issue::$is_discarding_issues;
        if ($suppress_issues) {
            Issue::$is_discarding_issues = true;
        }
        try {
            if ($check_empty && $var_node->kind !== ast\AST_VAR) {
                $var_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $var_node);
                if (!($var_type->hasArrayShapeTypeInstances())) {
                    return $context;
                }
            }
            // Get the type of the field we're operating on, accounting for whether the field is possibly undefined
            $old_field_type = (new UnionTypeVisitor($this->code_base, $context))->visitDim($node, true);
            if (!$should_filter_cb($old_field_type)) {
                return $context;
            }

            // Give the field an unused stub name and compute the new type
            $new_field_type = $filter_union_type_cb($old_field_type);
            if ($old_field_type->isIdenticalTo($new_field_type)) {
                return $context;
            }

            return (new AssignmentVisitor(
                $this->code_base,
                // We clone the original context to avoid affecting the original context for the elseif.
                // AssignmentVisitor modifies the provided context in place.
                //
                // There is a difference between `if (is_string($x['field']))` and `$x['field'] = remove_string_types($x['field'])` for the way the `elseif` should be analyzed.
                $context->withClonedScope(),
                $node,
                $new_field_type,
                0,
                null,
                true,
                true  // is_conditional_check: This is a type check, not an assignment
            ))->__invoke($node);
        } catch (IssueException $exception) {
            if (!$suppress_issues) {
                Issue::maybeEmitInstance($this->code_base, $context, $exception->getIssueInstance());
            }
        } catch (\Exception) {
            // Swallow it
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        return $context;
    }

    /**
     * Returns false if the type of $node or of any container of $node in a chain of dims such as `$x['a']['b']`
     * has no array types (it is unknown, mixed or an object): it may be an ArrayAccess object,
     * which a narrowed field must not turn into an array shape.
     */
    final protected function areDimContainerTypesKnown(Node $node, Context $context): bool
    {
        while (true) {
            try {
                $type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node, false);
            } catch (\Exception) {
                return false;
            }
            if (!$type->hasArray()) {
                return false;
            }
            if ($node->kind !== ast\AST_DIM) {
                return true;
            }
            $node = $node->children['expr'];
            if (!$node instanceof Node) {
                return false;
            }
        }
    }

    /**
     * Analyze an expression such as `assert(!is_null(static::CONST_NAME))`
     * and infer the effects on static::CONST_NAME in the local scope.
     *
     * @param Node $node a node of kind ast\AST_CLASS_CONST
     * @unused-param $suppress_issues
     */
    final protected function updateClassConstExpressionWithConditionalFilter(
        Node $node,
        Context $context,
        Closure $should_filter_cb,
        Closure $filter_union_type_cb,
        bool $suppress_issues
    ): Context {
        if (!self::isSelfOrStaticClassNode($node->children['class'])) {
            return $context;
        }
        $constant_name = $node->children['const'];
        if (!is_string($constant_name)) {
            return $context;
        }
        return $this->modifyClassConstantSimple(
            $node,
            static function (UnionType $type) use ($should_filter_cb, $filter_union_type_cb): UnionType {
                if (!$should_filter_cb($type)) {
                    return $type;
                }
                return $filter_union_type_cb($type);
            },
            $context
        );
    }

    /**
     * Returns true if `$node` is an `ast\Node` representing the PHP variable `$this`.
     *
     */
    public static function isThisVarNode(Node|float|int|string $node): bool
    {
        return $node instanceof Node && $node->kind === ast\AST_VAR &&
            $node->children['name'] === 'this';
    }

    /**
     * Check if a node represents self, static, or parent class reference
     */
    public static function isSelfOrStaticClassNode(Node|float|int|string $node): bool
    {
        if (!$node instanceof Node || $node->kind !== ast\AST_NAME) {
            return false;
        }
        $name = $node->children['name'] ?? null;
        return \is_string($name) && \in_array(\strtolower($name), ['self', 'static', 'parent'], true);
    }

    /**
     * Analyze an expression such as `assert(!is_int($this->prop_name))`
     * and infer the effects on $this->prop_name in the local scope.
     *
     * @param Node $node a node of kind ast\AST_PROP
     * @unused-param $suppress_issues
     */
    final protected function updatePropertyExpressionWithConditionalFilter(
        Node $node,
        Context $context,
        Closure $should_filter_cb,
        Closure $filter_union_type_cb,
        bool $suppress_issues
    ): Context {
        $property_name = $node->children['prop'];
        if (!is_string($property_name)) {
            return $context;
        }

        // Handle $this->prop using the existing optimized path
        if (self::isThisVarNode($node->children['expr'])) {
            return $this->modifyPropertyOfThisSimple(
                $node,
                static function (UnionType $type) use ($should_filter_cb, $filter_union_type_cb): UnionType {
                    if (!$should_filter_cb($type)) {
                        return $type;
                    }
                    return $filter_union_type_cb($type);
                },
                $context
            );
        }

        // Handle $variable->prop (e.g., parameter properties)
        $expr = $node->children['expr'];
        if (!($expr instanceof Node && $expr->kind === ast\AST_VAR && is_string($expr->children['name']))) {
            return $context;
        }

        $variable_name = $expr->children['name'];
        '@phan-var string $variable_name';  // Already checked above
        try {
            // Get the type of the property we're operating on
            $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
            if (!$should_filter_cb($old_property_type)) {
                return $context;
            }

            // Compute the new narrowed type
            $new_property_type = $filter_union_type_cb($old_property_type);
            if ($old_property_type->isIdenticalTo($new_property_type)) {
                return $context;
            }

            // Store the narrowed type in the context using the same mechanism as $this->property
            return $context->withVariablePropertySetToTypeByName($variable_name, $property_name, $new_property_type);
        } catch (IssueException $exception) {
            if (!$suppress_issues) {
                Issue::maybeEmitInstance($this->code_base, $context, $exception->getIssueInstance());
            }
        } catch (\Exception) {
            // Swallow it
        }
        return $context;
    }

    /**
     * Analyze an expression such as `assert(!is_int(self::$prop_name))`
     * and infer the effects on self::$prop_name in the local scope.
     *
     * @param Node $node a node of kind ast\AST_STATIC_PROP
     * @unused-param $suppress_issues
     */
    final protected function updateStaticPropertyExpressionWithConditionalFilter(
        Node $node,
        Context $context,
        Closure $should_filter_cb,
        Closure $filter_union_type_cb,
        bool $suppress_issues
    ): Context {
        if (PropertyWrites::getStaticPropertyKey($this->code_base, $context, $node) === null) {
            return $context;
        }
        return $this->modifyStaticPropertySimple(
            $node,
            static function (UnionType $type) use ($should_filter_cb, $filter_union_type_cb): UnionType {
                if (!$should_filter_cb($type)) {
                    return $type;
                }
                return $filter_union_type_cb($type);
            },
            $context
        );
    }

    final protected function updateVariableWithNewType(
        Node $var_node,
        Context $context,
        UnionType $new_union_type,
        bool $suppress_issues,
        bool $is_weak_type_assertion
    ): Context {
        if ($var_node->kind === ast\AST_PROP) {
            return $this->modifyPropertySimple($var_node, function (UnionType $old_type) use ($new_union_type, $is_weak_type_assertion): UnionType {
                if ($is_weak_type_assertion) {
                    return $this->combineTypesAfterWeakEqualityCheck($old_type, $new_union_type);
                } else {
                    return $this->combineTypesAfterStrictEqualityCheck($old_type, $new_union_type);
                }
            }, $context);
        }
        if ($var_node->kind === ast\AST_STATIC_PROP) {
            return $this->modifyStaticPropertySimple($var_node, function (UnionType $old_type) use ($new_union_type, $is_weak_type_assertion): UnionType {
                if ($is_weak_type_assertion) {
                    return $this->combineTypesAfterWeakEqualityCheck($old_type, $new_union_type);
                } else {
                    return $this->combineTypesAfterStrictEqualityCheck($old_type, $new_union_type);
                }
            }, $context);
        }
        if ($var_node->kind === ast\AST_CLASS_CONST) {
            return $this->modifyClassConstantSimple($var_node, function (UnionType $old_type) use ($new_union_type, $is_weak_type_assertion): UnionType {
                if ($is_weak_type_assertion) {
                    return $this->combineTypesAfterWeakEqualityCheck($old_type, $new_union_type);
                } else {
                    return $this->combineTypesAfterStrictEqualityCheck($old_type, $new_union_type);
                }
            }, $context);
        }
        // TODO: Support ast\AST_DIM
        try {
            // Get the variable we're operating on
            $variable = $this->getVariableFromScope($var_node, $context);
            if (\is_null($variable)) {
                return $context;
            }

            // Make a copy of the variable
            $variable = clone($variable);

            if ($is_weak_type_assertion) {
                $new_variable_type = $this->combineTypesAfterWeakEqualityCheck($variable->getUnionType(), $new_union_type);
            } else {
                $new_variable_type = $this->combineTypesAfterStrictEqualityCheck($variable->getUnionType(), $new_union_type);
            }
            $variable->setUnionType($new_variable_type);

            // Overwrite the variable with its new type in this
            // scope without overwriting other scopes
            $context = $context->withScopeVariable(
                $variable
            );
        } catch (IssueException $exception) {
            if (!$suppress_issues) {
                Issue::maybeEmitInstance($this->code_base, $context, $exception->getIssueInstance());
            }
        } catch (\Exception) {
            // Swallow it
        }
        return $context;
    }

    protected function combineTypesAfterWeakEqualityCheck(UnionType $old_union_type, UnionType $new_union_type): UnionType
    {
        // TODO: Be more precise about these checks - e.g. forbid anything such as stdClass == false in the new type
        if (!$old_union_type->hasRealTypeSet()) {
            // This is a weak check of equality. We aren't sure of the real types
            return $new_union_type->eraseRealTypeSet();
        }
        if (!$new_union_type->hasRealTypeSet()) {
            return $new_union_type->withRealTypeSet($old_union_type->getRealTypeSet());
        }
        $new_real_union_type = $new_union_type->getRealUnionType();
        $combined_real_types = [];
        foreach ($old_union_type->getRealTypeSet() as $type) {
            if (!$type->asPHPDocUnionType()->hasAnyWeakTypeOverlap($new_real_union_type, $this->code_base)) {
                continue;
            }
            // TODO: Implement Type->canWeakCastToUnionType?
            if ($type->isPossiblyFalsey() && !$new_real_union_type->containsFalsey()) {
                if ($type->isAlwaysFalsey()) {
                    continue;
                }
                // e.g. if asserting ?stdClass == true, then remove null
                $type = $type->asNonFalseyType();
            } elseif ($type->isPossiblyTruthy() && !$new_real_union_type->containsTruthy()) {
                if ($type->isAlwaysTruthy()) {
                    continue;
                }
                // e.g. if asserting ?stdClass == false, then remove stdClass and leave null
                $type = $type->asNonTruthyType();
            }
            if ($type instanceof LiteralTypeInterface) {
                // If this is a literal type, we only want types that could possibly be loosely equal to this
                foreach ($new_real_union_type->getTypeSet() as $other_type) {
                    if (!$other_type instanceof LiteralTypeInterface || $type->getValue() == $other_type->getValue()) {
                        $combined_real_types[] = $type;
                        continue 2;
                    }
                }
                continue;
            }
            $combined_real_types[] = $type;
        }
        if ($combined_real_types) {
            return $new_union_type->withRealTypeSet($combined_real_types);
        }
        if (self::isImpossibleNullOrFalse($old_union_type, $new_union_type, true)) {
            return $old_union_type;
        }
        return $new_union_type;
    }

    protected function combineTypesAfterStrictEqualityCheck(UnionType $old_union_type, UnionType $new_union_type): UnionType
    {
        // TODO: Be more precise about these checks - e.g. forbid anything such as stdClass == false in the new type
        if (!$new_union_type->hasRealTypeSet()) {
            return $new_union_type->withRealTypeSet($old_union_type->getRealTypeSet());
        }
        if (self::isImpossibleNullOrFalse($old_union_type, $new_union_type, false)) {
            // (checked first: the checks below accept the literal 0 of a real int for `=== false`)
            return $old_union_type;
        }
        $new_real_union_type = $new_union_type->getRealUnionType();
        $combined_real_types = [];
        foreach ($old_union_type->getRealTypeSet() as $type) {
            if ($type->isPossiblyFalsey() && !$new_real_union_type->containsFalsey()) {
                if ($type->isAlwaysFalsey()) {
                    continue;
                }
                // e.g. if asserting ?stdClass == true, then remove null
                $type = $type->asNonFalseyType();
            } elseif ($type->isPossiblyTruthy() && !$new_real_union_type->containsTruthy()) {
                if ($type->isAlwaysTruthy()) {
                    continue;
                }
                // e.g. if asserting ?stdClass == false, then remove stdClass and leave null
                $type = $type->asNonTruthyType();
            }
            if (!$type->asPHPDocUnionType()->canCastToDeclaredType($this->code_base, $this->context, $new_real_union_type)) {
                continue;
            }
            $combined_real_types[] = $type;
        }
        if ($combined_real_types) {
            return $new_union_type->withRealTypeSet($combined_real_types);
        }
        return $new_union_type;
    }

    /**
     * True for `$x === null` (or `=== false`, `== null`, `!isset($x)`, `is_null($x)`) when $x is defined and its real type cannot be that value.
     * That branch cannot be taken, and $x keeps its type there
     * (instead of null, which would widen the type of $x after the branches merge).
     * Types only known from phpdoc may be wrong, and are still narrowed.
     */
    private static function isImpossibleNullOrFalse(UnionType $old_union_type, UnionType $new_union_type, bool $is_weak): bool
    {
        if (!$old_union_type->hasRealTypeSet() || $old_union_type->isPossiblyUndefined()) {
            return false;
        }
        $real_union_type = $old_union_type->getRealUnionType();
        if ($new_union_type->isNull()) {
            return $is_weak ? !$real_union_type->containsFalsey() : !$real_union_type->containsNullable();
        }
        if ($new_union_type->isType(FalseType::instance(false))) {
            return $is_weak ? !$real_union_type->containsFalsey() : !$real_union_type->hasTypeMatchingCallback(
                static fn(Type $type): bool => $type->isPossiblyFalse() && !$type instanceof TrueType
            );
        }
        return false;
    }

    /**
     * @return Context - Context after inferring type from an expression such as `if ($x === 'literal')`
     */
    final public function updateVariableToBeIdentical(
        Node $var_node,
        Node|float|int|string $expr,
        ?Context $context = null
    ): Context {
        $context ??= $this->context;
        try {
            $expr_type = UnionTypeVisitor::unionTypeFromLiteralOrConstant($this->code_base, $context, $expr);
            if (!$expr_type) {
                return $context;
            }
        } catch (\Exception) {
            return $context;
        }
        return $this->updateVariableWithNewType($var_node, $context, $expr_type, true, false);
    }

    /**
     * @return Context - Context after inferring type from an expression such as `if ($x == true)`
     */
    final public function updateVariableToBeEqual(
        Node $var_node,
        Node|float|int|string $expr,
        ?Context $context = null
    ): Context {
        $context ??= $this->context;
        try {
            $expr_type = UnionTypeVisitor::unionTypeFromLiteralOrConstant($this->code_base, $context, $expr);
            if (!$expr_type) {
                return $context;
            }
        } catch (\Exception) {
            return $context;
        }
        return $this->updateVariableWithNewType($var_node, $context, $expr_type, true, true);
    }

    /**
     * @param Node $var_node
     * @param Node|int|float|string $expr
     * @param int $flags (e.g. \ast\flags\BINARY_IS_SMALLER)
     * @return Context - Context after inferring type from a comparison expression involving a variable such as `if ($x > 0)`
     */
    final public function updateVariableToBeCompared(
        Node $var_node,
        Node|float|int|string $expr,
        int $flags
    ): Context {
        $context = $this->context;
        $var_name = $var_node->children['name'] ?? null;
        // Don't analyze variables such as $$a
        if (\is_string($var_name)) {
            try {
                $expr_type = UnionTypeVisitor::unionTypeFromLiteralOrConstant($this->code_base, $context, $expr);
                if (!$expr_type) {
                    return $context;
                }
                $expr_value = $expr_type->asSingleScalarValueOrNullOrSelf();
                if (\is_object($expr_value)) {
                    return $context;
                }
                // Get the variable we're operating on
                $variable = $this->getVariableFromScope($var_node, $context);
                if (\is_null($variable)) {
                    return $context;
                }

                // Make a copy of the variable
                $variable = clone($variable);

                // TODO: Filter out nullable types
                $union_type = $variable->getUnionType()->makeFromFilter(static function (Type $type) use ($expr_value, $flags): bool {
                    return $type->canSatisfyComparison($expr_value, $flags);
                });
                if ($union_type->containsNullable()) {
                    if (!Type::performComparison(null, $expr_value, $flags)) {
                        // E.g. $x > 0 will remove the type null.
                        $union_type = $union_type->nonNullableClone();
                    }
                }
                if ($union_type->hasPhpdocOrRealTypeMatchingCallback(static function (Type $type): bool {
                    return \get_class($type) === IntType::class;
                })) {
                    if (!Type::performComparison(0, $expr_value, $flags)) {
                        // E.g. $x > 0 will convert int to positive-int
                        if ($flags === ast\flags\BINARY_IS_GREATER || $flags === ast\flags\BINARY_IS_GREATER_OR_EQUAL) {
                            $new_int_type_class = Type\PositiveIntType::class;
                        } else {
                            $new_int_type_class = Type\NegativeIntType::class;
                        }
                        $union_type = $union_type->asMappedUnionType(static function (Type $type) use ($new_int_type_class): Type {
                            if (\get_class($type) === IntType::class) {
                                return $new_int_type_class::instance($type->isNullable());
                            }
                            return $type;
                        });
                    }
                }
                // TODO: handle int-range
                // TODO: `$x > ''` should infer non-empty string
                $variable->setUnionType($union_type);

                // Overwrite the variable with its new type in this
                // scope without overwriting other scopes
                $context = $context->withScopeVariable(
                    $variable
                );
                return $context;
            } catch (\Exception) {
                // Swallow it (E.g. IssueException for undefined variable)
            }
        }
        return $context;
    }

    /**
     * @param Node $var_node a node of type ast\AST_VAR, ast\AST_DIM (planned), or ast\AST_PROP
     * @param Node|int|float|string $expr
     * @return Context - Context after inferring type from an expression such as `if ($x !== 'literal')`
     */
    final public function updateVariableToBeNotIdentical(
        Node $var_node,
        Node|float|int|string $expr,
        ?Context $context = null
    ): Context {
        $context ??= $this->context;
        try {
            if ($expr instanceof Node) {
                $value = (new ContextNode($this->code_base, $context, $expr))->getEquivalentPHPValueForControlFlowAnalysis();
                if ($value instanceof Node) {
                    return $context;
                }
                if (\is_int($value) || \is_string($value)) {
                    return $this->removeLiteralScalarFromVariable($var_node, $context, $value, true);
                }
                if ($value === false) {
                    return $this->removeFalseFromVariable($var_node, $context);
                } elseif ($value === true) {
                    return $this->removeTrueFromVariable($var_node, $context);
                } elseif ($value === null) {
                    return $this->removeNullFromVariable($var_node, $context, false);
                } elseif ($value === []) {
                    return $this->removeEmptyArrayFromVariable($var_node, $context);
                }
            } else {
                return $this->removeLiteralScalarFromVariable($var_node, $context, $expr, true);
            }
        } catch (\Exception) {
            // Swallow it (E.g. IssueException for undefined variable)
        }
        return $context;
    }

    /**
     * @return Context - Context after inferring type from an expression such as `if ($x != 'literal')`
     * @suppress PhanSuspiciousTruthyCondition, PhanSuspiciousTruthyString didn't implement special handling of `if ($x != [...])`
     */
    final public function updateVariableToBeNotEqual(
        Node $var_node,
        Node|float|int|string $expr,
        ?Context $context = null
    ): Context {
        $context ??= $this->context;

        $var_name = $var_node->children['name'] ?? null;
        // http://php.net/manual/en/types.comparisons.php#types.comparisions-loose @phan-suppress-current-line PhanPluginPossibleTypoComment, UnusedSuppression
        if (\is_string($var_name)) {
            try {
                if ($expr instanceof Node) {
                    $expr = (new ContextNode($this->code_base, $context, $expr))->getEquivalentPHPValueForControlFlowAnalysis();
                    if ($expr instanceof Node) {
                        return $context;
                    }
                    if ($expr === false || $expr === null) {
                        return $this->removeFalseyFromVariable($var_node, $context, false);
                    } elseif ($expr === true) {
                        return $this->removeTrueFromVariable($var_node, $context);
                    } elseif ($expr === []) {
                        return $this->removeEmptyArrayFromVariable($var_node, $context);
                    }
                }
                if ($expr == false) {
                    if ($expr == null) {
                        // Note, this needs to be done before removing literal types, so we don't emit spurious issues
                        // if all falsey types are literal and have already been removed.
                        $context =  $this->removeFalseyFromVariable($var_node, $context, true);
                    } else {
                        $context =  $this->removeFalseFromVariable( $var_node, $context );
                    }
                } elseif ($expr == true) {  // e.g. 1, "1", -1
                    $context =  $this->removeTrueFromVariable($var_node, $context);
                }
                // Remove all of the types which are loosely equal
                if (is_int($expr) || is_string($expr)) {
                    $context = $this->removeLiteralScalarFromVariable($var_node, $context, $expr, false);
                }
            } catch (\Exception) {
                // Swallow it (E.g. IssueException for undefined variable)
            }
        }
        return $context;
    }

    /**
     * @return Context - Context after inferring type from the negation of a condition such as `if ($x !== false)`
     */
    public function analyzeAndUpdateToBeIdentical(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        return $this->analyzeBinaryConditionPattern(
            $left,
            $right,
            new IdenticalCondition()
        );
    }

    /**
     * @return Context - Context after inferring type from the negation of a condition such as `if ($x != false)`
     */
    public function analyzeAndUpdateToBeEqual(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        return $this->analyzeBinaryConditionPattern(
            $left,
            $right,
            new EqualsCondition()
        );
    }

    /**
     * @return Context - Context after inferring type from an expression such as `if ($x !== false)`
     */
    public function analyzeAndUpdateToBeNotIdentical(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        return $this->analyzeBinaryConditionPattern(
            $left,
            $right,
            new NotIdenticalCondition()
        );
    }

    protected function analyzeBinaryConditionPattern(Node|float|int|string $left, Node|float|int|string $right, BinaryCondition $condition): Context
    {
        // Whatever the result of the comparison is, both operands were evaluated.
        if ($left instanceof Node) {
            $this->defineVariablesSetByCallOperand($left, $right);
        }
        if ($right instanceof Node) {
            $this->defineVariablesSetByCallOperand($right, $left);
        }
        if ($left instanceof Node) {
            $result = $this->analyzeBinaryConditionSide($left, $right, $condition);
            if ($result !== null) {
                return $result;
            }
        }
        if ($right instanceof Node) {
            $result = $this->analyzeBinaryConditionSide($right, $left, $condition->withFlippedOperands());
            if ($result !== null) {
                return $result;
            }
        }
        return $this->context;
    }

    /**
     * Analyzes a call that is an operand of a comparison in a condition, when an argument of the call is a variable
     * that is not known to be defined: the call may define it by reference (`preg_match($re, $s, $matches) !== 0`).
     *
     * A call that is the condition itself is analyzed by visitCall(). This is for the call in `$a && call($v) !== 0 && $v`:
     * `$a && call($v) !== 0` was analyzed as an expression in which the call may not happen, so that `$v` is possibly undefined,
     * and the call did happen when the comparison has a result.
     * (Other calls are not analyzed again: they were, and what is inferred from them is not lost)
     */
    private function defineVariablesSetByCallOperand(Node $node, Node|float|int|string $other_operand): void
    {
        if (ConditionVisitor::isInRecursiveConditionalAnalysis()) {
            // `$ok = call($v) !== 0; unset($v); if ($ok) {}`: the call does not happen again where the stored condition is used.
            return;
        }
        switch ($node->kind) {
            case ast\AST_CALL:
            case ast\AST_METHOD_CALL:
            case ast\AST_STATIC_CALL:
                break;
            default:
                // (Not `$a?->method($v)`, which may not be called)
                return;
        }
        $args = $node->children['args'];
        if ($args->kind !== ast\AST_ARG_LIST) {
            // `call(...)`
            return;
        }
        if (self::isAfterNullsafeAccess($node)) {
            // `$a?->b->method($v)` and `$a?->b()::method($v)` may not be called either.
            return;
        }
        if (self::containsAssignment($node) || ($other_operand instanceof Node && self::containsAssignment($other_operand))) {
            // Analyzing the call again would assign again, after the other operand was evaluated (`f($s = 'x', $m) !== g($s = [])`),
            // or would undo what the other operand assigned (`f($m) !== g($m = [])`).
            return;
        }
        $scope = $this->context->getScope();
        // The variables that are arguments and that are not known to be defined, with the position or the name of the argument
        $candidates = [];
        foreach ($args->children as $i => $arg) {
            $key = $i;
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                $key = (string)$arg->children['name'];
                $arg = $arg->children['expr'];
            }
            if (!($arg instanceof Node)) {
                continue;
            }
            if ($arg->kind !== ast\AST_VAR) {
                continue;
            }
            $name = $arg->children['name'];
            if (!\is_string($name)) {
                continue;
            }
            if (!$scope->hasVariableWithName($name) || $scope->getVariableByName($name)->getUnionType()->isPossiblyUndefined()) {
                $candidates[$key] = $name;
            }
        }
        if (!$candidates) {
            return;
        }
        // The ones that are passed by reference
        $names = $this->namesOfArgumentsPassedByReference($node, $candidates);
        if (!$names) {
            return;
        }
        $context = $this->context;
        foreach ($names as $name) {
            if (!$scope->hasVariableWithName($name)) {
                continue;
            }
            // The type that the variable has when it is defined is the one of this call, where it may not have happened,
            // or of an earlier assignment. (Left as possibly undefined, it would be nullable after the call)
            $variable = clone($scope->getVariableByName($name));
            $variable->setUnionType($variable->getUnionType()->withIsPossiblyUndefined(false));
            $context = $context->withScopeVariable($variable);
        }
        $this->context = (new BlockAnalysisVisitor($this->code_base, $context))->__invoke($node);
    }

    /**
     * @param Node $node a call of a function or a method
     * @param array<int|string,string> $candidates names of variables that are arguments, by the position or the name of the argument
     * @return list<string> the ones that every function or method that may be called takes by reference.
     * Empty if what is called is not known.
     */
    private function namesOfArgumentsPassedByReference(Node $node, array $candidates): array
    {
        try {
            $context_node = new ContextNode($this->code_base, $this->context, $node->kind === ast\AST_CALL ? $node->children['expr'] : $node);
            if ($node->kind === ast\AST_CALL) {
                $functions = [];
                foreach ($context_node->getFunctionFromNode() as $function) {
                    $functions[] = $function;
                }
            } else {
                $method_name = $node->children['method'];
                if (!\is_string($method_name)) {
                    return [];
                }
                $functions = $context_node->getMethodList($method_name, $node->kind === ast\AST_STATIC_CALL, true);
            }
        } catch (Exception) {
            return [];
        }
        if (!$functions) {
            return [];
        }
        $names = [];
        foreach ($candidates as $key => $name) {
            foreach ($functions as $function) {
                $parameter = null;
                if (\is_int($key)) {
                    $parameter = $function->getParameterForCaller($key);
                } else {
                    foreach ($function->getParameterList() as $candidate_parameter) {
                        if ($candidate_parameter->getName() === $key) {
                            $parameter = $candidate_parameter;
                            break;
                        }
                    }
                }
                if (!$parameter || !$parameter->isPassByReference()) {
                    continue 2;
                }
            }
            $names[] = $name;
        }
        return $names;
    }

    /**
     * @return bool whether a `?->` comes before this call in its chain, also through `::`: PHP skips the rest of the chain when it is null.
     */
    private static function isAfterNullsafeAccess(Node $node): bool
    {
        while (true) {
            switch ($node->kind) {
                case ast\AST_NULLSAFE_METHOD_CALL:
                case ast\AST_NULLSAFE_PROP:
                    return true;
                case ast\AST_METHOD_CALL:
                case ast\AST_PROP:
                case ast\AST_DIM:
                    $node = $node->children['expr'];
                    break;
                case ast\AST_STATIC_CALL:
                case ast\AST_STATIC_PROP:
                case ast\AST_CLASS_CONST:
                    $node = $node->children['class'];
                    break;
                default:
                    return false;
            }
            if (!($node instanceof Node)) {
                return false;
            }
        }
    }

    /**
     * @return bool whether evaluating $node assigns to something: `$a = 1`, `$a .= 'x'`, `$a++`
     * (not in a closure, which is not called by evaluating $node)
     */
    private static function containsAssignment(Node $node): bool
    {
        switch ($node->kind) {
            case ast\AST_ASSIGN:
            case ast\AST_ASSIGN_OP:
            case ast\AST_ASSIGN_REF:
            case ast\AST_PRE_INC:
            case ast\AST_PRE_DEC:
            case ast\AST_POST_INC:
            case ast\AST_POST_DEC:
                return true;
            case ast\AST_CLOSURE:
            case ast\AST_ARROW_FUNC:
                return false;
        }
        foreach ($node->children as $child) {
            if ($child instanceof Node && self::containsAssignment($child)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param BinaryCondition $condition
     * @suppress PhanPartialTypeMismatchArgument
     */
    private function analyzeBinaryConditionSide(Node $var_node, Node|float|int|string $expr_node, BinaryCondition $condition): ?Context
    {
        if (self::isNullsafeAccessChain($var_node) && $this->doesConditionImplyNonNull($condition, $expr_node)) {
            // e.g. `$x?->method() === true` implies that `$x` is not null.
            return $this->removeNullFromNullsafeReceivers($var_node, $this->context);
        }
        $static_property_key = $var_node->kind === ast\AST_STATIC_PROP
            ? PropertyWrites::getStaticPropertyKey($this->code_base, $this->context, $var_node)
            : null;
        '@phan-var ConditionVisitorUtil|ConditionVisitorInterface $this';
        $kind = $var_node->kind;
        if ($kind === ast\AST_VAR || $kind === ast\AST_DIM) {
            return $condition->analyzeVar($this, $var_node, $expr_node);
        }
        if ($kind === ast\AST_PROP) {
            $expr = $var_node->children['expr'];
            if (is_string($var_node->children['prop'])) {
                // Handle $this->prop
                if (self::isThisVarNode($expr)) {
                    return $condition->analyzeVar($this, $var_node, $expr_node);
                }
                // Handle $variable->prop where $variable is a local variable/parameter
                // This enables type narrowing for cases like: if (null !== $param->property)
                if ($expr instanceof Node && $expr->kind === ast\AST_VAR && is_string($expr->children['name'])) {
                    return $condition->analyzeVar($this, $var_node, $expr_node);
                }
            }
            return null;
        }
        if ($kind === ast\AST_STATIC_PROP) {
            if ($static_property_key !== null) {
                return $condition->analyzeVar($this, $var_node, $expr_node);
            }
            return null;
        }
        if ($kind === ast\AST_CLASS_CONST) {
            if (self::isSelfOrStaticClassNode($var_node->children['class']) && is_string($var_node->children['const'])) {
                return $condition->analyzeVar($this, $var_node, $expr_node);
            }
            return null;
        }
        if ($kind === ast\AST_CALL) {
            $name = $var_node->children['expr']->children['name'] ?? null;
            if (\is_string($name)) {
                $name = \strtolower($name);
                if ($name === 'get_class') {
                    $arg = $var_node->children['args']->children[0] ?? null;
                    if (!\is_null($arg)) {
                        return $condition->analyzeClassCheck($this, $arg, $expr_node);
                    }
                }
                return $condition->analyzeCall($this, $var_node, $expr_node);
            }
        }
        $tmp = $var_node;
        while (\in_array($kind, [ast\AST_ASSIGN, ast\AST_ASSIGN_OP, ast\AST_ASSIGN_REF], true)) {
            $var = $tmp->children['var'] ?? null;
            if (!$var instanceof Node) {
                break;
            }
            $kind = $var->kind;
            if ($kind === ast\AST_VAR) {
                // @phan-suppress-next-line PhanPossiblyUndeclaredPropertyOfClass
                $this->context = (new BlockAnalysisVisitor($this->code_base, $this->context))->__invoke($tmp);
                return $condition->analyzeVar($this, $var, $expr_node);
            }
            $tmp = $var;
        }
        // analyze `if (($a = $b) == true)` (etc.) but not `if ((list($x) = expr) == true)`
        // The latter is really a check on expr, not on an array.
        if (($tmp === $var_node || $tmp->kind !== ast\AST_ARRAY) &&
                ParseVisitor::isConstExpr($expr_node, ParseVisitor::CONSTANT_EXPRESSION_FORBID_NEW_EXPRESSION)) {
            return $condition->analyzeComplexCondition($this, $tmp, $expr_node);
        }
        return null;
    }

    /**
     * Returns a context where the variable for $object_node has the class found in $expr_node
     */
    public function analyzeClassAssertion(Node|float|int|string $object_node, Node|bool|float|int|string $expr_node): ?Context
    {
        if (!($object_node instanceof Node)) {
            return null;
        }
        if ($expr_node instanceof Node) {
            $expr_value = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr_node)->asSingleScalarValueOrNull();
        } else {
            $expr_value = $expr_node;
        }
        if (!is_string($expr_value)) {
            $expr_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $expr_node);
            if (!$expr_type->canCastToUnionType(UnionType::fromFullyQualifiedPHPDocString('string|false'), $this->code_base)) {
                Issue::maybeEmit(
                    $this->code_base,
                    $this->context,
                    Issue::TypeComparisonToInvalidClassType,
                    $this->context->getLineNumberStart(),
                    $expr_type,
                    'false|string'
                );
            }
            // TODO: Could warn about invalid assertions
            return null;
        }
        $fqsen_string = '\\' . $expr_value;
        try {
            $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($fqsen_string);
        } catch (FQSENException) {
            Issue::maybeEmit(
                $this->code_base,
                $this->context,
                Issue::TypeComparisonToInvalidClass,
                $this->context->getLineNumberStart(),
                StringUtil::encodeValue($expr_value)
            );

            return null;
        }
        $expr_type = \is_string($expr_node) ? $fqsen->asType()->asRealUnionType() : $fqsen->asType()->asPHPDocUnionType();

        $var_name = $object_node->children['name'] ?? null;
        // Don't analyze variables such as $$a
        if (!\is_string($var_name)) {
            return null;
        }
        try {
            // Get the variable we're operating on
            $variable = $this->getVariableFromScope($object_node, $this->context);
            if (\is_null($variable)) {
                return null;
            }
            // Make a copy of the variable
            $variable = clone($variable);

            $variable->setUnionType($expr_type);

            // Overwrite the variable with its new type in this
            // scope without overwriting other scopes
            return $this->context->withScopeVariable(
                $variable
            );
        } catch (\Exception) {
            // Swallow it (E.g. IssueException for undefined variable)
        }
        return null;
    }

    /**
     * @return Context - Context after inferring type from an expression such as `if ($x == 'literal')`
     */
    public function analyzeAndUpdateToBeNotEqual(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        return $this->analyzeBinaryConditionPattern(
            $left,
            $right,
            new NotEqualsCondition()
        );
    }

    /**
     * @return Context - Context after inferring type from a comparison expression such as `if ($x['field'] > 0)`
     */
    protected function analyzeAndUpdateToBeCompared(Node|float|int|string $left, Node|float|int|string $right, int $flags): Context
    {
        return $this->analyzeBinaryConditionPattern(
            $left,
            $right,
            new ComparisonCondition($flags)
        );
    }


    /**
     * @return ?Variable - Returns null if the variable is undeclared and ignore_undeclared_variables_in_global_scope applies.
     *                     or if assertions won't be applied?
     * @throws IssueException if variable is undeclared and not ignored.
     * @see UnionTypeVisitor::visitVar()
     */
    final public function getVariableFromScope(Node $var_node, Context $context): ?Variable
    {
        if ($var_node->kind !== ast\AST_VAR) {
            return null;
        }
        $var_name_node = $var_node->children['name'] ?? null;

        if ($var_name_node instanceof Node) {
            // This is nonsense. Give up, but check if it's a type other than int/string.
            // (e.g. to catch typos such as $$this->foo = bar;)
            $name_node_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $var_name_node, true);
            static $int_or_string_type;
            if ($int_or_string_type === null) {
                $int_or_string_type = UnionType::fromFullyQualifiedPHPDocString('?int|?string');
            }
            if (!$name_node_type->canCastToUnionType($int_or_string_type, $this->code_base)) {
                Issue::maybeEmit($this->code_base, $context, Issue::TypeSuspiciousIndirectVariable, $var_name_node->lineno ?? 0, (string)$name_node_type);
            }

            return null;
        }

        $variable_name = (string)$var_name_node;

        if (!$context->getScope()->hasVariableWithName($variable_name)) {
            // Handle hardcoded variables: superglobals work in any scope, $argv/$argc only in global scope.
            $is_in_global_scope = $context->isInGlobalScope();
            $new_type = Variable::getUnionTypeOfHardcodedVariableInScopeWithName($variable_name, $is_in_global_scope);
            if (!$new_type) {
                // e.g. extract($array) with keys Phan doesn't know may have defined this variable.
                $new_type = $context->getTypeOfPossiblyUnknownVariable($variable_name)?->withIsPossiblyUndefined(false);
            }
            if ($new_type) {
                $variable = new Variable(
                    $context->withLineNumberStart($var_node->lineno),
                    $variable_name,
                    $new_type,
                    0
                );
                $context->addScopeVariable($variable);
                return $variable;
            }
            if ($variable_name === 'this' && Variable::isThisPossiblyBoundLater($this->code_base, $context)) {
                // e.g. `if ($this instanceof X)` in a closure that Closure::call() may bind later: not reported, and no variable is created
                return null;
            }
            // Skip undeclared variable errors when recursively analyzing stored conditional expressions.
            // This prevents false positives when re-analyzing expressions from a different scope.
            // See issue #5269 for a similar fix in ConditionVisitor::checkVariablesDefined().
            if (ConditionVisitor::isInRecursiveConditionalAnalysis()) {
                // Return null to prevent creating a variable with incorrect scope/type
                return null;
            }
            if (!($var_node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF)) {
                if ($is_in_global_scope) {
                    if (!Config::getValue('ignore_undeclared_variables_in_global_scope')) {
                        Issue::maybeEmitWithParameters(
                            $this->code_base,
                            $context,
                            Variable::chooseIssueForUndeclaredVariable($context, $variable_name),
                            $var_node->lineno,
                            [$variable_name],
                            IssueFixSuggester::suggestVariableTypoFix($this->code_base, $context, $variable_name)
                        );
                    }
                } else {
                    throw new IssueException(
                        Issue::fromType(Variable::chooseIssueForUndeclaredVariable($context, $variable_name))(
                            $context->getFile(),
                            $var_node->lineno,
                            [$variable_name],
                            IssueFixSuggester::suggestVariableTypoFix($this->code_base, $context, $variable_name)
                        )
                    );
                }
            }
            $variable = new Variable(
                $context,
                $variable_name,
                UnionType::empty(),
                0
            );
            $context->addScopeVariable($variable);
            return $variable;
        }
        $variable = $context->getScope()->getVariableByName(
            $variable_name
        );
        if (($var_node->flags & PhanAnnotationAdder::FLAG_IGNORE_UNDEF) && LoopCarriedVariables::isSeedType($variable->getUnionType())) {
            // A variable that the loop assigns, which is not assigned yet on this path (see LoopCarriedVariables):
            // `isset($x)`, `empty($x)` or `$x ?? ...` in a condition treats it like a variable that does not exist (above).
            $variable = new Variable(
                $context,
                $variable_name,
                UnionType::empty(),
                0
            );
            $context->addScopeVariable($variable);
        }
        return $variable;
    }

    /**
     * Returns the lowercase name of the global function that a call of kind ast\AST_CALL calls,
     * or null if it may call a function of a namespace instead (e.g. `in_array()` in a namespace that declares its own `in_array()`,
     * or `in_array()` with `use function Foo\in_array;`). This is for the functions that the condition visitors treat specially.
     */
    public static function getGlobalFunctionName(Node $node, Context $context, CodeBase $code_base): ?string
    {
        $expr = $node->children['expr'];
        if (!$expr instanceof Node || $expr->kind !== ast\AST_NAME) {
            return null;
        }
        $name = $expr->children['name'];
        if (!\is_string($name)) {
            return null;
        }
        $namespace = \ltrim($context->getNamespace(), '\\');
        $flags = $expr->flags;
        if ($flags & ast\flags\NAME_RELATIVE) {
            // `namespace\foo()`
            return $namespace === '' && !\str_contains($name, '\\') ? \strtolower($name) : null;
        }
        if ($flags & ast\flags\NAME_NOT_FQ) {
            if (\str_contains($name, '\\')) {
                // A qualified name, relative to the namespace or to an imported namespace
                return null;
            }
            if ($context->hasNamespaceMapFor(ast\flags\USE_FUNCTION, $name)) {
                $fqsen = $context->getNamespaceMapFor(ast\flags\USE_FUNCTION, $name);
                if (\ltrim($fqsen->getNamespace(), '\\') !== '') {
                    return null;
                }
                return \strtolower($fqsen->getName());
            }
            if ($namespace !== '') {
                try {
                    if ($code_base->hasFunctionWithFQSEN(FullyQualifiedFunctionName::make($namespace, $name))) {
                        return null;
                    }
                } catch (FQSENException) {
                    return null;
                }
            }
            return \strtolower($name);
        }
        $name = \ltrim($name, '\\');
        return \str_contains($name, '\\') ? null : \strtolower($name);
    }

    /**
     * Fetches the function name. Does not check for function uses or namespaces.
     *
     * TODO: Check for function uses
     * @param Node $node a node of kind ast\AST_CALL
     * @return ?string (null if function name could not be found)
     */
    final public static function getFunctionName(Node $node): ?string
    {
        $expr = $node->children['expr'];
        if (!($expr instanceof Node)) {
            return null;
        }
        $raw_function_name = $expr->children['name'] ?? null;
        if (!\is_string($raw_function_name)) {
            return null;
        }
        return $raw_function_name;
    }

    /**
     * Generate a union type by excluding matching types in $excluded_type from $affected_type
     */
    public static function excludeMatchingTypes(CodeBase $code_base, UnionType $affected_type, UnionType $excluded_type): UnionType
    {
        if ($affected_type->isEmpty() || $excluded_type->isEmpty()) {
            return $affected_type;
        }

        foreach ($excluded_type->getTypeSet() as $type) {
            if ($type instanceof NullType) {
                $affected_type = $affected_type->nonNullableClone();
            } elseif ($type instanceof FalseType) {
                $affected_type = $affected_type->nonFalseClone();
            } elseif ($type instanceof TrueType) {
                $affected_type = $affected_type->nonTrueClone();
            } elseif ($type->hasObjectWithKnownFQSEN()) {
                // As for `!($x instanceof C)`: only the types that are C or a subclass of C are excluded.
                // (`object` or an interface can be cast to C, but a value of that type may be something else)
                if ($type->isNullable()) {
                    $affected_type = $affected_type->nonNullableClone();
                }
                $affected_type = $affected_type->withoutSubclassesOf($code_base, $type->withIsNullable(false));
            } else {
                continue;
            }
            // TODO: Do a better job handling LiteralStringType and LiteralIntType
            $excluded_type = $excluded_type->withoutType($type);
        }
        if ($excluded_type->isEmpty()) {
            return $affected_type;
        }
        // Only the types that are subtypes of an excluded type are removed:
        // a `string` that is not a `non-empty-string` is still a `string`.
        $excluded_type_set = $excluded_type->getTypeSet();
        return UnionType::of(
            self::typesWithoutSubtypesOf($code_base, $affected_type->getTypeSet(), $excluded_type_set),
            self::typesWithoutSubtypesOf($code_base, $affected_type->getRealTypeSet(), $excluded_type_set)
        );
    }

    /**
     * @param list<Type> $type_set
     * @param list<Type> $excluded_type_set
     * @return list<Type> $type_set without the types that are subtypes of a type in $excluded_type_set.
     * (`?int` without `int` is `null`)
     */
    private static function typesWithoutSubtypesOf(CodeBase $code_base, array $type_set, array $excluded_type_set): array
    {
        // Excluding `?int` also excludes null, from every type.
        $is_null_excluded = false;
        foreach ($excluded_type_set as $excluded) {
            if ($excluded->isNullable()) {
                $is_null_excluded = true;
                break;
            }
        }
        $result = [];
        foreach ($type_set as $type) {
            if ($type instanceof MixedType) {
                $result[] = $type;
                continue;
            }
            if ($type instanceof NullType) {
                if (!$is_null_excluded) {
                    $result[] = $type;
                }
                continue;
            }
            $non_nullable_type = $type->withIsNullable(false);
            $is_excluded = false;
            foreach ($excluded_type_set as $excluded) {
                if ($excluded instanceof CallableInterface && !($non_nullable_type instanceof CallableInterface || $non_nullable_type instanceof ClosureType)) {
                    // An array or a string is treated as a subtype of callable, but only some of their values are callable.
                    continue;
                }
                if ($non_nullable_type->isSubtypeOf($excluded, $code_base)) {
                    $is_excluded = true;
                    break;
                }
            }
            if (!$is_excluded) {
                $result[] = $is_null_excluded ? $non_nullable_type : $type;
            } elseif ($type->isNullable() && !$is_null_excluded) {
                $result[] = NullType::instance(false);
            }
        }
        return $result;
    }

    /**
     * Returns this ConditionVisitorUtil's CodeBase.
     * This is needed by subclasses of BinaryCondition.
     */
    public function getCodeBase(): CodeBase
    {
        return $this->code_base;
    }

    /**
     * Returns this ConditionVisitorUtil's Context.
     * This is needed by subclasses of BinaryCondition.
     */
    public function getContext(): Context
    {
        return $this->context;
    }

    /**
     * @param Node|string|int|float $node
     * @param Closure(CodeBase,Context,Variable,list<mixed>):void $type_modification_callback
     *        A closure acting on a Variable instance (usually not really a variable) to modify its type
     * @param Context $context
     * @param list<mixed> $args
     */
    protected function modifyComplexExpression(Node|float|int|string $node, Closure $type_modification_callback, Context $context, array $args): Context
    {
        for (;;) {
            if (!$node instanceof Node) {
                return $context;
            }
            switch ($node->kind) {
                case ast\AST_DIM:
                    return $this->modifyComplexDimExpression($node, $type_modification_callback, $context, $args);
                case ast\AST_PROP:
                    $expr = $node->children['expr'];
                    if (self::isThisVarNode($expr)) {
                        return $this->modifyPropertyOfThis($node, $type_modification_callback, $context, $args);
                    }
                    // Handle $variable->prop for type checks like is_int($param->v)
                    if ($expr instanceof Node && $expr->kind === ast\AST_VAR && is_string($expr->children['name'])) {
                        return $this->modifyPropertyOfVariable($node, $type_modification_callback, $context, $args);
                    }
                    return $context;
                case ast\AST_STATIC_PROP:
                    // Handle self::$prop and static::$prop for type checks like is_null(self::$instance)
                    return $this->modifyStaticPropertyOfSelfOrStatic($node, $type_modification_callback, $context, $args);
                case ast\AST_ASSIGN:
                case ast\AST_ASSIGN_REF:
                    $var_node = $node->children['var'];
                    if (!$var_node instanceof Node) {
                        return $context;
                    }
                    // Act on the left (or right) hand side of the assignment instead. That side may be a regular variable.
                    if ($var_node->kind === ast\AST_ARRAY) {
                        $node = $node->children['expr'];
                    } else {
                        $node = $var_node;
                    }
                    continue 2;
                case ast\AST_VAR:
                    $variable = $this->getVariableFromScope($node, $context);
                    if (\is_null($variable)) {
                        return $context;
                    }
                    // Make a copy of the variable
                    $variable = clone($variable);
                    $type_modification_callback($this->code_base, $context, $variable, $args);
                    // Overwrite the variable with its new type
                    return $context->withScopeVariable(
                        $variable
                    );
                case ast\AST_ASSIGN_OP:
                // Be conservative - analyze `cond(++$x)` but not `cond($x++)
                // case ast\AST_POST_INC:
                // case ast\AST_POST_DEC:
                case ast\AST_PRE_INC:
                case ast\AST_PRE_DEC:
                    $node = $node->children['var'];
                    if (!$node instanceof Node) {
                        return $context;
                    }
                    continue 2;
                default:
                    return $context;
            }
        }
    }

    /**
     * @param Node $node a node of kind ast\AST_DIM (e.g. the argument of is_array($x['field']))
     * @param Closure(CodeBase,Context,Variable,list<mixed>):void $type_modification_callback
     *        A closure acting on a Variable instance (not really a variable) to modify its type
     *
     *        This is a function such as is_array, is_null (questionable), etc.
     * @param Context $context
     * @param list<mixed> $args
     */
    protected function modifyComplexDimExpression(Node $node, Closure $type_modification_callback, Context $context, array $args): Context
    {
        $var_name = $this->getVarNameOfDimNode($node->children['expr']);
        if (!is_string($var_name)) {
            return $context;
        }
        // Give the field an unused stub name and compute the new type
        $old_field_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        $field_variable = new Variable($context, "__phan", $old_field_type, 0);
        $type_modification_callback($this->code_base, $context, $field_variable, $args);
        $new_field_type = $field_variable->getUnionType();
        if ($new_field_type->isIdenticalTo($old_field_type)) {
            return $context;
        }
        // Treat if (is_array($x['field'])) similarly to `$x['field'] = some_function_returning_array()
        // (But preserve anything known about array types of $x['field'])
        return (new AssignmentVisitor(
            $this->code_base,
            // We clone the original context to avoid affecting the original context for the elseif.
            // AssignmentVisitor modifies the provided context in place.
            //
            // There is a difference between `if (is_string($x['field']))` and `$x['field'] = (some string)` for the way the `elseif` should be analyzed.
            $context->withClonedScope(),
            $node,
            $new_field_type,
            0,
            null,
            true,
            true  // is_conditional_check: This is a type check (is_array, etc.), not an assignment
        ))->__invoke($node);
    }

    /**
     * Return a context with overrides for the type of a property in the local scope,
     * caused by a function accepting $args.
     *
     * @param Node $node a node of kind ast\AST_PROP (e.g. the argument of is_array($this->prop_name))
     * @param Closure(CodeBase,Context,Variable,list<mixed>):void $type_modification_callback
     *        A closure acting on a Variable instance (not really a variable) to modify its type
     *
     *        This is a function such as is_array, is_null, etc.
     * @param Context $context
     * @param list<mixed> $args
     */
    protected function modifyPropertyOfThis(Node $node, Closure $type_modification_callback, Context $context, array $args): Context
    {
        $property_name = $node->children['prop'];
        if (!is_string($property_name)) {
            return $context;
        }
        // Give the property a type and compute the new type
        $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        $property_variable = new Variable($context, "__phan", $old_property_type, 0);
        $type_modification_callback($this->code_base, $context, $property_variable, $args);
        $new_property_type = $property_variable->getUnionType();
        if ($new_property_type->isIdenticalTo($old_property_type)) {
            return $context;
        }
        return $context->withThisPropertySetToTypeByName($property_name, $new_property_type);
    }

    /**
     * Handle type checks like is_int($param->v) and update the context with narrowed property type.
     * Similar to modifyPropertyOfThis but for any variable, not just $this.
     *
     * @param Node $node a node of kind ast\AST_PROP (e.g. the argument of is_array($param->prop_name))
     * @param Closure(CodeBase,Context,Variable,list<mixed>):void $type_modification_callback
     * @param Context $context
     * @param list<mixed> $args
     */
    protected function modifyPropertyOfVariable(Node $node, Closure $type_modification_callback, Context $context, array $args): Context
    {
        $property_name = $node->children['prop'];
        if (!is_string($property_name)) {
            return $context;
        }
        $expr = $node->children['expr'];
        if (!($expr instanceof Node && $expr->kind === ast\AST_VAR)) {
            return $context;
        }
        $variable_name = $expr->children['name'];
        if (!is_string($variable_name)) {
            return $context;
        }

        // Get the current type of the property and apply the type modification
        $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        $property_variable = new Variable($context, "__phan", $old_property_type, 0);
        $type_modification_callback($this->code_base, $context, $property_variable, $args);
        $new_property_type = $property_variable->getUnionType();
        if ($new_property_type->isIdenticalTo($old_property_type)) {
            return $context;
        }

        // Store the narrowed property type in the context
        return $context->withVariablePropertySetToTypeByName($variable_name, $property_name, $new_property_type);
    }

    /**
     * Handle type checks like is_null(self::$instance) and update the context with narrowed static property type.
     *
     * @param Node $node a node of kind ast\AST_STATIC_PROP (e.g. the argument of is_null(self::$instance))
     * @param Closure(CodeBase,Context,Variable,list<mixed>):void $type_modification_callback
     *        A closure acting on a Variable instance (not really a variable) to modify its type
     *
     *        This is a function such as is_array, is_null, etc.
     * @param Context $context
     * @param list<mixed> $args
     */
    protected function modifyStaticPropertyOfSelfOrStatic(Node $node, Closure $type_modification_callback, Context $context, array $args): Context
    {
        // (Also `ClassName::$prop`: see PropertyWrites::getStaticPropertyKey())
        $property_name = PropertyWrites::getStaticPropertyKey($this->code_base, $context, $node);
        if ($property_name === null) {
            return $context;
        }
        // Give the static property a type and compute the new type
        $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        $property_variable = new Variable($context, "__phan", $old_property_type, 0);
        $type_modification_callback($this->code_base, $context, $property_variable, $args);
        $new_property_type = $property_variable->getUnionType();
        if ($new_property_type->isIdenticalTo($old_property_type)) {
            return $context;
        }
        return $context->withStaticPropertySetToTypeByName($property_name, $new_property_type);
    }

    /**
     * Return a context with overrides for the type of a property of $this in the local scope.
     *
     * @param Node $node a node of kind ast\AST_PROP (e.g. the argument of is_array($this->prop_name))
     * @param Closure(UnionType):UnionType $type_mapping_callback
     *        Given a union type, returns the resulting union type.
     * @param Context $context
     */
    protected function modifyPropertyOfThisSimple(Node $node, Closure $type_mapping_callback, Context $context): Context
    {
        $property_name = $node->children['prop'];
        if (!is_string($property_name)) {
            return $context;
        }
        // Give the property a type and compute the new type
        $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        $new_property_type = $type_mapping_callback($old_property_type);
        if ($new_property_type->isIdenticalTo($old_property_type)) {
            // This didn't change anything
            return $context;
        }
        return $context->withThisPropertySetToTypeByName($property_name, $new_property_type);
    }

    /**
     * @param Node $node a node of kind ast\AST_CLASS_CONST (e.g. the argument of is_array(static::CONST_NAME))
     *                   This is a no-op if the class is not self, static, or parent.
     * @param Closure(UnionType):UnionType $type_mapping_callback
     *        Given a union type, returns the resulting union type.
     * @param Context $context
     */
    protected function modifyClassConstantSimple(Node $node, Closure $type_mapping_callback, Context $context): Context
    {
        if (!self::isSelfOrStaticClassNode($node->children['class'])) {
            return $context;
        }
        $constant_name = $node->children['const'];
        if (!is_string($constant_name)) {
            return $context;
        }
        // Compute the old type and the new narrowed type
        // For static:: constants, we need to narrow based on the REAL types (from child classes),
        // not just the PHPDoc type. Get the constant and use its real types if available.
        try {
            $context_node = new ContextNode($this->code_base, $context, $node);
            $constant = $context_node->getClassConst();
            $old_constant_type = $constant->getUnionType();

            // For static:: constants, the visitClassConst() will erase real types.
            // But for narrowing, we want to preserve and narrow the real types.
            // Check if this is a static:: reference
            $class_node = $node->children['class'];
            if ($class_node instanceof Node && $class_node->kind === ast\AST_NAME) {
                $class_name = $class_node->children['name'];
                if (\is_string($class_name) && \strcasecmp($class_name, 'static') === 0) {
                    // For static:: constants, make sure we include real types in the narrowing
                    // The real types represent possible values from child class overrides
                    if (!$old_constant_type->hasRealTypeSet()) {
                        // Try to infer real types from the context if not already set
                        // This is a simplified version - in practice, Phan would need to look at all child classes
                        $old_constant_type = $old_constant_type->asRealUnionType();
                    }
                }
            }
        } catch (\Exception) {
            // Fall back to regular type inference
            $old_constant_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        }

        $new_constant_type = $type_mapping_callback($old_constant_type);

        // Always store the narrowing, even if it results in an empty type
        // This ensures that visitClassConst() can see that narrowing was attempted
        return $context->withClassConstantSetToType($constant_name, $new_constant_type);
    }

    /**
     * @param Node $node a node of kind ast\AST_PROP (e.g. the argument of is_array($this->prop_name))
     *                   This is a no-op of the expression is not $this.
     * @param Closure(UnionType):UnionType $type_mapping_callback
     *        Given a union type, returns the resulting union type.
     * @param Context $context
     */
    protected function modifyPropertySimple(Node $node, Closure $type_mapping_callback, Context $context): Context
    {
        if (!self::isThisVarNode($node->children['expr'])) {
            return $context;
        }
        return self::modifyPropertyOfThisSimple($node, $type_mapping_callback, $context);
    }

    /**
     * Narrow the type of `$this->prop` or `$obj->prop` (for a variable `$obj`) in the code that a condition guards,
     * for `isset($obj->prop)` and `if ($obj->prop)`. (The narrowed type of `$obj->prop` is used until `$obj->prop` is assigned,
     * as for `$obj->prop !== null`.)
     *
     * @param Node $node a node of kind ast\AST_PROP
     * @param Closure(UnionType):UnionType $type_mapping_callback
     *        Given a union type, returns the resulting union type.
     */
    protected function modifyPropertyOfThisOrVariableSimple(Node $node, Closure $type_mapping_callback, Context $context): Context
    {
        $expr = $node->children['expr'];
        if (self::isThisVarNode($expr)) {
            return self::modifyPropertyOfThisSimple($node, $type_mapping_callback, $context);
        }
        if (!($expr instanceof Node && $expr->kind === ast\AST_VAR)) {
            return $context;
        }
        $variable_name = $expr->children['name'];
        $property_name = $node->children['prop'];
        if (!is_string($variable_name) || !is_string($property_name)) {
            return $context;
        }
        // isset() reports nothing about its operand (e.g. an undeclared property)
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
        $new_property_type = $type_mapping_callback($old_property_type);
        if ($new_property_type->isEmpty() || $new_property_type->isIdenticalTo($old_property_type)) {
            return $context;
        }
        return $context->withVariablePropertySetToTypeByName($variable_name, $property_name, $new_property_type);
    }

    /**
     * @param Node $node a node of kind ast\AST_STATIC_PROP (e.g. the argument of is_array(self::$prop_name))
     *                   This is a no-op if the class is not self, static, or parent.
     * @param Closure(UnionType):UnionType $type_mapping_callback
     *        Given a union type, returns the resulting union type.
     * @param Context $context
     */
    protected function modifyStaticPropertySimple(Node $node, Closure $type_mapping_callback, Context $context): Context
    {
        // (Also `ClassName::$prop`: see PropertyWrites::getStaticPropertyKey())
        $property_name = PropertyWrites::getStaticPropertyKey($this->code_base, $context, $node);
        if ($property_name === null) {
            return $context;
        }
        // Compute the old type and the new narrowed type
        $old_property_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node);
        $new_property_type = $type_mapping_callback($old_property_type);
        if ($new_property_type->isIdenticalTo($old_property_type)) {
            // This didn't change anything
            return $context;
        }
        return $context->withStaticPropertySetToTypeByName($property_name, $new_property_type);
    }

    /**
     * @return ?string the name of the variable in a chain of field accesses such as $varName['field'][$i]
     */
    private static function getVarNameOfDimNode(Node|float|int|string $node): ?string
    {
        // Loop to support getting the var name in is_array($x['field'][0])
        while (true) {
            if (!($node instanceof Node)) {
                return null;
            }
            if ($node->kind === ast\AST_VAR) {
                break;
            }
            if ($node->kind === ast\AST_DIM) {
                $node = $node->children['expr'];
                if (!$node instanceof Node) {
                    return null;
                }
                continue;
            }
            if ($node->kind === ast\AST_PROP) {
                if (is_string($node->children['prop']) && self::isThisVarNode($node->children['expr'])) {
                    return 'this';
                }
            }

            // TODO: Handle more than one level of nesting
            return null;
        }
        $var_name = $node->children['name'];
        return is_string($var_name) ? $var_name : null;
    }
}
