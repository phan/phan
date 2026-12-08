<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\flags;
use ast\Node;
use Closure;
use Phan\Analysis\ConditionVisitor\HasTypeCondition;
use Phan\Analysis\ConditionVisitor\NarrowsToTypeCondition;
use Phan\Analysis\ConditionVisitor\NotHasTypeCondition;
use Phan\AST\ASTReverter;
use Phan\AST\ContextNode;
use Phan\AST\UnionTypeVisitor;
use Phan\AST\Visitor\KindVisitorImplementation;
use Phan\BlockAnalysisVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\FQSENException;
use Phan\Exception\IssueException;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Variable;
use Phan\Language\FQSEN\FullyQualifiedClassName;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\CallableType;
use Phan\Language\Type\ClassStringType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TemplateType;
use Phan\Language\UnionType;
use Phan\Library\StringUtil;
use ReflectionMethod;

/**
 * A visitor that takes a Context and a Node for a condition and returns a Context that has been updated with that condition.
 *
 * @phan-file-suppress PhanUnusedClosureParameter
 * TODO: if (a || b || c || d) might get really slow, due to creating both ConditionVisitor and NegatedConditionVisitor
 */
class ConditionVisitor extends KindVisitorImplementation implements ConditionVisitorInterface
{
    use ConditionVisitorUtil;

    /** @internal */
    public const CONSTANT_EXISTS_PREFIX = "__phan\x00constant_exists_";

    /**
     * @var int Maximum recursion depth for re-applying stored conditional expressions (issue #4854)
     */
    private const MAX_CONDITIONAL_EXPR_DEPTH = 3;

    /**
     * @var int Current depth when recursively processing stored conditional expressions (issue #4854)
     */
    private static $conditional_expr_depth = 0;

    /**
     * @var Context
     * The context in which the node we're going to be looking
     * at exists.
     */
    protected $context;

    /**
     * @param CodeBase $code_base
     * A code base needs to be passed in because we require
     * it to be initialized before any classes or files are
     * loaded.
     *
     * @param Context $context
     * The context of the parser at the node for which we'd
     * like to determine a type
     */
    public function __construct(
        CodeBase $code_base,
        Context $context
    ) {
        $this->code_base = $code_base;
        $this->context = $context;
    }

    /**
     * Check if we're currently recursively analyzing a stored conditional expression.
     *
     * This is used to suppress false positive undeclared variable errors when
     * re-analyzing expressions from a different scope (e.g., when analyzing a
     * nested closure that uses a variable defined in the parent closure).
     *
     * @return bool true if currently in recursive conditional analysis
     * @see issue #5269 for a similar fix for checkVariablesDefined()
     */
    public static function isInRecursiveConditionalAnalysis(): bool
    {
        return self::$conditional_expr_depth > 0;
    }

    /**
     * Default visitor for node kinds that do not have
     * an overriding method
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visit(Node $node): Context
    {
        $this->checkVariablesDefined($node);
        if (Config::getValue('redundant_condition_detection')) {
            $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
        }
        return $this->context;
    }

    /**
     * Check if variables from within a generic condition are defined.
     * @param Node $node
     * A node to parse
     */
    protected function checkVariablesDefined(Node $node): void
    {
        // Fix for issue #5269: When recursively analyzing stored conditional expressions
        // (e.g., $var = $x === foo(); if ($var) { ... }), skip variable definition checks.
        // The variables were already checked when the expression was originally assigned.
        // Re-checking with the current context can produce false positives for variables
        // that were defined in a different scope.
        if (self::$conditional_expr_depth > 0) {
            return;
        }

        while ($node->kind === ast\AST_UNARY_OP) {
            $node = $node->children['expr'];
            if (!($node instanceof Node)) {
                return;
            }
        }
        // Get the type just to make sure everything
        // is defined.
        UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node,
            true
        );
    }

    /**
     * Check if variables from within isset are defined.
     * @param Node $node
     * A node to parse
     */
    private function checkVariablesDefinedInIsset(Node $node): void
    {
        while ($node->kind === ast\AST_UNARY_OP) {
            $node = $node->children['expr'];
            if (!($node instanceof Node)) {
                return;
            }
        }
        if ($node->kind === ast\AST_DIM) {
            $this->checkArrayAccessDefined($node);
            return;
        }
        // Get the type just to make sure everything
        // is defined.
        UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $node,
            true
        );
    }

    /**
     * Analyzes (isset($x['field']))
     * @return void
     *
     * TODO: Add to NegatedConditionVisitor
     */
    private function checkArrayAccessDefined(Node $node): void
    {
        $code_base = $this->code_base;
        $context = $this->context;

        // TODO: Infer that the offset exists after this check
        UnionTypeVisitor::unionTypeFromNode(
            $code_base,
            $context,
            $node->children['dim'],
            true
        );
        // Check the array type to trigger TypeArraySuspicious
        /* $array_type = */
        UnionTypeVisitor::unionTypeFromNode(
            $code_base,
            $context,
            $node->children['expr'],
            true
        );
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitBinaryOp(Node $node): Context
    {
        $flags = $node->flags;
        switch ($flags) {
            case flags\BINARY_BOOL_AND:
                return $this->analyzeShortCircuitingAnd($node->children['left'], $node->children['right']);
            case flags\BINARY_BOOL_OR:
                return $this->analyzeShortCircuitingOr($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_IDENTICAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeIdentical($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_EQUAL:
                // TODO: Could be more precise, and preserve 0, [], etc. for `$x == null`
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeEqual($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_NOT_IDENTICAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeNotIdentical($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_NOT_EQUAL:
                return $this->analyzeAndUpdateToBeNotEqual($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_GREATER:
            case flags\BINARY_IS_GREATER_OR_EQUAL:
            case flags\BINARY_IS_SMALLER:
            case flags\BINARY_IS_SMALLER_OR_EQUAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeCompared($node->children['left'], $node->children['right'], $flags);
            case flags\BINARY_COALESCE:
                $this->checkVariablesDefined($node);
                $empty_node = $this->coalesceWithFalseyDefaultAsEmptyNode($node);
                if ($empty_node) {
                    // `if ($x['key'] ?? null)` is equivalent to `if (!empty($x['key']))`
                    return (new NegatedConditionVisitor($this->code_base, $this->context))->visitEmpty($empty_node);
                }
                return $this->context;
            default:
                $this->checkVariablesDefined($node);
                return $this->context;
        }
    }

    /**
     * @param Node|string|int|float $left
     * a Node or non-node to parse (possibly an AST literal)
     *
     * @param Node|string|int|float $right
     * a Node or non-node to parse (possibly an AST literal)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * analyzing the short-circuiting logical and.
     */
    private function analyzeShortCircuitingAnd(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        // Aside: If left/right is not a node, left/right is a literal such as a number/string, and is either always truthy or always falsey.
        // Inside of this conditional may be dead or redundant code.
        if ($left instanceof Node) {
            $this->context = $this->__invoke($left);
            if ($right instanceof Node && PHPVersionGuard::evaluate($this->code_base, $this->context, $left) === false) {
                // In `PHP_VERSION_ID < 80000 && expr`, expr cannot run on any targeted PHP version.
                return PHPVersionGuard::withHiddenIssues(fn(): Context => $this->__invoke($right));
            }
        }
        // TODO: Warn if !$left
        if ($right instanceof Node) {
            return $this->__invoke($right);
        }
        return $this->context;
    }

    /**
     * @param Node|string|int|float $left
     * a Node or non-node to parse (possibly an AST literal)
     *
     * @param Node|string|int|float $right
     * a Node or non-node to parse (possibly an AST literal)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * analyzing the short-circuiting logical or.
     * @suppress PhanSuspiciousTruthyString deliberate check
     */
    private function analyzeShortCircuitingOr(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        // Aside: If left/right is not a node, left/right is a literal such as a number/string, and is either always truthy or always falsey.
        // Inside of this conditional may be dead or redundant code.
        if (!($left instanceof Node)) {
            if ($left) {
                return $this->context;
            }
            if (!($right instanceof Node)) {
                return $this->context;
            }
            return $this->__invoke($right);
        }
        if (!($right instanceof Node)) {
            if ($right) {
                return $this->context;
            }
            return $this->__invoke($left);
        }
        $code_base = $this->code_base;
        $context = $this->context;
        $left_false_context = (new NegatedConditionVisitor($code_base, $context))->__invoke($left);
        $left_true_context = (new ConditionVisitor($code_base, $context))->__invoke($left);
        // We analyze the right-hand side of `cond($x) || cond2($x)` as if `cond($x)` was false.
        // (Without reporting issues in `PHP_VERSION_ID >= 80000 || expr`, where expr cannot run on any targeted PHP version)
        $right_true_context = PHPVersionGuard::evaluate($code_base, $context, $left) === true
            ? PHPVersionGuard::withHiddenIssues(static fn(): Context => (new ConditionVisitor($code_base, $left_false_context))->__invoke($right))
            : (new ConditionVisitor($code_base, $left_false_context))->__invoke($right);
        // When the ConditionVisitor is true, at least one of the left or right contexts must be true.
        return (new ContextMergeVisitor($context, [$left_true_context, $right_true_context], $this->code_base))->combineChildContextList();
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitUnaryOp(Node $node): Context
    {
        $expr_node = $node->children['expr'];
        $flags = $node->flags;
        if ($flags !== flags\UNARY_BOOL_NOT) {
            if (Config::getValue('redundant_condition_detection')) {
                $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
            }
            // TODO: Emit dead code issue for non-nodes
            if ($expr_node instanceof Node) {
                if ($flags === flags\UNARY_SILENCE) {
                    return $this->__invoke($expr_node);
                }
                $this->checkVariablesDefined($expr_node);
            }
            return $this->context;
        }
        // TODO: Emit dead code issue for non-nodes
        if ($expr_node instanceof Node) {
            return (new NegatedConditionVisitor($this->code_base, $this->context))->__invoke($expr_node);
        } elseif (Config::getValue('redundant_condition_detection')) {
            // Check `scalar` of `if (!scalar)`
            $this->checkRedundantOrImpossibleTruthyCondition($expr_node, $this->context, null, true);
        }
        return $this->context;
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitIsset(Node $node): Context
    {
        $var_node = $node->children['var'];
        if (!($var_node instanceof Node)) {
            return $this->context;
        }
        if ($var_node->kind !== ast\AST_VAR) {
            return $this->checkComplexIsset($var_node);
        }

        $var_name = $var_node->children['name'];
        if (!\is_string($var_name)) {
            $this->checkVariablesDefinedInIsset($var_node);
            return $this->context;
        }
        return $this->withSetVariable($var_name, $var_node, $var_node);
    }

    public const ACCESS_IS_OBJECT = 1;
    public const ACCESS_ARRAY_KEY_EXISTS = 2;
    public const ACCESS_IS_SET = 3;
    public const ACCESS_DIM_SET = 4;
    public const ACCESS_STRING_DIM_SET = 5;

    /** @internal */
    public const DEFAULTS_FOR_ACCESS_TYPE = [
        self::ACCESS_IS_OBJECT => 'object',
        self::ACCESS_ARRAY_KEY_EXISTS => 'non-empty-array|object',
        self::ACCESS_IS_SET => 'int|string|float|bool|non-empty-array|object|resource',
        self::ACCESS_DIM_SET => 'string|non-empty-array|object',
        self::ACCESS_STRING_DIM_SET => 'non-empty-array|object',
    ];

    /**
     * From isset($var), infer that $var is non-null
     * From isset($obj->prop['field']), infer that $obj is non-null
     * Also infer that $obj is an object (don't do that for $obj['field']->prop)
     */
    private function withSetVariable(string $var_name, Node $var_node, Node $ancestor_node): Context
    {
        $context = $this->context;
        $is_object = $var_node->kind === ast\AST_PROP;

        $scope = $context->getScope();
        if (!$scope->hasVariableWithName($var_name)) {
            $new_type = Variable::getUnionTypeOfHardcodedVariableInScopeWithName($var_name, $context->isInGlobalScope());
            if (!$new_type || ($is_object && !$new_type->hasObjectTypes())) {
                $new_type = $is_object ? ObjectType::instance(false)->asRealUnionType() : UnionType::empty();
            }
            // Support analyzing cases such as `if (isset($x)) { use($x); }`, or `assert(isset($x))`
            return $context->withScopeVariable(new Variable(
                $context->withLineNumberStart($var_node->lineno ?? 0),
                $var_name,
                $new_type,
                0
            ));
        }
        if ($is_object) {
            $variable = clone($context->getScope()->getVariableByName($var_name));
            $this->analyzeIsObjectAssertion($variable);
            $context = $this->modifyPropertyOfThisOrVariableSimple($var_node, static function (UnionType $type): UnionType {
                return $type->nonNullableClone();
            }, $context);
            if ($ancestor_node !== $var_node && self::isThisVarNode($var_node->children['expr'])) {
                $old_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $ancestor_node);
                $context = (new AssignmentVisitor(
                    $this->code_base,
                    // We clone the original context to avoid affecting the original context for the elseif.
                    // AssignmentVisitor modifies the provided context in place.
                    //
                    // There is a difference between `if (is_string($x['field']))` and `$x['field'] = (some string)` for the way the `elseif` should be analyzed.
                    $context->withClonedScope(),
                    $ancestor_node,
                    $old_type->nonNullableClone(),
                    0,
                    null,
                    false,
                    true  // is_conditional_check: This is isset, not an assignment
                ))->__invoke($ancestor_node);
            }
            return $context->withScopeVariable($variable);
        }
        if ($var_node !== $ancestor_node) {
            return $this->removeTypesNotSupportingAccessFromVariable(
                $var_node,
                $context,
                $ancestor_node->kind === ast\AST_PROP ? self::ACCESS_IS_OBJECT : self::ACCESS_DIM_SET
            );
        }
        return $this->removeNullFromVariable($var_node, $context, true);
    }

    /**
     * @param Node $node a node that is NOT of type ast\AST_VAR
     */
    private function checkComplexIsset(Node $node): Context
    {
        // isset($x?->prop) implies that $x is not null
        $this->context = $this->removeNullFromNullsafeReceivers($node, $this->context);
        // Loop to support getting the var name in is_array($x['field'][0])
        $has_prop_access = false;
        $context = $this->context;
        $var_node = $node;
        $parent_node = $node;
        while (true) {
            $kind = $var_node->kind;
            if ($kind === ast\AST_VAR) {
                break;
            }
            $parent_node = $var_node;
            if ($kind === ast\AST_DIM) {
                $var_node = $var_node->children['expr'];
                if (!$var_node instanceof Node) {
                    return $context;
                }
                continue;
            } elseif ($kind === ast\AST_PROP) {
                // TODO modify this pseudo-variable for $this->prop
                $has_prop_access = true;
                $var_node = $var_node->children['expr'];
                if (!$var_node instanceof Node) {
                    return $context;
                }
                continue;
            } elseif ($kind === ast\AST_STATIC_PROP) {
                // isset(self::$prop) means the property is non-null
                return $this->modifyStaticPropertySimple(
                    $var_node,
                    static function (UnionType $type): UnionType {
                        return $type->nonNullableClone();
                    },
                    $context
                );
            }

            // TODO: Handle more than one level of nesting
            return $context;
        }
        $var_name = $var_node->children['name'];
        if (!\is_string($var_name)) {
            return $context;
        }
        if ($has_prop_access) {
            // For `$x->prop['field'][0]`, $parent_node would be `$x->prop`.
            // And for that expression, phan would infer that $var_name was non-null AND an object.
            $context = $this->withSetVariable($var_name, $parent_node, $node);
            return $this->withSetArrayShapeKeyOfProperty($node, $parent_node, $context);
        }

        // This is $x['field'] or $x[$i][something]
        // NOTE: Not great for isset on string offsets

        if (!$context->getScope()->hasVariableWithName($var_name)) {
            $new_type = Variable::getUnionTypeOfHardcodedVariableInScopeWithName($var_name, $context->isInGlobalScope());
            if (!$new_type || !$new_type->hasArrayLike($this->code_base)) {
                $new_type = ArrayType::instance(false)->asPHPDocUnionType();
            }
            // Support analyzing cases such as `if (isset($x['key'])) { use($x); }`, or `assert(isset($x['key']))`
            return $context->withScopeVariable(new Variable(
                $context->withLineNumberStart($node->lineno ?? 0),
                $var_name,
                $new_type,  // can be array or (unlikely) ArrayAccess
                0
            ));
        }
        if ($var_node === $node) {
            $context = $this->removeNullFromVariable($var_node, $context, true);
        } else {
            $keep_unsupported_real_type = true;
            if ($parent_node->kind === ast\AST_PROP) {
                // `isset($x->prop)` implies $x is an object
                $access_kind = self::ACCESS_IS_OBJECT;
            } else {
                // Allow `isset($x[0])` to imply $x can be a string, but not `isset($x['field'])`
                $dim = $node->children['dim'] ?? null;
                if (\is_string($dim) && \filter_var($dim, \FILTER_VALIDATE_INT) === false) {
                    $access_kind = self::ACCESS_STRING_DIM_SET;
                    // `isset($s['01'])` can be true for a string, although '01' is not treated as an integer offset here.
                    $keep_unsupported_real_type = \preg_match('/^\s*[+-]?\d+\s*$/D', $dim) !== 1;
                } else {
                    $access_kind = self::ACCESS_DIM_SET;
                }
            }
            $context = $this->removeTypesNotSupportingAccessFromVariable(
                $var_node,
                $context,
                $access_kind,
                $keep_unsupported_real_type
            );
        }

        $variable = $context->getScope()->getVariableByName($var_name);
        $var_node_union_type = $variable->getUnionType();
        if ($var_node_union_type->isPossiblyUndefined()) {
            // `isset($x['a'][$i])` shows that $x is defined, even when nothing is known about its type
            // (removeTypesNotSupportingAccessFromVariable() leaves a variable of unknown type unchanged).
            $var_node_union_type = $var_node_union_type->withIsPossiblyUndefined(false);
            $variable = clone($variable);
            $variable->setUnionType($var_node_union_type);
            $context = $context->withScopeVariable($variable);
        }

        if ($var_node_union_type->hasTopLevelArrayShapeTypeInstances()) {
            $new_union_type = $this->withSetArrayShapeTypes($var_node_union_type, $parent_node->children['dim'], $context, true);
            if ($new_union_type !== $var_node_union_type) {
                $variable = clone($variable);
                $variable->setUnionType($new_union_type);
                $context = $context->withScopeVariable($variable);
            }
        }
        if ($parent_node !== $node && $node->kind === ast\AST_DIM && self::hasOnlyLiteralOffsets($node)) {
            // isset($x['a']['b']): the element $x['a']['b'] exists and is not null.
            // (Only done if the type of the element is known. $x['a'] was handled above.)
            // Not done for isset($x['a'][$i]): that would make every element of $x['a'] non-null.
            // isset() reports nothing about its operand, so nothing found while computing the type of the element is reported.
            $was_discarding_issues = Issue::$is_discarding_issues;
            Issue::$is_discarding_issues = true;
            try {
                $context = $this->updateDimExpressionWithConditionalFilter(
                    $node,
                    $context,
                    static function (UnionType $type): bool {
                        return !$type->isEmpty() && !$type->hasMixedOrNonEmptyMixedType() && $type->containsNullableOrUndefined();
                    },
                    static function (UnionType $type): UnionType {
                        return $type->nonNullableClone();
                    },
                    true,
                    false
                );
            } finally {
                Issue::$is_discarding_issues = $was_discarding_issues;
            }
        }
        $this->context = $context;
        return $context;
    }

    /**
     * From isset($x->prop['key']) or isset($this->prop['key']), infer that the array shape of the property has the key 'key'
     * (and that the property is not null).
     *
     * @param Node $node the argument of isset()
     * @param Node $prop_node the node of kind ast\AST_PROP of $x->prop or $this->prop
     */
    private function withSetArrayShapeKeyOfProperty(Node $node, Node $prop_node, Context $context): Context
    {
        // Find the offset applied directly to the property, e.g. 'key' in $x->prop['key'][0]
        $dim_node = $node;
        while ($dim_node->kind === ast\AST_DIM) {
            $expr = $dim_node->children['expr'];
            if ($expr === $prop_node) {
                break;
            }
            if (!$expr instanceof Node) {
                return $context;
            }
            $dim_node = $expr;
        }
        if ($dim_node->kind !== ast\AST_DIM) {
            return $context;
        }
        $dim = $dim_node->children['dim'];
        if ($dim === null) {
            return $context;
        }
        return $this->modifyComplexExpression(
            $prop_node,
            /**
             * @param list<mixed> $unused_args
             * @unused-param $unused_code_base
             * @unused-param $unused_args
             */
            function (CodeBase $unused_code_base, Context $inner_context, Variable $variable, array $unused_args) use ($dim): void {
                $type = $variable->getUnionType();
                if (!$type->hasTopLevelArrayShapeTypeInstances()) {
                    return;
                }
                $variable->setUnionType($this->withSetArrayShapeTypes($type->nonNullableClone(), $dim, $inner_context, true));
            },
            $context,
            []
        );
    }

    /**
     * @param Node $node a node of kind ast\AST_DIM
     * @return bool whether $node is $var['a'][0]...: every offset is a literal
     */
    private static function hasOnlyLiteralOffsets(Node $node): bool
    {
        while ($node->kind === ast\AST_DIM) {
            if (!\is_int($node->children['dim']) && !\is_string($node->children['dim'])) {
                return false;
            }
            $node = $node->children['expr'];
            if (!$node instanceof Node) {
                return false;
            }
        }
        return $node->kind === ast\AST_VAR;
    }

    /**
     * @param UnionType $union_type the type being modified by inferences from isset or array_key_exists
     * @param Node|string|float|int|bool $dim_node represents the dimension being accessed. (E.g. can be a literal or an AST_CONST, etc.
     * @param Context $context the context with inferences made prior to this condition
     *
     * @param bool $non_nullable if an offset is created, will it be non-nullable?
     */
    private function withSetArrayShapeTypes(UnionType $union_type, Node|bool|float|int|string $dim_node, Context $context, bool $non_nullable): UnionType
    {
        $dim_value = $dim_node instanceof Node ? (new ContextNode($this->code_base, $context, $dim_node))->getEquivalentPHPScalarValue() : $dim_node;
        // TODO: detect and warn about null
        if (!\is_scalar($dim_value)) {
            return $union_type;
        }

        $dim_union_type = UnionTypeVisitor::resolveArrayShapeElementTypesForOffset($union_type, $dim_value, false, $this->code_base);
        if ($dim_union_type === null || $dim_union_type === false) {
            // There are other types, this dimension does not exist yet
            if (!$union_type->hasTopLevelArrayShapeTypeInstances()) {
                return $union_type;
            }
            return ArrayType::combineArrayShapeTypesWithNewField($union_type, $dim_value, MixedType::instance(false)->asPHPDocUnionType());
        }
        // At this point, $dim_union_type must be UnionType
        if (!($dim_union_type instanceof UnionType)) {
            // This should not happen, but handle it safely
            return $union_type;
        }
        if ($dim_union_type->containsNullableOrUndefined()) {
            if (!$non_nullable && !$dim_union_type->isPossiblyUndefined()) {
                // The offset in question already exists in the array shape type, and we won't be changing it.
                // (E.g. array_key_exists('key', $x) where $x is array{key:?int,other:string})
                return $union_type;
            }

            return ArrayType::combineArrayShapeTypesWithField(
                $union_type,
                $dim_value,
                $dim_union_type->nonNullableClone()->withIsPossiblyUndefined(false)
            );
        }
        return $union_type;
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_VAR
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitVar(Node $node): Context
    {
        $this->checkVariablesDefined($node);

        // Fix for issue #4854: Check if this variable has a stored conditional expression
        // BEFORE removeFalseyFromVariable, since that may clone the variable
        $var_name = $node->children['name'];
        $cond_expr = null;
        if (\is_string($var_name) && self::$conditional_expr_depth < self::MAX_CONDITIONAL_EXPR_DEPTH) {
            $variable = $this->context->getScope()->getVariableByNameOrNull($var_name);
            if ($variable && isset($variable->phan_condition_expr)) {
                // A closure or arrow function that captures this variable must not re-apply the expression:
                // it refers to variables of the scope where it was assigned, which may not exist or may differ here.
                if (($variable->phan_condition_scope ?? null) === PostOrderAnalysisVisitor::getConditionScopeKey($this->context)) {
                    $cond_expr = $variable->phan_condition_expr;
                }
            }
        }

        $context = $this->removeFalseyFromVariable($node, $this->context, false);

        // If this variable had a stored conditional expression (from an assignment like
        // `$x = ($a instanceof Foo)`), re-apply that condition to properly narrow types
        if ($cond_expr instanceof Node) {
            // Recursively apply the stored conditional expression to narrow types
            // This handles cases like: $hasCompare = ($a instanceof Foo); if ($hasCompare) { ... }
            // Track depth to prevent infinite recursion
            self::$conditional_expr_depth++;
            try {
                $context = (new ConditionVisitor(
                    $this->code_base,
                    $context
                ))->__invoke($cond_expr);
            } finally {
                self::$conditional_expr_depth--;
            }
        }

        return $context;
    }

    public function visitNullsafeProp(Node $node): Context
    {
        // `$x?->prop` is only truthy if `$x` is not null
        $this->context = $this->removeNullFromNullsafeReceivers($node, $this->context);
        return $this->visitProp($node);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_NULLSAFE_METHOD_CALL (e.g. `if ($x?->method())`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitNullsafeMethodCall(Node $node): Context
    {
        $this->visit($node);
        // `$x?->method()` is only truthy if `$x` is not null
        $context = $this->removeNullFromNullsafeReceivers($node, $this->context);
        return ConditionalCallAnalyzer::analyze($this->code_base, $context, $node, false, $this->is_operand_of_strict_inequality);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_METHOD_CALL (e.g. `if ($x?->prop->method())`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitMethodCall(Node $node): Context
    {
        $this->visit($node);
        $context = $this->removeNullFromNullsafeReceivers($node, $this->context);
        return ConditionalCallAnalyzer::analyze($this->code_base, $context, $node, false, $this->is_operand_of_strict_inequality);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_STATIC_CALL (e.g. `if (Foo::method($x))`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitStaticCall(Node $node): Context
    {
        return ConditionalCallAnalyzer::analyze($this->code_base, $this->visit($node), $node, false, $this->is_operand_of_strict_inequality);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_PROP (e.g. `if ($this->prop_name)`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitProp(Node $node): Context
    {
        // TODO: Make this imply $expr_node is an object?
        $expr_node = $node->children['expr'];
        if (!($expr_node instanceof Node)) {
            return $this->context;
        }
        // `$x?->prop->other` is only truthy if `$x` is not null
        $this->context = $this->removeNullFromNullsafeReceivers($node, $this->context);
        if ($expr_node->kind !== ast\AST_VAR || !\is_string($node->children['prop'])) {
            return $this->context;
        }
        if ($expr_node->children['name'] !== 'this') {
            // `if ($obj->prop)`: narrow `$obj->prop` as `isset($obj->prop)` does
            return $this->modifyPropertyOfThisOrVariableSimple(
                $node,
                static function (UnionType $type): UnionType {
                    return $type->nonFalseyClone();
                },
                $this->context
            );
        }
        return $this->modifyPropertyOfThisSimple(
            $node,
            function (UnionType $type) use ($node): UnionType {
                if (Config::getValue('error_prone_truthy_condition_detection')) {
                    $this->checkErrorProneTruthyCast($node, $this->context, $type);
                }
                return $type->nonFalseyClone();
            },
            $this->context
        );
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_STATIC_PROP (e.g. `if (self::$prop_name)`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitStaticProp(Node $node): Context
    {
        if (PropertyWrites::getStaticPropertyKey($this->code_base, $this->context, $node) === null) {
            return $this->context;
        }
        return $this->modifyStaticPropertySimple(
            $node,
            function (UnionType $type) use ($node): UnionType {
                if (Config::getValue('error_prone_truthy_condition_detection')) {
                    $this->checkErrorProneTruthyCast($node, $this->context, $type);
                }
                return $type->nonFalseyClone();
            },
            $this->context
        );
    }

    /**
     * For the container of a dim in a condition that is truthy (e.g. `$x['a']` of `if ($x['a']['b'])`),
     * returns a context where the variable at the root (`$x`) is defined and not null.
     */
    private static function withRootVariableOfDimDefinedAndNonNull(Node $node, Context $context): Context
    {
        while ($node->kind === ast\AST_DIM) {
            $node = $node->children['expr'];
            if (!$node instanceof Node) {
                return $context;
            }
        }
        if ($node->kind !== ast\AST_VAR) {
            return $context;
        }
        $var_name = $node->children['name'];
        if (!\is_string($var_name) || $var_name === 'this') {
            return $context;
        }
        $variable = $context->getScope()->getVariableByNameOrNull($var_name);
        if (!$variable) {
            return $context;
        }
        $type = $variable->getUnionType();
        $new_type = $type->withIsPossiblyUndefined(false);
        if (!$new_type->hasMixedOrNonEmptyMixedType() && ($new_type->containsNullable() || $new_type->hasTypeMatchingCallback(static fn(Type $t): bool => $t instanceof FalseType))) {
            // `null['a']` and `false['a']` are null: the root is neither. (Other falsey values are left alone)
            $without_null_or_false = $new_type->nonNullableClone()->asMappedListUnionType(
                /** @return list<Type> */
                static fn(Type $t): array => $t instanceof FalseType ? [] : [$t]
            );
            if (!$without_null_or_false->isEmpty()) {
                $new_type = $without_null_or_false;
            }
        }
        if ($new_type->isIdenticalTo($type)) {
            return $context;
        }
        $variable = clone($variable);
        $variable->setUnionType($new_type);
        return $context->withScopeVariable($variable);
    }

    public function visitDim(Node $node): Context
    {
        $this->checkVariablesDefined($node);
        // `$x?->prop['key']` is only truthy if `$x` is not null
        $this->context = $this->removeNullFromNullsafeReceivers($node, $this->context);
        if (Config::getValue('redundant_condition_detection')) {
            $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
        }
        $container_node = $node->children['expr'];
        if ($container_node instanceof Node && !$this->areDimContainerTypesKnown($container_node, $this->context)) {
            // e.g. `if ($x['a']['b'])` where $x['a'] is mixed (it may be an ArrayAccess object):
            // don't replace the type of the container with an array shape.
            // The variable $x is still defined and not null.
            return self::withRootVariableOfDimDefinedAndNonNull($container_node, $this->context);
        }
        return $this->updateDimExpressionWithConditionalFilter(
            $node,
            $this->context,
            static function (UnionType $type): bool {
                foreach ($type->getRealTypeSet() as $single_type) {
                    if ($single_type->isPossiblyFalsey()) {
                        return true;
                    }
                }
                return $type->containsFalsey() || !$type->hasRealTypeSet();
            },
            static function (UnionType $type): UnionType {
                return $type->nonFalseyClone();
            },
            false,
            false
        );
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitInstanceof(Node $node): Context
    {
        //$this->checkVariablesDefined($node);
        // Only look at things of the form
        // `$variable instanceof ClassName`
        $context = $this->context;
        $class_node = $node->children['class'];
        if (!($class_node instanceof Node)) {
            return $context;
        }
        $expr_node = $node->children['expr'];
        if (!($expr_node instanceof Node)) {
            return $context;
        }
        if ($expr_node->kind !== ast\AST_VAR) {
            // `$x?->method() instanceof SomeClass` implies that `$x` is not null
            $context = $this->removeNullFromNullsafeReceivers($expr_node, $context);
            return $this->modifyComplexExpression(
                $expr_node,
                /**
                 * @param list<mixed> $args
                 */
                function (CodeBase $code_base, Context $context, Variable $variable, array $args) use ($class_node): void {
                    $this->setInstanceofVariableType($variable, $class_node);
                },
                $context,
                []
            );
        }

        try {
            // Get the variable we're operating on
            $variable = $this->getVariableFromScope($expr_node, $context);
            if (\is_null($variable)) {
                return $context;
            }
            // Make a copy of the variable
            $variable = clone($variable);
            $this->setInstanceofVariableType($variable, $class_node);
            // Overwrite the variable with its new type
            $context = $context->withScopeVariable(
                $variable
            );
        } catch (IssueException $exception) {
            Issue::maybeEmitInstance($this->code_base, $context, $exception->getIssueInstance());
        } catch (\Exception) {
            // Swallow it
        }

        return $context;
    }

    /**
     * @return UnionType the classes that the strings of this type name, if all of them are `class-string<T>` with a T
     * (a class, or a template type). Empty if the type has anything else, such as `string` or `class-string`.
     */
    private static function classTypesOfClassStrings(UnionType $type): UnionType
    {
        $result = UnionType::empty();
        foreach ($type->getTypeSet() as $inner_type) {
            if (!($inner_type instanceof ClassStringType)) {
                return UnionType::empty();
            }
            $class_type = $inner_type->getClassUnionType();
            if ($class_type->isEmpty()) {
                return UnionType::empty();
            }
            $result = $result->withUnionType($class_type);
        }
        return $result;
    }

    /**
     * @param UnionType $old_type the type of a value
     * @param UnionType $template_type a template type that the value is an instance of
     * @return UnionType the intersection of each class of $old_type with the template type,
     * or the template type if $old_type has something that is not a class (`object`, `mixed`) or has no object types.
     */
    private function narrowedToTemplateType(UnionType $old_type, UnionType $template_type): UnionType
    {
        $template = $template_type->getTypeSet()[0];
        $new_type_set = [];
        foreach ($old_type->getTypeSet() as $type) {
            if ($type === $template || $type->withIsNullable(false) === $template) {
                $new_type_set[] = $template;
                continue;
            }
            if (!$type->isPossiblyObject()) {
                continue;
            }
            // (An intersection type is a class as well: `Stub&Extra` is then `T&Stub&Extra`)
            // (And another template type: `U` is then `U&T`)
            if (!$type->isObjectWithKnownFQSEN() && !($type instanceof IntersectionType) && !($type instanceof TemplateType)) {
                return $template_type;
            }
            $new_type_set[] = IntersectionType::createFromTypes([$type->withIsNullable(false), $template], $this->code_base, $this->context);
        }
        if (!$new_type_set) {
            return $template_type;
        }
        // The real type is an object, and not null: what the real type could be of that.
        $real_type_set = [];
        foreach ($old_type->getRealTypeSet() as $type) {
            if ($type instanceof MixedType) {
                $real_type_set = [];
                break;
            }
            if ($type->isPossiblyObject()) {
                $real_type_set[] = $type->withIsNullable(false);
            }
        }
        return UnionType::of($new_type_set, $real_type_set ?: [ObjectType::instance(false)]);
    }

    /**
     * Modifies the union type of $variable in place
     */
    private function setInstanceofVariableType(Variable $variable, Node $class_node): void
    {
        // Get the type that we're checking it against
        $type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $class_node
        );
        // `$x instanceof $class`, where $class is a `class-string<T>`: $x is a T.
        // (For any other value of $class, $x is an object, or an instance of the class of an object in $class)
        $object_types = $class_node->kind !== ast\AST_NAME ? self::classTypesOfClassStrings($type) : UnionType::empty();
        if ($object_types->typeCount() > 1 && $object_types->hasTemplateTypeRecursive()) {
            // `class-string<T>|class-string<U>`: $x is one of them, which is not combined with what it already was. As for a plain string.
            $object_types = UnionType::empty();
        }
        if ($object_types->isEmpty()) {
            $object_types = $type->objectTypesStrict();
        } elseif ($object_types->typeCount() === 1 && $object_types->getTypeSet()[0] instanceof TemplateType) {
            // A template type: $x is that, and what it already was (`T&Stub`).
            $variable->setUnionType($this->narrowedToTemplateType($variable->getUnionType(), $object_types));
            return;
        }
        if (!$object_types->isEmpty()) {
            // We know that the variable is the provided object type (or a subclass)
            // See https://secure.php.net/instanceof -

            // Add the type to the variable
            $variable->setUnionType(self::calculateNarrowedUnionType($this->code_base, $this->context, $variable->getUnionType(), $object_types));
        } else {
            // We know that variable is some sort of object if this condition is true.
            if ($class_node->kind !== ast\AST_NAME &&
                    !$type->canCastToUnionType(StringType::instance(false)->asPHPDocUnionType(), $this->code_base)) {
                Issue::maybeEmit(
                    $this->code_base,
                    $this->context,
                    Issue::TypeInvalidInstanceof,
                    $this->context->getLineNumberStart(),
                    ASTReverter::toShortString($class_node),
                    (string)$type->asNonLiteralType()
                );
            }
            self::analyzeIsObjectAssertion($variable);
        }
    }

    /**
     * E.g. Given subclass1|subclass2|false and base_class/base_interface, returns subclass1|subclass2
     * E.g. Given subclass1|mixed|false and base_class/base_interface, returns base_class/base_interface
     */
    public static function calculateNarrowedUnionType(CodeBase $code_base, Context $context, UnionType $old_type, UnionType $asserted_object_type): UnionType
    {
        $asserted_object_type_instance = null;
        if ($asserted_object_type->typeCount() === 1) {
            $asserted_object_type_instance = $asserted_object_type->getTypeSet()[0];
            if (!$asserted_object_type_instance || !$asserted_object_type_instance->isObjectWithKnownFQSEN()) {
                $asserted_object_type_instance = null;
            }
        }
        $new_type_set = [];
        // The intersections `T&B` that this narrowing creates for the members T that are not a B
        $created_intersections = [];
        foreach ($old_type->getTypeSet() as $type) {
            if ($type instanceof MixedType) {
                // MixedType can cast to other types
                return $asserted_object_type;
            }
            if (!$type->isPossiblyObject()) {
                // ignore non-object types
                continue;
            }
            if ($type->isObject() && !$type->hasObjectWithKnownFQSEN()) {
                // Anything that can cast to $asserted_object_type should become $asserted_object_type
                return $asserted_object_type;
            }
            $type = $type->withIsNullable(false);
            if (!$type->asPHPDocUnionType()->canCastToDeclaredType($code_base, (clone $context)->withStrictTypes(1), $asserted_object_type)) {
                // This isn't on a common type hierarchy
                continue;
            }
            if (!$type->asPHPDocUnionType()->canCastToUnionType($asserted_object_type, $code_base)) {
                if (!$asserted_object_type_instance) {
                    return $asserted_object_type; // same as $intersection
                }
                $intersection = IntersectionType::createFromTypes([$type, $asserted_object_type_instance], $code_base, $context);
                if (!$intersection instanceof IntersectionType) {
                    // The variable includes a base class of the asserted type.
                    return $asserted_object_type; // same as $intersection
                }
                $new_type_set[] = $intersection;
                $created_intersections[] = $intersection;
            } else {
                $new_type_set[] = $type;
            }
        }
        if (!$new_type_set) {
            return $asserted_object_type;
        }
        $new_type_set = self::removeIntersectionsSubsumedByAssertedType($code_base, $new_type_set, $asserted_object_type_instance, $created_intersections);
        if (!$asserted_object_type->hasRealTypeSet()) {
            return UnionType::of($new_type_set, $old_type->getRealTypeSet());
        }
        $new_real_type_set = [];
        $created_real_intersections = [];
        foreach ($old_type->getRealTypeSet() as $type) {
            if ($type instanceof MixedType) {
                // MixedType can cast to other types
                return UnionType::of($new_type_set, $old_type->getRealTypeSet());
            }
            if (!$type->isPossiblyObject()) {
                // ignore non-object types
                continue;
            }
            if ($type->isObject() && !$type->hasObjectWithKnownFQSEN()) {
                // Anything that can cast to $asserted_object_type should become $asserted_object_type
                return UnionType::of($new_type_set, $old_type->getRealTypeSet());
            }
            $type = $type->withIsNullable(false);
            if (!$type->asPHPDocUnionType()->canCastToDeclaredType($code_base, (clone $context)->withStrictTypes(1), $asserted_object_type)) {
                // This isn't on a common type hierarchy
                continue;
            }
            if (!$type->asPHPDocUnionType()->canCastToUnionType($asserted_object_type, $code_base)) {
                if (!$asserted_object_type_instance) {
                    continue;
                }
                $intersection = IntersectionType::createFromTypes([$type, $asserted_object_type_instance], $code_base, $context);
                if (!$intersection instanceof IntersectionType) {
                    // The variable includes a base class of the asserted type.
                    continue;
                }
                $new_real_type_set[] = $intersection;
                $created_real_intersections[] = $intersection;
            } else {
                $new_real_type_set[] = $type;
            }
        }
        return UnionType::of($new_type_set, self::removeIntersectionsSubsumedByAssertedType($code_base, $new_real_type_set, $asserted_object_type_instance, $created_real_intersections) ?: $asserted_object_type->getRealTypeSet());
    }

    /**
     * When narrowing `A|B` with `instanceof B`, the result would be `(A&B)|B`, which is equivalent to `B`.
     * Drop the intersection types that this narrowing created (`A&B` for a member A that was not a B)
     * when the asserted type itself is in the result (see isAssertedClassWithWidestTemplateParameters() for generic classes),
     * so that method calls are not checked against A's methods.
     *
     * Intersections that were already in the original type (e.g. `Marker&Box<string>` in `(Marker&Box<string>)|Box<int>`)
     * are kept, and so is the intersection when only a subtype of the asserted type is in the result: `(A&B)|SubB` stays as it is.
     *
     * @param list<Type> $type_set
     * @param list<IntersectionType> $created_intersections the intersections created by this narrowing
     * @return list<Type>
     */
    private static function removeIntersectionsSubsumedByAssertedType(CodeBase $code_base, array $type_set, ?Type $asserted_object_type_instance, array $created_intersections): array
    {
        if (!$asserted_object_type_instance || !$created_intersections || \count($type_set) < 2) {
            return $type_set;
        }
        $has_asserted_type = false;
        foreach ($type_set as $type) {
            if (!$type instanceof IntersectionType && self::isAssertedClassWithWidestTemplateParameters($code_base, $type, $asserted_object_type_instance)) {
                $has_asserted_type = true;
                break;
            }
        }
        if (!$has_asserted_type) {
            return $type_set;
        }
        $result = [];
        foreach ($type_set as $type) {
            if ($type instanceof IntersectionType && \in_array($type, $created_intersections, true)) {
                continue;
            }
            $result[] = $type;
        }
        return $result;
    }

    /**
     * True if $type is the class of $asserted_object_type_instance (with any nullability), and it is known to be any instance of that class:
     * it has no template parameters, or each of its template parameters is the widest type that the class allows
     * (the bound of the template type or `mixed`).
     *
     * E.g. for `@template T of Entity`, `SaveHook<Entity>` is any `SaveHook`, so `(CreateHook&SaveHook)|SaveHook<Entity>` is `SaveHook<Entity>`.
     * `Box<int>` for a `@template T` is not: `(Marker&Box)|Box<int>` can be a `Box<string>` that implements `Marker`.
     */
    private static function isAssertedClassWithWidestTemplateParameters(CodeBase $code_base, Type $type, Type $asserted_object_type_instance): bool
    {
        if ($type === $asserted_object_type_instance) {
            return true;
        }
        if (!$type->isObjectWithKnownFQSEN() || $type instanceof IntersectionType
            || \strcasecmp($type->getNamespace(), $asserted_object_type_instance->getNamespace()) !== 0
            || \strcasecmp($type->getName(), $asserted_object_type_instance->getName()) !== 0) {
            return false;
        }
        $template_parameter_type_list = $type->getTemplateParameterTypeList();
        if (!$template_parameter_type_list) {
            return true;
        }
        try {
            $fqsen = FullyQualifiedClassName::fromType($type);
        } catch (FQSENException) {
            return false;
        }
        if (!$code_base->hasClassWithFQSEN($fqsen)) {
            return false;
        }
        $template_types = \array_values($code_base->getClassByFQSEN($fqsen)->getTemplateTypeMap());
        foreach ($template_parameter_type_list as $i => $parameter_type) {
            // Only plain `mixed` covers every instantiation.
            // `non-null-mixed`, `T[]` or a template type `T` (which a caller may bind to anything) are restrictions,
            // and are compared against the bound below.
            foreach ($parameter_type->getTypeSet() as $inner_type) {
                if (\get_class($inner_type) === MixedType::class) {
                    continue 2;
                }
            }
            $bound = ($template_types[$i] ?? null)?->getBoundUnionType();
            if (!$bound || !$bound->isEqualTo($parameter_type)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param Variable $variable (Node argument in a call to is_object)
     */
    private static function analyzeIsObjectAssertion(Variable $variable): void
    {
        // Change the type to match is_object relationship
        // If we already have the `object` type or generic object types, then keep those
        // (E.g. T|false becomes T, T[]|iterable|null becomes Traversable, object|bool becomes object)
        $variable->setUnionType($variable->getUnionType()->objectTypesStrict());
    }

    /**
     * This function is called once, and returns closures to modify the types of variables.
     *
     * This contains Phan's logic for inferring the resulting union types of variables, e.g. in \is_array($x).
     *
     * @return array<string,Closure> - The closures to call for a given global function
     * @phan-return array<string,Closure(CodeBase, Context, Variable, array):void>
     */
    private static function initTypeModifyingClosuresForVisitCall(): array
    {
        $make_direct_assertion_callback = static function (string $union_type_string): Closure {
            $asserted_union_type = UnionType::fromFullyQualifiedRealString(
                $union_type_string
            );
            /**
             * @param list<Node|string|int|float> $args
             */
            return static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $args) use ($asserted_union_type): void {
                // Otherwise, overwrite the type for any simple
                // primitive types.
                $variable->setUnionType($asserted_union_type);
            };
        };

        /**
         * @param list<Node|mixed> $args
         */
        $array_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args): void {
            // Change the type to match the is_array relationship
            // If we already have generic array types, then keep those
            // (E.g. T[]|false becomes T[], ?array|null becomes array, callable becomes callable-array)
            $variable->setUnionType($variable->getUnionType()->arrayTypesStrictCast());
        };

        /**
         * @param list<Node|mixed> $args
         */
        $list_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args): void {
            // Change the type to match the array_is_list relationship
            // If we already have generic array types, then keep those
            // (E.g. T[]|false becomes T[], ?array|null becomes array, callable becomes callable-array)
            $variable->setUnionType($variable->getUnionType()->listTypesStrictCast());
        };

        /**
         * @param list<Node|mixed> $args
         */
        $object_callback = static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $args): void {
            self::analyzeIsObjectAssertion($variable);
        };
        /**
         * @param list<Node|mixed> $args
         */
        $is_a_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args) use ($object_callback): void {
            $real_class_name = $args[1] ?? null;
            if ($real_class_name instanceof Node) {
                $class_name = UnionTypeVisitor::unionTypeFromNode($code_base, $context, $real_class_name)->asSingleScalarValueOrNull();
            } else {
                $class_name = $real_class_name;
            }
            if (!\is_string($class_name)) {
                // Limit the types of $variable to an object if we can't infer the class name.
                $object_callback($code_base, $context, $variable, $args);
                return;
            }
            try {
                $fqsen = FullyQualifiedClassName::fromFullyQualifiedString($class_name);
            } catch (FQSENException) {
                throw new IssueException(Issue::fromType(Issue::TypeComparisonToInvalidClass)(
                    $context->getFile(),
                    $context->getLineNumberStart(),
                    [StringUtil::encodeValue($class_name)]
                ));
            }
            // TODO: validate argument
            $class_type = \is_string($real_class_name) ? $fqsen->asType()->asRealUnionType() : $fqsen->asType()->asPHPDocUnionType();
            $variable->setUnionType(self::calculateNarrowedUnionType($code_base, $context, $variable->getUnionType(), $class_type));
        };

        /**
         * @return Closure(CodeBase,Context,Variable,array):void
         */
        $make_callback = static function (string $extract_types, UnionType $default_if_empty, bool $allow_undefined = false): Closure {
            $method = new ReflectionMethod(UnionType::class, $extract_types);
            /**
             * @param list<Node|mixed> $args
             * @suppress PhanPluginUnknownObjectMethodCall can't analyze ReflectionMethod
             */
            return static function (CodeBase $code_base, Context $context, Variable $variable, array $args) use ($method, $default_if_empty, $allow_undefined): void {
                // Change the type to match the is_a relationship
                // If we already have possible callable types, then keep those
                // (E.g. Closure|false becomes Closure)
                $union_type = $variable->getUnionType();
                $new_type = $method->invoke($union_type);
                if ($new_type->isEmpty()) {
                    // If there are no inferred types, or the only type we saw was 'null',
                    // assume there this can be any possible scalar.
                    // (Excludes `resource`, which is technically a scalar)
                    $new_type = $default_if_empty;
                } else {
                    // Add the missing type set before making the non-nullable clone.
                    // Otherwise, it'd have the real type set non-null-mixed.
                    if (!$new_type->hasRealTypeSet()) {
                        $new_type = $new_type->withRealTypeSet($default_if_empty->getRealTypeSet());
                    }
                    $new_type = $new_type->nonNullableClone();
                    if (!$allow_undefined) {
                        $new_type = $new_type->withIsPossiblyUndefined(false);
                    }
                }
                $variable->setUnionType($new_type);
            };
        };

        /**
         * @param list<Node|mixed> $args
         */
        $iterable_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args): void {
            // Change the type to match the is_iterable relationship
            // If we already have generic array types or Traversable, then keep those
            // (E.g. T[]|false becomes T[], ?array|null becomes array, callable becomes iterable, object becomes \Traversable)
            $variable->setUnionType($variable->getUnionType()->withStaticResolvedInContext($context)->iterableTypesStrictCast($code_base));
        };
        /**
         * @param list<Node|mixed> $args
         */
        $countable_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args): void {
            // Change the type to match the is_countable relationship
            // If we already have possible countable types, then keep those
            // (E.g. ?ArrayObject|false becomes ArrayObject)
            $variable->setUnionType($variable->getUnionType()->withStaticResolvedInContext($context)->countableTypesStrictCast($code_base, $context));
        };
        /**
         * @param list<Node|mixed> $args
         */
        $has_count_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args): void {
            // Change the type to match the is_countable relationship
            // If we already have possible countable types, then keep those
            // (E.g. ?ArrayObject|false becomes ArrayObject)
            $old_type = $variable->getUnionType();
            if ($old_type->isEmpty() || $old_type->hasTypeMatchingCallback(static fn(Type $type): bool => $type instanceof MixedType || ($type->isObject() && !$type->hasObjectWithKnownFQSEN()))) {
                // count() accepts Countable|array, but a value of unknown type that count() accepts is not just a Countable
                // (it is an object with other methods, e.g. a collection). Don't replace the unknown type with Countable.
                // (is_countable() is a type check and narrows)
                if (!$old_type->isEmpty()) {
                    $variable->setUnionType($old_type->nonFalseyClone());
                }
                return;
            }
            $variable->setUnionType(
                $old_type
                ->withStaticResolvedInContext($context)
                ->countableTypesStrictCast($code_base, $context)
                ->nonFalseyClone()
            );
        };
        /**
         * TODO: Combine with $make_callback
         * @param list<Node|mixed> $args
         */
        $callable_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $args): void {
            // Change the type to match the is_countable relationship
            // If we already have possible countable types, then keep those
            // (E.g. ?ArrayObject|false becomes ArrayObject)
            $new_type = $variable->getUnionType()->callableTypes($code_base);
            $default_if_empty = CallableType::instance(false)->asRealUnionType();
            if ($new_type->isEmpty()) {
                // If there are no inferred types, or the only type we saw was 'null',
                // assume there this can be any possible scalar.
                // (Excludes `resource`, which is technically a scalar)
                //
                // FIXME move this to PostOrderAnalysisVisitor so that all expressions can be analyzed, not just variables?
                $new_type = $default_if_empty;
            } else {
                // Add the missing type set before making the non-nullable clone.
                // Otherwise, it'd have the real type set non-null-mixed.
                if (!$new_type->hasRealTypeSet()) {
                    $new_type = $new_type->withRealTypeSet($default_if_empty->getRealTypeSet());
                }
                $new_type = $new_type->nonNullableClone()->withIsPossiblyUndefined(false);
            }
            $variable->setUnionType($new_type);
        };
        $class_exists_callback = $make_callback('classStringTypes', ClassStringType::instance(false)->asRealUnionType());
        $method_exists_callback = $make_callback('classStringOrObjectTypes', UnionType::fromFullyQualifiedRealString('class-string|object'));
        /** @return void */
        $bool_callback = $make_callback('boolTypes', BoolType::instance(false)->asRealUnionType());
        $int_callback = $make_callback('intTypes', IntType::instance(false)->asRealUnionType());
        $string_callback = $make_callback('stringTypes', StringType::instance(false)->asRealUnionType());
        $numeric_callback = $make_callback('numericTypes', UnionType::fromFullyQualifiedRealString('string|int|float'));
        $scalar_callback = $make_callback('scalarTypesStrict', UnionType::fromFullyQualifiedRealString('string|int|float|bool'));

        // Note: LiteralIntType exists, but LiteralFloatType doesn't, which is why these are different.
        $float_callback = $make_direct_assertion_callback('float');
        $null_type = UnionType::fromFullyQualifiedRealString('null');
        /**
         * @param list<Node|mixed> $args
         */
        $null_callback = static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $args) use ($null_type): void {
            if (!self::isImpossibleNullOrFalse($variable->getUnionType(), $null_type, false)) {
                $variable->setUnionType($null_type);
            }
        };
        // Note: isset() is handled in visitIsset()

        return [
            'class_exists' => $class_exists_callback,
            'count' => $has_count_callback,  // handle `if (count($x))` but not yet `if (count($x) > 0)`
            'interface_exists' => $class_exists_callback,  // Currently, there's just class-string, not trait-string or interface-string.
            'trait_exists' => $class_exists_callback,
            'method_exists' => $method_exists_callback,
            'array_is_list' => $list_callback,
            'is_a' => $is_a_callback,
            'is_array' => $array_callback,
            'is_bool' => $bool_callback,
            'is_callable' => $callable_callback,
            'is_countable' => $countable_callback,
            'is_double' => $float_callback,
            'is_float' => $float_callback,
            'is_int' => $int_callback,
            'is_integer' => $int_callback,
            'is_iterable' => $iterable_callback,  // TODO: Could keep basic array types and classes extending iterable
            'is_long' => $int_callback,
            'is_null' => $null_callback,
            'is_numeric' => $numeric_callback,
            'is_object' => $object_callback,
            'is_real' => $float_callback,
            'is_resource' => $make_direct_assertion_callback('resource'),
            'is_scalar' => $scalar_callback,
            'is_string' => $string_callback,
        ];
    }

    /**
     * @return bool whether a call of is_callable() with the arguments $args may pass a true `$syntax_only`:
     * then is_callable() only checks that the value has the form of a callable, not that the method exists.
     */
    private static function mayCheckCallableSyntaxOnly(Node $args): bool
    {
        foreach ($args->children as $i => $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_UNPACK) {
                return true;
            }
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                if (\strcasecmp((string)$arg->children['name'], 'syntax_only') !== 0) {
                    continue;
                }
                $arg = $arg->children['expr'];
            } elseif ($i !== 1) {
                continue;
            }
            // $arg is the value of $syntax_only: anything but a literal false may be true
            if (!self::isFalseLiteral($arg)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Node|string|int|float|null $node
     */
    private static function isFalseLiteral(Node|string|int|float|null $node): bool
    {
        if (!$node instanceof Node || $node->kind !== ast\AST_CONST) {
            return false;
        }
        $name_node = $node->children['name'];
        return $name_node instanceof Node && \strcasecmp((string)$name_node->children['name'], 'false') === 0;
    }

    /**
     * Look at elements of the form `is_array($v)` and modify
     * the type of the variable.
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitCall(Node $node): Context
    {
        // The closures of ConditionalCallCapability plugins run after Phan's own narrowing.
        $context = ConditionalCallAnalyzer::analyze($this->code_base, $this->analyzeCall($node), $node, false, $this->is_operand_of_strict_inequality);
        $name_node = $node->children['expr'];
        $is_property_exists = $name_node instanceof Node && $name_node->kind === ast\AST_NAME && \strcasecmp((string)$name_node->children['name'], 'property_exists') === 0;
        if ($is_property_exists || ($name_node instanceof Node && $name_node->kind === ast\AST_NAME && \strcasecmp((string)$name_node->children['name'], 'method_exists') === 0)) {
            $args = $node->children['args']->children ?? [];
            $method_name = $args[1] ?? null;
            if ($method_name instanceof Node && \count($args) === 2) {
                // `$m = 'getResponse'; if (method_exists($e, $m)) { $e->$m(); }`: use the value of a single literal string
                try {
                    $method_name = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $method_name, false)->asSingleScalarValueOrNull();
                } catch (IssueException) {
                    $method_name = null;
                }
            }
            if (\count($args) === 2 && \is_string($method_name) && $method_name !== '') {
                // `if (method_exists($e, 'getResponse')) { $e->getResponse(); }`: the method does not have to be declared
                $receiver = ContextNode::receiverOfMethodExists($this->code_base, $context, $args[0]);
                if ($receiver !== null) {
                    // `if (property_exists($this, 'name')) { return $this->name; }`: recorded with the methods, as `$` and the hex-encoded name
                    // (a method name cannot contain `$`, and unlike a method name a property name is case-sensitive)
                    $context = $context->withVariableMethodKnownToExist($receiver, $is_property_exists ? '$' . \bin2hex($method_name) : $method_name);
                }
            }
        } elseif ($name_node instanceof Node && $name_node->kind === ast\AST_NAME && \strcasecmp((string)$name_node->children['name'], 'is_callable') === 0) {
            // `if (is_callable([$this, 'setDayValues'])) { $this->setDayValues(); }`: like method_exists() for an array callable
            $callable_node = $node->children['args']->children[0] ?? null;
            if ($callable_node instanceof Node && $callable_node->kind === ast\AST_ARRAY && \count($callable_node->children) === 2
                && !self::mayCheckCallableSyntaxOnly($node->children['args'])) {
                $object_element = $callable_node->children[0] ?? null;
                $method_element = $callable_node->children[1] ?? null;
                // (Not `[...$x, 'name']`: an element can be ast\AST_UNPACK)
                if ($object_element instanceof Node && $method_element instanceof Node
                    && $object_element->kind === ast\AST_ARRAY_ELEM && $method_element->kind === ast\AST_ARRAY_ELEM
                    && $object_element->children['key'] === null && $method_element->children['key'] === null
                    && !$object_element->flags && !$method_element->flags) {
                    $method_name = $method_element->children['value'];
                    if (\is_string($method_name) && $method_name !== '' && !\str_contains($method_name, ':')) {
                        $receiver = ContextNode::receiverOfMethodExists($this->code_base, $context, $object_element->children['value']);
                        if ($receiver !== null) {
                            $context = $context->withVariableMethodKnownToExist($receiver, $method_name);
                        }
                    }
                }
            }
        }
        return $context;
    }

    /**
     * Analyzes $node as the operand of `!== false`: like __invoke(), except that the closures of ConditionalCallCapability
     * plugins only run for a call of a function or method that returns a bool.
     * `f($x) !== false` is also true if f() returns 0, so it only means that f($x) is truthy for a bool.
     */
    public function analyzeOperandOfStrictInequality(Node $node): Context
    {
        $this->is_operand_of_strict_inequality = true;
        try {
            return $this->__invoke($node);
        } finally {
            $this->is_operand_of_strict_inequality = false;
        }
    }

    /**
     * Phan's own analysis of a call of a function used as a condition (see visitCall())
     */
    private function analyzeCall(Node $node): Context
    {
        if ($node->children['args']->kind === ast\AST_CALLABLE_CONVERT) {
            // Warn about `if (strlen(...))` always being a truthy closure if redundant condition detection is enabled.
            return $this->visit($node);
        }
        // Analyze the call to the node, in case it modifies any variables (e.g. count($x = new_value()), if (preg_match(..., $matches), etc.
        // TODO: Limit this to nodes which actually contain variables or properties?
        // TODO: Only call this if the caller is also a ConditionVisitor, since BlockAnalysisVisitor would call this for ternaries and if statements already.
        // TODO: Also implement this for visitStaticCall, visitMethodCall, etc?
        $this->context = (new BlockAnalysisVisitor($this->code_base, $this->context))->__invoke($node);

        $raw_function_name = self::getFunctionName($node);
        if (!\is_string($raw_function_name)) {
            return $this->context;
        }
        // The special cases below are for global functions, not for a function of the namespace with the same name.
        // (Any other function, such as `NS\make()`, gets the checks of a function without a special case)
        $raw_function_name = self::getGlobalFunctionName($node, $this->context, $this->code_base) ?? "\\$raw_function_name";
        $args = $node->children['args']->children;
        $first_arg = $args[0] ?? null;

        // Translate the function name into the UnionType it asserts
        static $map = null;

        if ($map === null) {
            $map = self::initTypeModifyingClosuresForVisitCall();
        }
        // TODO: Check if the return value of the function is void/always truthy (e.g. object)

        $function_name = \strtolower($raw_function_name);
        switch ($function_name) {
            case 'array_key_exists':
                // @phan-suppress-next-line PhanPartialTypeMismatchArgument
                return $this->analyzeArrayKeyExists($args);
            case 'in_array':
                // @phan-suppress-next-line PhanPartialTypeMismatchArgument
                return $this->analyzeInArray($args);
            case 'defined':
                // @phan-suppress-next-line PhanPartialTypeMismatchArgument
                return $this->analyzeDefined($args);
        }

        // Only look at things of the form
        // `\is_string($variable)`
        if (!($first_arg instanceof Node && $first_arg->kind === ast\AST_VAR)) {
            $type_modification_callback = $map[$function_name] ?? null;
            if (!$type_modification_callback) {
                if (Config::getValue('redundant_condition_detection')) {
                    $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
                }
                return $this->context;
            }
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument, PhanTypeMismatchArgumentNullable
            return $this->modifyComplexExpression($first_arg, $type_modification_callback, $this->context, $args);
        }

        // Check if a class-string is potentially being used as the first argument to is_a
        if ($function_name === 'is_a' && isset($args[2])) {
            $allow_string_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $args[2])->containsTruthy();
            if ($allow_string_type) {
                // is_a("A"...) and is_a(A::class) early out in the node/var check above
                $union_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $first_arg);
                // TODO: Narrow to class-string|object in another PR (low priority)
                if (!$union_type->isObject()) {
                    if (Config::getValue('redundant_condition_detection')) {
                        $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
                    }
                    return $this->context;
                }
            }
        }

        $type_modification_callback = $map[$function_name] ?? null;
        if ($type_modification_callback === null) {
            if (Config::getValue('redundant_condition_detection')) {
                $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
            }
            return $this->context;
        }

        $context = $this->context;

        try {
            // Get the variable we're operating on
            $variable = $this->getVariableFromScope($first_arg, $context);

            if (\is_null($variable)) {
                return $context;
            }

            // Make a copy of the variable
            $variable = clone($variable);

            // Modify the types of that variable.
            $type_modification_callback($this->code_base, $context, $variable, $args);

            // Overwrite the variable with its new type in this
            // scope without overwriting other scopes
            $context = $context->withScopeVariable(
                $variable
            );
        } catch (IssueException $exception) {
            Issue::maybeEmitInstance($this->code_base, $context, $exception->getIssueInstance());
        } catch (\Exception) {
            // Swallow it (E.g. IssueException for undefined variable)
        }

        return $context;
    }

    /**
     * @param list<Node|string|int|float> $args
     */
    private function analyzeArrayKeyExists(array $args): Context
    {
        if (\count($args) !== 2) {
            return $this->context;
        }
        $var_node = $args[1];
        if (!($var_node instanceof Node)) {
            return $this->context;
        }
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $this->context,
            static function (UnionType $_): bool {
                return true;
            },
            function (UnionType $type) use ($args): UnionType {
                if ($type->hasTopLevelArrayShapeTypeInstances()) {
                    $type = $this->withSetArrayShapeTypes($type, $args[0], $this->context, false);
                }
                return $this->asTypeSupportingAccess($type, self::ACCESS_ARRAY_KEY_EXISTS);
            },
            true,
            false
        );
    }

    /**
     * @param list<Node|string|int|float> $args
     */
    private function analyzeInArray(array $args): Context
    {
        $context = $this->context;
        if (\count($args) < 2) {
            return $context;
        }
        // in_array($var, $array, [bool]) asserts that $var is a type found in the elements of $array
        // It also asserts $array is not empty
        $array_node = $args[1];
        if (!$array_node instanceof Node) {
            return $context;
        }
        if (\in_array($array_node->kind, [ast\AST_VAR, ast\AST_PROP, ast\AST_DIM], true)) {
            // in_array implies the array has at least one element, implying it is not falsey.
            $context = $this->updateVariableWithConditionalFilter(
                $array_node,
                $context,
                static function (UnionType $_): bool {
                    return true;
                },
                static function (UnionType $type): UnionType {
                    return $type->arrayTypesStrictCast()->nonFalseyClone();
                },
                true,
                false
            );
        }

        $var_node = $args[0];
        if (!($var_node instanceof Node)) {
            return $context;
        }
        $var_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $var_node);
        $array_value = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $array_node)->arrayTypesStrictCastAllowEmpty();
        $element_type = $array_value->isEmptyOrMixed() ? null : $array_value->genericArrayElementTypes(true, $this->code_base);
        if ($element_type === null || $element_type->isEmptyOrMixed()) {
            // The type of the elements is unknown: keep the type of the needle (it is defined, though, as when the elements are known:
            // otherwise a possibly undefined needle would be reported again in the code that this guards only when the type of the
            // haystack is unknown).
            return $this->withNeedleOfInArrayDefined($var_node, $var_type, $context);
        }
        $is_strict = self::isStrictInArrayCall($args);
        if (!$is_strict && !self::isLooseInArrayNarrowingSafe($var_type, $element_type)) {
            // e.g. an object with __toString() or a numeric string can be loosely equal to elements of a different type:
            // keep the type of the needle (it is defined, though).
            return $this->withNeedleOfInArrayDefined($var_node, $var_type, $context);
        }
        $new_type = self::calculateNarrowedUnionType($this->code_base, $this->context, $var_type, $element_type);
        return $this->updateVariableWithNewType($var_node, $context, $new_type, true, $is_strict);
    }

    /**
     * In the code that `in_array($var, $array)` guards, `$var` is defined, with the type it had.
     */
    private function withNeedleOfInArrayDefined(Node $var_node, UnionType $var_type, Context $context): Context
    {
        if ($var_type->isEmpty() || !$var_type->isPossiblyUndefined() || $var_node->kind !== ast\AST_VAR) {
            return $context;
        }
        return $this->updateVariableWithNewType($var_node, $context, $var_type->withIsPossiblyUndefined(false), true, false);
    }

    /**
     * Returns true if the third argument of `in_array()` (also `strict: true`) is true.
     * @param list<Node|string|int|float> $args
     */
    private static function isStrictInArrayCall(array $args): bool
    {
        $strict_arg = null;
        foreach ($args as $i => $arg) {
            if ($arg instanceof Node && $arg->kind === ast\AST_NAMED_ARG) {
                if (\strcasecmp((string)$arg->children['name'], 'strict') === 0) {
                    $strict_arg = $arg->children['expr'];
                }
            } elseif ($i === 2) {
                $strict_arg = $arg;
            }
        }
        return $strict_arg !== null && UnionTypeVisitor::checkCondUnconditionalTruthiness($strict_arg) === true;
    }

    /**
     * Returns true if a loose `in_array($needle, $haystack)` that is true shows that the needle has a type of an element of the haystack:
     * if the needle is a string (or null, when no element is falsey) and the elements are strings, or the same for ints or for objects
     * (objects are only loosely equal to objects of the same class).
     * (An object compared with strings, a mixed value, or a string compared with ints can be loosely equal to an element of another type.)
     */
    private static function isLooseInArrayNarrowingSafe(UnionType $needle_type, UnionType $element_type): bool
    {
        if ($needle_type->isEmpty()) {
            return false;
        }
        $checks = [
            static fn(Type $type): bool => $type instanceof StringType,
            static fn(Type $type): bool => $type instanceof IntType,
            static fn(Type $type): bool => $type->isObject(),
        ];
        foreach ($checks as $check) {
            foreach ($element_type->getTypeSet() as $type) {
                if (!$check($type) || $type->isNullable()) {
                    continue 2;
                }
            }
            $needle_is_nullable = false;
            foreach ($needle_type->getTypeSet() as $type) {
                if ($type instanceof NullType) {
                    $needle_is_nullable = true;
                    continue;
                }
                if (!$check($type)) {
                    continue 2;
                }
                $needle_is_nullable = $needle_is_nullable || $type->isNullable();
            }
            // null == '' and null == 0
            return !$needle_is_nullable || !$element_type->containsFalsey();
        }
        return false;
    }

    /**
     * @param list<Node|string|int|float> $args
     */
    private function analyzeDefined(array $args): Context
    {
        if (\count($args) !== 1) {
            return $this->context;
        }
        $constant_name = $args[0];
        if ($constant_name instanceof Node) {
            $constant_name = UnionTypeVisitor::unionTypeFromNode($this->code_base, $this->context, $constant_name)->asSingleScalarValueOrNullOrSelf();
        }
        if (!\is_string($constant_name)) {
            return $this->context;
        }
        $context = $this->context->withClonedScope();
        $context->addScopeVariable(new Variable(
            $context,
            self::CONSTANT_EXISTS_PREFIX . \ltrim($constant_name, '\\'),
            UnionType::empty(),
            0
        ));
        return $context;
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitEmpty(Node $node): Context
    {
        $var_node = $node->children['expr'];
        if (!($var_node instanceof Node)) {
            return $this->context;
        }
        if ($var_node->kind === ast\AST_ASSIGN) {
            // The result of an assignment is always set, so `empty($x = expr)` is equivalent to `!($x = expr)`
            return (new NegatedConditionVisitor($this->code_base, $this->context))->__invoke($var_node);
        }
        // Should always be a node for valid ASTs, tolerant-php-parser may produce invalid nodes
        if (\in_array($var_node->kind, [ast\AST_VAR, ast\AST_PROP, ast\AST_STATIC_PROP, ast\AST_DIM], true)) {
            // Don't emit notices for if (empty($x)) {}, etc. We already do that in RedundantConditionPlugin.
            $context = $this->withUnknownGlobalForEmptyDim($var_node);
            if ($var_node->kind === ast\AST_DIM) {
                $container_node = $var_node->children['expr'];
                // Reading the containers must not report issues: `empty($s['x']['k'])` is safe for any $s.
                $was_discarding_issues = Issue::$is_discarding_issues;
                Issue::$is_discarding_issues = true;
                try {
                    $are_container_types_known = !($container_node instanceof Node) || $this->areDimContainerTypesKnown($container_node, $context);
                } finally {
                    Issue::$is_discarding_issues = $was_discarding_issues;
                }
                if (!$are_container_types_known) {
                    // e.g. `empty($row['k'])` where $row is mixed (it may be null, a string or an ArrayAccess object):
                    // don't replace the type of the container with an array shape, the same as for `if (!$row['k'])`.
                    return $context;
                }
            }
            return $this->removeTruthyFromVariable($var_node, $context, true, true);
        }
        $this->checkVariablesDefinedInIsset($var_node);
        return $this->context;
    }

    /**
     * For `empty($x['key'])` in the global scope, where `$x` does not exist yet, define `$x` with an unknown type.
     *
     * The negation `!empty($x['key'])` defines `$x` as a non-empty array (NegatedConditionVisitor::checkComplexNegatedEmpty()).
     * Without this, `$x` would exist on only that branch, and merging the branches would keep the non-empty array type
     * after the `if` on the path where the condition was false. (Like getVariableFromScope() does for `empty($x)`)
     */
    private function withUnknownGlobalForEmptyDim(Node $var_node): Context
    {
        $context = $this->context;
        if ($var_node->kind !== ast\AST_DIM || !$context->isInGlobalScope()) {
            return $context;
        }
        do {
            $var_node = $var_node->children['expr'];
        } while ($var_node instanceof Node && $var_node->kind === ast\AST_DIM);
        if (!$var_node instanceof Node || $var_node->kind !== ast\AST_VAR) {
            return $context;
        }
        $var_name = $var_node->children['name'];
        if (!\is_string($var_name) || $context->getScope()->hasVariableWithName($var_name) || Variable::isHardcodedVariableInScopeWithName($var_name, true)) {
            return $context;
        }
        return $context->withScopeVariable(new Variable($context->withLineNumberStart($var_node->lineno), $var_name, UnionType::empty(), 0));
    }

    /**
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitExprList(Node $node): Context
    {
        $children = $node->children;
        $count = \count($children);
        if ($count > 1) {
            foreach ($children as $sub_node) {
                --$count;
                if ($count > 0 && $sub_node instanceof Node) {
                    $this->checkVariablesDefined($sub_node);
                }
            }
        }
        // Only analyze the last expression in the expression list for conditions.
        $last_expression = \end($node->children);
        if ($last_expression instanceof Node) {
            return $this->__invoke($last_expression);
        } else {
            // Other code should warn about this invalid AST
            return $this->context;
        }
    }

    /**
     * Useful for analyzing `if ($x = foo() && $x->method())`
     * TODO: Remove empty/false/null types from $x
     *
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitAssign(Node $node): Context
    {
        $context = (new PostOrderAnalysisVisitor($this->code_base, $this->context, []))->visitAssign($node, true);
        $left = $node->children['var'];
        if (!($left instanceof Node)) {
            // Other code should warn about this invalid AST
            return $context;
        }
        if ($left->kind === ast\AST_ARRAY) {
            $expr_node = $node->children['expr'];
            if ($expr_node instanceof Node) {
                return (new self($this->code_base, $context))->__invoke($expr_node);
            }
            return $context;
        }
        return (new self($this->code_base, $context))->__invoke($left);
    }

    /**
     * Useful for analyzing `if ($x = foo() && $x->method())`
     * TODO: Remove empty/false/null types from $x
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitAssignRef(Node $node): Context
    {
        $context = (new BlockAnalysisVisitor($this->code_base, $this->context))->visitAssignRef($node);
        $left = $node->children['var'];
        if (!($left instanceof Node)) {
            // TODO: Ensure this always warns
            return $context;
        }
        return (new self($this->code_base, $context))->__invoke($left);
    }

    /**
     * Update the variable represented by $expression to have the type $type.
     */
    public static function updateToHaveType(CodeBase $code_base, Context $context, Node $expression, UnionType $type): Context
    {
        $cv = new ConditionVisitor($code_base, $context);
        return $cv->analyzeBinaryConditionPattern(
            $expression,
            0,
            new HasTypeCondition($type)
        );
    }

    /**
     * Returns a context where $expression has the type $type, keeping the types that it already has if they are subtypes of $type.
     * (updateToHaveType() replaces the type)
     */
    public static function updateToHaveNarrowedType(CodeBase $code_base, Context $context, Node $expression, UnionType $type): Context
    {
        $cv = new ConditionVisitor($code_base, $context);
        return $cv->analyzeBinaryConditionPattern(
            $expression,
            0,
            new NarrowsToTypeCondition($type)
        );
    }

    /**
     * Update the variable represented by $expression to not have the type $type.
     */
    public static function updateToNotHaveType(CodeBase $code_base, Context $context, Node $expression, UnionType $type): Context
    {
        $cv = new ConditionVisitor($code_base, $context);
        return $cv->analyzeBinaryConditionPattern(
            $expression,
            0,
            new NotHasTypeCondition($type)
        );
    }
}
