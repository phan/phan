<?php

declare(strict_types=1);

namespace Phan\Analysis;

use AssertionError;
use ast;
use ast\flags;
use ast\Node;
use Closure;
use Phan\AST\ContextNode;
use Phan\AST\UnionTypeVisitor;
use Phan\AST\Visitor\KindVisitorImplementation;
use Phan\BlockAnalysisVisitor;
use Phan\CodeBase;
use Phan\Config;
use Phan\Exception\IssueException;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\Variable;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\IntersectionType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\IterableType;
use Phan\Language\Type\MixedType;
use Phan\Language\Type\ArrayShapeType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ResourceType;
use Phan\Language\Type\ScalarType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TrueType;
use Phan\Language\UnionType;
use Phan\Language\UnionTypeBuilder;

/**
 * A visitor that takes a Context and a Node for a condition and returns a Context that has been updated with the negation of that condition.
 */
class NegatedConditionVisitor extends KindVisitorImplementation implements ConditionVisitorInterface
{
    // TODO: if (a || b || c || d) might get really slow, due to creating both ConditionVisitor and NegatedConditionVisitor
    use ConditionVisitorUtil;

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
            $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, true);
        }
        return $this->context;
    }

    /**
     * Check if variables from within a generic condition are defined.
     * @param Node $node
     * A node to parse
     */
    private function checkVariablesDefined(Node $node): void
    {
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
     * @param Node $node
     * A node to parse
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitBinaryOp(Node $node): Context
    {
        $flags = $node->flags ?? 0;
        switch ($flags) {
            case flags\BINARY_BOOL_OR:
                return $this->analyzeShortCircuitingOr($node->children['left'], $node->children['right']);
            case flags\BINARY_BOOL_AND:
                return $this->analyzeShortCircuitingAnd($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_IDENTICAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeNotIdentical($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_EQUAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeNotEqual($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_NOT_IDENTICAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeIdentical($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_NOT_EQUAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeEqual($node->children['left'], $node->children['right']);
            case flags\BINARY_IS_GREATER:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeCompared($node->children['left'], $node->children['right'], flags\BINARY_IS_SMALLER_OR_EQUAL);
            case flags\BINARY_IS_GREATER_OR_EQUAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeCompared($node->children['left'], $node->children['right'], flags\BINARY_IS_SMALLER);
            case flags\BINARY_IS_SMALLER:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeCompared($node->children['left'], $node->children['right'], flags\BINARY_IS_GREATER_OR_EQUAL);
            case flags\BINARY_IS_SMALLER_OR_EQUAL:
                $this->checkVariablesDefined($node);
                return $this->analyzeAndUpdateToBeCompared($node->children['left'], $node->children['right'], flags\BINARY_IS_GREATER);
            case flags\BINARY_COALESCE:
                $this->checkVariablesDefined($node);
                $empty_node = $this->coalesceWithFalseyDefaultAsEmptyNode($node);
                if ($empty_node) {
                    // `if (!($x['key'] ?? null))` is equivalent to `if (empty($x['key']))`
                    return (new ConditionVisitor($this->code_base, $this->context))->visitEmpty($empty_node);
                }
                return $this->context;
            default:
                $this->checkVariablesDefined($node);
                return $this->context;
        }
    }

    /**
     * Helper method
     * @param Node|string|int|float $left
     * a Node or non-node to parse (possibly an AST literal)
     *
     * @param Node|string|int|float $right
     * a Node or non-node to parse (possibly an AST literal)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * analyzing the negation of the short-circuiting and.
     *
     * @suppress PhanSuspiciousTruthyString deliberate cast of literal to boolean
     */
    private function analyzeShortCircuitingAnd(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        // Analyze expressions such as if (!(is_string($x) || is_int($x)))
        // which would be equivalent to if (!is_string($x)) { if (!is_int($x)) { ... }}

        // Aside: If left/right is not a node, left/right is a literal such as a number/string, and is either always truthy or always falsey.
        // Inside of this conditional may be dead or redundant code.

        // Aside: If left/right is not a node, left/right is a literal such as a number/string, and is either always truthy or always falsey.
        // Inside of this conditional may be dead or redundant code.
        if (!($left instanceof Node)) {
            if (!$left) {
                return $this->context;
            }
            if (!$right instanceof Node) {
                return $this->context;
            }
            return $this($right);
        }
        if (!($right instanceof Node)) {
            if (!$right) {
                return $this->context;
            }
            return $this($left);
        }
        $code_base = $this->code_base;
        $context = $this->context;
        $left_false_context = (new NegatedConditionVisitor($code_base, $context))($left);
        $left_true_context = (new ConditionVisitor($code_base, $context))($left);
        // We analyze the right-hand side of `cond($x) && cond2($x)` as if `cond($x)` was true.
        // (Without reporting issues in `PHP_VERSION_ID < 80000 && expr`, where expr cannot run on any targeted PHP version)
        $right_false_context = PHPVersionGuard::evaluate($code_base, $context, $left) === false
            ? PHPVersionGuard::withHiddenIssues(static fn(): Context => (new NegatedConditionVisitor($code_base, $left_true_context))($right))
            : (new NegatedConditionVisitor($code_base, $left_true_context))($right);
        // When the NegatedConditionVisitor is false, at least one of the left or right contexts must be false.
        // (NegatedConditionVisitor returns a context for when the input Node's value was falsey)
        return (new ContextMergeVisitor($context, [$left_false_context, $right_false_context], $this->code_base))->combineChildContextList();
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
     * analyzing the negation of the short-circuiting or.
     */
    private function analyzeShortCircuitingOr(Node|float|int|string $left, Node|float|int|string $right): Context
    {
        // Analyze expressions such as if (!(is_string($x) || is_int($x)))
        // which would be equivalent to if (!is_string($x)) { if (!is_int($x)) { ... }}

        // Aside: If left/right is not a node, left/right is a literal such as a number/string, and is either always truthy or always falsey.
        // Inside of this conditional may be dead or redundant code.
        if ($left instanceof Node) {
            $this->context = $this($left);
            if ($right instanceof Node && PHPVersionGuard::evaluate($this->code_base, $this->context, $left) === true) {
                // In `PHP_VERSION_ID >= 80000 || expr`, expr cannot run on any targeted PHP version.
                return PHPVersionGuard::withHiddenIssues(fn(): Context => $this($right));
            }
        }
        if ($right instanceof Node) {
            return $this($right);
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
    public function visitUnaryOp(Node $node): Context
    {
        $expr_node = $node->children['expr'];
        $flags = $node->flags;
        if ($flags !== flags\UNARY_BOOL_NOT) {
            if (Config::getValue('redundant_condition_detection')) {
                $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, true);
            }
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
            // The negated version of a NegatedConditionVisitor is a ConditionVisitor.
            return (new ConditionVisitor($this->code_base, $this->context))($expr_node);
        } elseif (Config::getValue('redundant_condition_detection')) {
            // Check `scalar` of `if (!scalar)`
            $this->checkRedundantOrImpossibleTruthyCondition($expr_node, $this->context, null, false);
        }
        return $this->context;
    }

    /**
     * Look at elements of the form `is_array($v)` and modify
     * the type of the variable to negate that check.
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
        return ConditionalCallAnalyzer::analyze($this->code_base, $this->analyzeCall($node), $node, true, $this->is_operand_of_strict_inequality);
    }

    /**
     * Analyzes $node as the operand of `!== true`: like __invoke(), except that the closures of ConditionalCallCapability
     * plugins only run for a call of a function or method that returns a bool.
     * `f($x) !== true` is also true if f() returns 1, so it only means that f($x) is falsey for a bool.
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
     * Phan's own analysis of the negation of a call of a function used as a condition (see visitCall())
     */
    private function analyzeCall(Node $node): Context
    {
        $args_node = $node->children['args'];
        if ($args_node->kind === ast\AST_CALLABLE_CONVERT) {
            // Warn about `if (!strlen(...))` always being a truthy closure
            $this->checkRedundantOrImpossibleTruthyCondition($node, $this->context, null, false);
            return $this->context;
        }
        // (Not for a function of the namespace with the same name as the global function)
        $function_name = self::getGlobalFunctionName($node, $this->context, $this->code_base);
        if (!\is_string($function_name)) {
            return $this->context;
        }
        $args = $args_node->children;

        if ($function_name === 'array_key_exists') {
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument
            return $this->analyzeArrayKeyExistsNegation($args);
        }
        if ($function_name === 'in_array') {
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument
            return $this->analyzeInArrayNegation($args);
        }
        static $map;
        if ($map === null) {
            $map = self::createNegationCallbackMap();
        }
        $type_modification_callback = $map[$function_name] ?? null;
        if ($type_modification_callback === null) {
            return $this->context;
        }
        $first_arg = $args[0] ?? null;
        if (!($first_arg instanceof Node && $first_arg->kind === ast\AST_VAR)) {
            // @phan-suppress-next-line PhanPartialTypeMismatchArgument, PhanTypeMismatchArgumentNullable
            return $this->modifyComplexExpression($first_arg, $type_modification_callback, $this->context, $args);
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
     * @param Node $node
     * A node to parse, with kind ast\AST_METHOD_CALL (e.g. `if (!$x->method())`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitMethodCall(Node $node): Context
    {
        return ConditionalCallAnalyzer::analyze($this->code_base, $this->visit($node), $node, true, $this->is_operand_of_strict_inequality);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_NULLSAFE_METHOD_CALL (e.g. `if (!$x?->method())`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitNullsafeMethodCall(Node $node): Context
    {
        return ConditionalCallAnalyzer::analyze($this->code_base, $this->visit($node), $node, true, $this->is_operand_of_strict_inequality);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_STATIC_CALL (e.g. `if (!Foo::method($x))`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitStaticCall(Node $node): Context
    {
        return ConditionalCallAnalyzer::analyze($this->code_base, $this->visit($node), $node, true, $this->is_operand_of_strict_inequality);
    }

    public function visitVar(Node $node): Context
    {
        $this->checkVariablesDefined($node);
        return $this->removeTruthyFromVariable($node, $this->context, false, false);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_NULLABLE_PROP (e.g. `if (!$this?->prop_name)`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitNullsafeProp(Node $node): Context
    {
        // TODO: Adjust this for values other than $this, e.g. to imply the expression is null or an object
        return $this->visitProp($node);
    }

    /**
     * @param Node $node
     * A node to parse, with kind ast\AST_PROP (e.g. `if (!$this->prop_name)`)
     *
     * @return Context
     * A new or an unchanged context resulting from
     * parsing the node
     */
    public function visitProp(Node $node): Context
    {
        $expr_node = $node->children['expr'];
        if (!($expr_node instanceof Node)) {
            return $this->context;
        }
        if ($expr_node->kind !== ast\AST_VAR || $expr_node->children['name'] !== 'this') {
            return $this->context;
        }
        if (!\is_string($node->children['prop'])) {
            return $this->context;
        }
        return $this->modifyPropertyOfThisSimple(
            $node,
            function (UnionType $type) use ($node): UnionType {
                if (Config::getValue('error_prone_truthy_condition_detection')) {
                    $this->checkErrorProneTruthyCast($node, $this->context, $type);
                }
                return $type->nonTruthyClone();
            },
            $this->context
        );
    }

    /**
     * @param list<Node|string|int|float> $args
     */
    private function analyzeArrayKeyExistsNegation(array $args): Context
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
                    return $this->withNullOrUnsetArrayShapeTypes($type, $args[0], $this->context, true);
                }
                return $type;
            },
            true,
            false
        );
    }

    /**
     * Analyze !in_array($var, ['literal1', 'literal2'], true) to exclude literal values from $var's type.
     * Only processes literal arrays with strict comparison for performance and correctness.
     *
     * @param list<Node|string|int|float> $args
     */
    private function analyzeInArrayNegation(array $args): Context
    {
        $context = $this->context;

        // Require strict comparison (third argument must be true)
        if (\count($args) < 3) {
            return $context;
        }
        $is_strict = UnionTypeVisitor::checkCondUnconditionalTruthiness($args[2]) === true;
        if (!$is_strict) {
            return $context;
        }

        $var_node = $args[0];
        if (!($var_node instanceof Node)) {
            return $context;
        }

        $array_node = $args[1];
        if (!($array_node instanceof Node) || $array_node->kind !== ast\AST_ARRAY) {
            // Not a literal array, skip
            return $context;
        }

        // Extract literal scalar values from the array
        $literal_types = self::extractLiteralTypesFromArray($array_node);
        if ($literal_types === null || $literal_types->isEmpty()) {
            return $context;
        }

        // Update the variable to exclude these literal types
        return $this->updateVariableWithConditionalFilter(
            $var_node,
            $context,
            static function (UnionType $_): bool {
                return true;
            },
            static function (UnionType $type) use ($literal_types): UnionType {
                // Remove null, false and true first, so that e.g. ?'a' becomes 'a' before 'a' is subtracted
                if ($literal_types->hasType(NullType::instance(false))) {
                    // Also removes null from nullable types such as ?string
                    $type = $type->nonNullableClone();
                }
                if ($literal_types->hasType(FalseType::instance(false))) {
                    $type = $type->nonFalseClone();
                }
                if ($literal_types->hasType(TrueType::instance(false))) {
                    $type = $type->nonTrueClone();
                }
                // Subtract each literal type from the variable's type
                foreach ($literal_types->getTypeSet() as $literal_type) {
                    $type = $type->withoutType($literal_type);
                }
                return $type;
            },
            true,
            false
        );
    }

    /** The types of the built-in constants that are literals in an AST_ARRAY_ELEM */
    private const BUILTIN_CONSTANT_TYPES = [
        'null' => NullType::class,
        'false' => FalseType::class,
        'true' => TrueType::class,
    ];

    /**
     * Extract literal scalar types from a literal array node.
     * Returns null if the array is too complex or contains non-literals.
     * Limits to 50 elements for performance.
     */
    private static function extractLiteralTypesFromArray(Node $array_node): ?UnionType
    {
        $children = $array_node->children;
        if (\count($children) > 50) {
            // Safety limit to prevent performance issues
            return null;
        }

        $type_builder = new UnionTypeBuilder();

        foreach ($children as $elem) {
            if (!($elem instanceof Node) || $elem->kind !== ast\AST_ARRAY_ELEM) {
                continue;
            }

            if ($elem->children['key'] !== null) {
                // An entry with a key may overwrite an earlier entry (`[null, 0 => 'x']` does not contain null),
                // or be overwritten by a later entry or unpacked array.
                return null;
            }

            $value = $elem->children['value'];

            // Only extract literal scalar values
            if ($value instanceof Node) {
                // null, false and true are AST_CONST nodes (`namespace\null` is a constant of the namespace)
                $name_node = $value->kind === ast\AST_CONST ? $value->children['name'] : null;
                $name = $name_node instanceof Node && $name_node->flags !== flags\NAME_RELATIVE ? $name_node->children['name'] : null;
                if (\is_string($name)) {
                    $type = self::BUILTIN_CONSTANT_TYPES[\strtolower($name)] ?? null;
                    if ($type) {
                        $type_builder->addType($type::instance(false));
                    }
                }
                // Skip other computed values, only process literals
                continue;
            }

            if (\is_string($value) || \is_int($value) || \is_float($value) || \is_bool($value) || $value === null) {
                $type_builder->addType(Type::fromObject($value));
            }
        }

        $union_type = $type_builder->getPHPDocUnionType();
        return $union_type->isEmpty() ? null : $union_type;
    }

    // TODO: empty, isset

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
        $expr_node = $node->children['expr'];
        $context = $this->context;
        if (!($expr_node instanceof Node)) {
            return $context;
        }
        $class_node = $node->children['class'];
        if (!($class_node instanceof Node)) {
            return $context;
        }
        if ($expr_node->kind !== ast\AST_VAR) {
            return $this->modifyComplexExpression(
                $expr_node,
                /**
                 * @param list<mixed> $args
                 * @suppress PhanUnusedClosureParameter
                 */
                function (CodeBase $code_base, Context $context, Variable $variable, array $args) use ($class_node): void {
                    $union_type = $this->computeNegatedInstanceofType($variable->getUnionType(), $class_node);
                    if ($union_type) {
                        $variable->setUnionType($union_type);
                    }
                },
                $context,
                []
            );
        }

        $code_base = $this->code_base;

        try {
            // Get the variable we're operating on
            $variable = $this->getVariableFromScope($expr_node, $context);
            if (\is_null($variable)) {
                return $context;
            }

            // Get the type that we're checking it against
            $new_variable_type = $this->computeNegatedInstanceofType($variable->getUnionType(), $class_node);
            if (!$new_variable_type) {
                // We don't know what it asserted it wasn't.
                return $context;
            }

            // TODO: Assert that instanceof right-hand type is valid in NegatedConditionVisitor as well

            // Make a copy of the variable
            $variable = clone($variable);
            // See https://secure.php.net/instanceof -
            $variable->setUnionType($new_variable_type);

            // Overwrite the variable with its new type
            $context = $context->withScopeVariable(
                $variable
            );
        } catch (IssueException $exception) {
            Issue::maybeEmitInstance($code_base, $context, $exception->getIssueInstance());
        } catch (\Exception) {
            // Swallow it
        }

        return $context;
    }

    /**
     * Compute the type of $union_type after asserting `!(expr instanceof $class_node)`
     */
    private function computeNegatedInstanceofType(UnionType $union_type, Node|float|int|string $class_node): ?UnionType
    {
        $right_hand_union_type = UnionTypeVisitor::unionTypeFromNode(
            $this->code_base,
            $this->context,
            $class_node
        )->objectTypes();

        if ($right_hand_union_type->typeCount() !== 1) {
            return null;
        }
        $right_hand_type = $right_hand_union_type->getTypeSet()[0];
        if (!$right_hand_type->hasObjectWithKnownFQSEN()) {
            return null;
        }
        return $union_type->withoutSubclassesOf($this->code_base, $right_hand_type);
    }

    /*
    private function analyzeNegationOfVariableIsA(array $args, Context $context) : Context
    {
        // TODO: implement
        return $context;
    }
     */

    /**
     * @return array<string,Closure> (NegatedConditionVisitor $cv, Node $var_node, Context $context) -> Context
     * @phan-return array<string,Closure(CodeBase, Context, Variable, array):void>
     */
    private static function createNegationCallbackMap(): array
    {
        /** @param list<Node|mixed> $unused_args */
        $remove_null_cb = static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $unused_args): void {
            $variable->setUnionType($variable->getUnionType()->nonNullableClone());
        };

        // Remove any Types from UnionType that are subclasses of $base_class_name
        $make_basic_negated_assertion_callback = static function (string $base_class_name): Closure {
            /**
             * @param list<Node|mixed> $unused_args
             */
            return static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $unused_args) use ($base_class_name): void {
                $variable->setUnionType($variable->getUnionType()->asMappedListUnionType(/** @return list<Type> */ static function (Type $type) use ($base_class_name): array {
                    if ($type instanceof $base_class_name) {
                        // This is the type we don't want
                        if ($type->isNullable()) {
                            static $null_type_set;
                            return $null_type_set ?? ($null_type_set = UnionType::typeSetFromString('null'));
                        }
                        return [];
                    }
                    return [$type];
                })->asNormalizedTypes());
            };
        };
        $remove_float_callback = $make_basic_negated_assertion_callback(FloatType::class);
        $remove_int_callback = $make_basic_negated_assertion_callback(IntType::class);
        /**
         * @param Closure(Type):bool $type_filter
         * @return Closure(CodeBase, Context, Variable, array):void
         */
        $remove_conditional_function_callback = static function (Closure $type_filter): Closure {
            /**
             * @param list<Node|mixed> $unused_args
             */
            return static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $unused_args) use ($type_filter): void {
                $union_type = $variable->getUnionType();
                if (!$union_type->hasTypeMatchingCallback($type_filter)) {
                    return;
                }
                $new_type_builder = new UnionTypeBuilder();
                $has_null = false;
                $has_other_nullable_types = false;
                // Add types which are not scalars
                foreach ($union_type->getTypeSet() as $type) {
                    if ($type_filter($type)) {
                        // e.g. mixed|SomeClass can be null because mixed can be null.
                        $has_null = $has_null || $type->isNullable();
                        continue;
                    }
                    $has_other_nullable_types = $has_other_nullable_types || $type->isNullable();
                    $new_type_builder->addType($type);
                }
                // Add Null if some of the rejected types were were nullable, and none of the accepted types were nullable
                if ($has_null && !$has_other_nullable_types) {
                    $new_type_builder->addType(NullType::instance(false));
                }
                // TODO: Infer real type sets as well?
                $variable->setUnionType($new_type_builder->getPHPDocUnionType());
            };
        };
        $remove_scalar_callback = $remove_conditional_function_callback(static function (Type $type): bool {
            return $type instanceof ScalarType && !($type instanceof NullType);
        });
        $remove_numeric_callback = $remove_conditional_function_callback(static function (Type $type): bool {
            return $type instanceof IntType || $type instanceof FloatType;
        });
        $remove_bool_callback = $remove_conditional_function_callback(static function (Type $type): bool {
            return $type->isInBoolFamily();
        });
        /** @param list<Node|mixed> $unused_args */
        $remove_callable_callback = static function (CodeBase $code_base, Context $unused_context, Variable $variable, array $unused_args): void {
            $variable->setUnionType($variable->getUnionType()->asMappedListUnionType(/** @return list<Type> */ static function (Type $type) use ($code_base): array {
                if ($type->isCallable($code_base)) {
                    if ($type->isNullable()) {
                        static $null_type_set;
                        return $null_type_set ?? ($null_type_set = UnionType::typeSetFromString('null'));
                    }
                    return [];
                }
                return [$type];
            })->asNormalizedTypes());
        };
        // TODO: Would withStaticResolvedInContext make sense for ruling out self in Countable?
        /** @param list<Node|mixed> $unused_args */
        $remove_countable_callback = static function (CodeBase $code_base, Context $unused_context, Variable $variable, array $unused_args): void {
            $variable->setUnionType($variable->getUnionType()->asMappedListUnionType(/** @return list<Type> */ static function (Type $type) use ($code_base): array {
                if ($type->isCountable($code_base)) {
                    if ($type->isNullable()) {
                        static $null_type_set;
                        return $null_type_set ?? ($null_type_set = UnionType::typeSetFromString('null'));
                    }
                    return [];
                }
                return [$type];
            })->asNormalizedTypes());
        };
        /** @param list<Node|mixed> $unused_args */
        $zero_count_callback = static function (CodeBase $code_base, Context $context, Variable $variable, array $unused_args): void {
            $variable->setUnionType($variable->getUnionType()->asMappedListUnionType(/** @return list<Type> */ static function (Type $type) use ($code_base, $context): array {
                if ($type->isPossiblyObject()) {
                    if ($type->isObject()) {
                        return [IntersectionType::createFromTypes([$type, Type::countableInstance()], $code_base, $context)];
                    }
                    return [$type];
                }
                if (!$type->isPossiblyFalsey()) {
                    return [];
                }
                return [$type->asNonTruthyType()];
            })->asNormalizedTypes());
        };
        /** @param list<Node|mixed> $unused_args */
        $remove_array_callback = static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $unused_args): void {
            $union_type = $variable->getUnionType();
            $variable->setUnionType(UnionType::of(
                self::filterNonArrayTypes($union_type->getTypeSet()),
                self::filterNonArrayTypes($union_type->getRealTypeSet())
            ));
        };
        /** @param list<Node|mixed> $unused_args */
        $remove_list_callback = static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $unused_args): void {
            $union_type = $variable->getUnionType();
            $variable->setUnionType($union_type->nonEmptyAssociativeArrayTypesStrictCast());
        };
        /** @param list<Node|mixed> $unused_args */
        $remove_object_callback = static function (CodeBase $unused_code_base, Context $unused_context, Variable $variable, array $unused_args): void {
            $variable->setUnionType($variable->getUnionType()->asMappedListUnionType(/** @return list<Type> */ static function (Type $type): array {
                if ($type->isObject()) {
                    if ($type->isNullable()) {
                        static $null_type_set;
                        return $null_type_set ?? ($null_type_set = UnionType::typeSetFromString('null'));
                    }
                    return [];
                }

                if (\get_class($type) === IterableType::class) {
                    // An iterable that is not an array must be a Traversable
                    return [ArrayType::instance($type->isNullable())];
                }
                return [$type];
            })->asNormalizedTypes());
        };

        return [
            'array_is_list' => $remove_list_callback,
            'count' => $zero_count_callback,
            'is_null' => $remove_null_cb,
            'is_array' => $remove_array_callback,
            'is_bool' => $remove_bool_callback,
            'is_callable' => $remove_callable_callback,
            'is_countable' => $remove_countable_callback,
            'is_double' => $remove_float_callback,
            'is_float' => $remove_float_callback,
            'is_int' => $remove_int_callback,
            'is_integer' => $remove_int_callback,
            'is_iterable' => $make_basic_negated_assertion_callback(IterableType::class),  // TODO: Could keep basic array types and classes extending iterable
            'is_long' => $remove_int_callback,
            'is_numeric' => $remove_numeric_callback,
            'is_object' => $remove_object_callback,
            'is_real' => $remove_float_callback,
            'is_resource' => $make_basic_negated_assertion_callback(ResourceType::class),
            'is_scalar' => $remove_scalar_callback,
            'is_string' => $make_basic_negated_assertion_callback(StringType::class),
        ];
    }

    /**
     * @param list<Type> $type_set
     * @return list<Type> which may contain duplicates
     */
    private static function filterNonArrayTypes(array $type_set): array
    {
        $new_types = [];
        $has_null = false;
        $has_other_nullable_types = false;
        // Add types which are not arrays
        foreach ($type_set as $type) {
            if ($type instanceof ArrayType) {
                $has_null = $has_null || $type->isNullable();
                continue;
            }

            $has_other_nullable_types = $has_other_nullable_types || $type->isNullable();

            if ($type instanceof IterableType) {
                // An iterable that is not an object must be an array
                $has_null = $has_null || $type->isNullable();
                $new_type = $type->asObjectType();
                // should always be set
                if (!$new_type) {
                    throw new AssertionError("Expected non-array iterable to be able to cast to object");
                }
                $new_types[] = $new_type;
                continue;
            }
            $new_types[] = $type;
        }
        // Add Null if some of the rejected types were were nullable, and none of the accepted types were nullable
        if ($has_null && !$has_other_nullable_types) {
            $new_types[] = NullType::instance(false);
        }
        return $new_types;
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
        if (($var_node->kind ?? null) !== ast\AST_VAR) {
            return $this->checkComplexIsset($var_node);
        }
        // if (!isset($x)) means that $x is either null or undefined.
        // However, if $x is definitely defined (e.g., function parameter), it can only be null.
        // See https://github.com/phan/phan/issues/4713
        $var_name = $var_node->children['name'];
        $null_type = NullType::instance(false)->asRealUnionType();

        if (\is_string($var_name)) {
            $variable = $this->context->getScope()->getVariableByNameOrNull($var_name);
            // Mark as possibly undefined if:
            // 1. Variable doesn't exist in scope yet, OR
            // 2. Variable exists but is already possibly undefined
            if (!$variable || $variable->getUnionType()->isPossiblyUndefined()) {
                $null_type = $null_type->withIsPossiblyUndefined(true);
            }
        }

        return $this->updateVariableWithNewType(
            $var_node,
            $this->context,
            $null_type,
            true,
            false
        );
    }

    /**
     * Analyze expressions such as $x['offset'] inside of a negated isset type check
     */
    public function checkComplexIsset(Node $var_node): Context
    {
        $context = $this->context;
        if ($var_node->kind === ast\AST_DIM) {
            $expr_node = $var_node;
            do {
                $parent_node = $expr_node;
                $expr_node = $expr_node->children['expr'];
                if (!($expr_node instanceof Node)) {
                    return $context;
                }
            } while ($expr_node->kind === ast\AST_DIM);

            if ($expr_node->kind === ast\AST_VAR) {
                $var_name = $expr_node->children['name'];
                if (!\is_string($var_name)) {
                    return $context;
                }
                if ($context->getScope()->hasVariableWithName($var_name)) {
                    $variable = $context->getScope()->getVariableByName($var_name);
                } else {
                    $new_type = Variable::getUnionTypeOfHardcodedVariableInScopeWithName($var_name, $context->isInGlobalScope());
                    if (!$new_type) {
                        // e.g. assert(!isset($x['key'])) - $x may still be undefined.
                        return $context;
                    }
                    $variable = new Variable(
                        $context->withLineNumberStart($var_node->lineno),
                        $var_name,
                        $new_type,
                        0
                    );
                    $context->getScope()->addVariable($variable);
                }
                $var_node_union_type = $variable->getUnionType();

                if ($var_node_union_type->hasTopLevelArrayShapeTypeInstances()) {
                    // (For `!isset($x['a']['b'])`, $x['a'] may be set: no array shape of $x can be excluded)
                    $new_union_type = $this->withNullOrUnsetArrayShapeTypes($var_node_union_type, $parent_node->children['dim'], $context, false, $parent_node === $var_node);
                    if ($new_union_type !== $var_node_union_type) {
                        $variable = clone($variable);
                        $variable->setUnionType($new_union_type);
                        $context = $context->withScopeVariable($variable);
                    }
                    $this->context = $context;
                }
            }
        } elseif ($var_node->kind === ast\AST_PROP || $var_node->kind === ast\AST_STATIC_PROP) {
            // !isset($this->prop) means the property is null (or an uninitialized typed property, which keeps its type)
            $null_unless_impossible = static function (UnionType $old_type): UnionType {
                $null_type = NullType::instance(false)->asPHPDocUnionType();
                return self::isImpossibleNullOrFalse($old_type, $null_type, false) ? $old_type : $null_type;
            };
            $context = $var_node->kind === ast\AST_PROP
                ? $this->modifyPropertySimple($var_node, $null_unless_impossible, $context)
                : $this->modifyStaticPropertySimple($var_node, $null_unless_impossible, $context);
        }
        return $context;
    }

    /**
     * For `!isset($x['field'])`, where some of the array shapes of $x have the field and others do not
     * (`array{file: string}|array{error: string}`):
     * an array shape without the field stays as it is, an array shape in which the field is always set and not null is removed,
     * and in the others the field is null or not set.
     *
     * @param bool $is_whole_check false for `!isset($x['field']['other'])`, which says nothing about `$x['field']`
     * @return ?UnionType null if no array shape, or every array shape, has the field
     */
    private static function withoutArrayShapesWithFieldThatIsSet(UnionType $union_type, bool|float|int|string $dim_value, bool $is_whole_check): ?UnionType
    {
        $has_shape_with_field = false;
        $has_shape_without_field = false;
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                if (isset($type->getFieldTypes()[$dim_value])) {
                    $has_shape_with_field = true;
                } else {
                    $has_shape_without_field = true;
                }
            }
        }
        if (!$has_shape_with_field || !$has_shape_without_field) {
            return null;
        }
        static $null_and_possibly_undefined = null;
        if ($null_and_possibly_undefined === null) {
            $null_and_possibly_undefined = NullType::instance(false)->asPHPDocUnionType()->withIsPossiblyUndefined(true);
        }
        $type_set = [];
        foreach ($union_type->getTypeSet() as $type) {
            if ($type instanceof ArrayShapeType) {
                $field_type = $type->getFieldTypes()[$dim_value] ?? null;
                if ($field_type !== null) {
                    if (!$is_whole_check) {
                        // `!isset($x['field']['other'])`: the field of this array shape may be set, and is not known to be null.
                        $type_set[] = $type;
                        continue;
                    }
                    if (!$field_type->isEmpty() && !$field_type->isPossiblyUndefined() && !$field_type->containsNullableOrMixed() && !$field_type->hasTemplateTypeRecursive()) {
                        // The field of this array shape is set: the value is not one of these.
                        // (It can still be the null of `?array{field: string}`)
                        if ($type->isNullable()) {
                            $type_set[] = NullType::instance(false);
                        }
                        continue;
                    }
                    $type = ArrayShapeType::combineWithPrecedence(
                        ArrayShapeType::fromFieldTypes([$dim_value => $null_and_possibly_undefined], false),
                        $type
                    )->withIsNullable($type->isNullable());
                }
            }
            $type_set[] = $type;
        }
        return UnionType::of($type_set, $union_type->getRealTypeSet());
    }

    /**
     * @param UnionType $union_type the union type being modified by inferences from negated isset or array_key_exists
     * @param Node|string|float|int|bool $dim_node represents the dimension being accessed. (E.g. can be a literal or an AST_CONST, etc.
     * @param Context $context the context with inferences made prior to this condition
     */
    private function withNullOrUnsetArrayShapeTypes(UnionType $union_type, Node|bool|float|int|string $dim_node, Context $context, bool $remove_offset, bool $is_whole_check = false): UnionType
    {
        $dim_value = $dim_node instanceof Node ? (new ContextNode($this->code_base, $context, $dim_node))->getEquivalentPHPScalarValue() : $dim_node;
        // TODO: detect and warn about null
        if (!\is_scalar($dim_value)) {
            return $union_type;
        }

        $dim_union_type = UnionTypeVisitor::resolveArrayShapeElementTypesForOffset($union_type, $dim_value, false, $this->code_base);
        if ($dim_union_type === null || $dim_union_type === false) {
            // There are other types, this dimension does not exist yet.
            // Whether or not the union type already has array shape types, don't change the type
            return $union_type;
        }
        // At this point, $dim_union_type must be UnionType
        if (UnionTypeVisitor::isOffsetMissingFromArrayShapes($union_type, $dim_value)) {
            // $dim_union_type is the type of the elements of the generic arrays of $union_type, e.g. of array{a:int}|array<string,string>.
            // No array shape has the field: there is nothing to remove, and adding the field as null would hide the type of the elements.
            return $union_type;
        }
        if ($remove_offset) {
            return $union_type->withoutArrayShapeField($dim_value);
        } else {
            $narrowed_type = self::withoutArrayShapesWithFieldThatIsSet($union_type, $dim_value, $is_whole_check);
            if ($narrowed_type !== null) {
                return $narrowed_type;
            }
            static $null_and_possibly_undefined = null;
            if ($null_and_possibly_undefined === null) {
                $null_and_possibly_undefined = NullType::instance(false)->asPHPDocUnionType()->withIsPossiblyUndefined(true);
            }

            return ArrayType::combineArrayShapeTypesWithField($union_type, $dim_value, $null_and_possibly_undefined);
        }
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
        $context = $this->context;
        $var_node = $node->children['expr'];
        if (!($var_node instanceof Node)) {
            return $context;
        }
        if ($var_node->kind === ast\AST_ASSIGN) {
            // The result of an assignment is always set, so `!empty($x = expr)` is equivalent to `($x = expr)`
            return (new ConditionVisitor($this->code_base, $context))->__invoke($var_node);
        }
        // e.g. if (!empty($x))
        if ($var_node->kind === ast\AST_VAR) {
            // Don't check if variables are defined - don't emit notices for if (!empty($x)) {}, etc.
            $var_name = $var_node->children['name'];
            if (\is_string($var_name)) {
                if (!$context->getScope()->hasVariableWithName($var_name)) {
                    $new_type = Variable::getUnionTypeOfHardcodedVariableInScopeWithName($var_name, $context->isInGlobalScope());
                    if ($new_type) {
                        $new_type = $new_type->nonFalseyClone();
                    } else {
                        $new_type = UnionType::empty();
                    }
                    // Support analyzing cases such as `if (!empty($x)) { use($x); }`, or `assert(!empty($x))`
                    // (In the PHP language, empty($x) is equivalent to (!isset($x) || !$x))
                    $context->setScope($context->getScope()->withVariable(new Variable(
                        $context->withLineNumberStart($var_node->lineno ?? 0),
                        $var_name,
                        $new_type,
                        0
                    )));
                }
                return $this->removeFalseyFromVariable($var_node, $context, true);
            }
        } elseif ($var_node->kind === ast\AST_PROP) {
            // e.g. $var_node is the representation of $this->prop or $x->prop.
            $context = $this->removeFalseyFromVariable($var_node, $context, true);
            $expr = $var_node->children['expr'];
            if ($expr instanceof Node) {
                // Also imply $x is an object after !empty($x->prop)
                return $this->removeTypesNotSupportingAccessFromVariable($expr, $context, ConditionVisitor::ACCESS_IS_OBJECT);
            }
            return $context;
        } elseif ($var_node->kind === ast\AST_STATIC_PROP) {
            // e.g. !empty(self::$prop) means the property is non-falsey
            return $this->removeFalseyFromVariable($var_node, $context, true);
        } else {
            $context = $this->checkComplexNegatedEmpty($var_node);
        }
        $this->checkVariablesDefined($node);
        return $context;
    }

    private function checkComplexNegatedEmpty(Node $var_node): Context
    {
        $context = $this->context;
        // TODO: !empty($obj->prop['offset']) should imply $obj is not null (removeNullFromVariable)
        if ($var_node->kind === ast\AST_DIM) {
            $expr_node = $var_node;
            do {
                $parent_node = $expr_node;
                $expr_node = $expr_node->children['expr'];
                if (!($expr_node instanceof Node)) {
                    return $context;
                }
            } while ($expr_node->kind === ast\AST_DIM);

            if ($expr_node->kind === ast\AST_VAR) {
                $var_name = $expr_node->children['name'];
                if (!\is_string($var_name)) {
                    return $context;
                }
                if (!$context->getScope()->hasVariableWithName($var_name)) {
                    $new_type = Variable::getUnionTypeOfHardcodedVariableInScopeWithName($var_name, $context->isInGlobalScope());
                    if (!$new_type || !$new_type->hasArrayLike($this->code_base)) {
                        $new_type = ArrayType::instance(false)->asPHPDocUnionType();
                    }
                    $new_type = $new_type->nonFalseyClone();
                    // Support analyzing cases such as `if (!empty($x['key'])) { use($x); }`, or `assert(!empty($x['key']))`
                    // (Assume that this is an array, not ArrayAccess or a string, as a heuristic)
                    $context->setScope($context->getScope()->withVariable(new Variable(
                        $context->withLineNumberStart($expr_node->lineno ?? 0),
                        $var_name,
                        $new_type,
                        0
                    )));
                    return $context;
                }

                $variable = $context->getScope()->getVariableByName($var_name);
                $var_node_union_type = $variable->getUnionType();

                // For array dimension checks like !empty($var['key']), we need to handle type narrowing carefully.
                // If the variable has explicit array shape types, we narrow the specific key's type.
                // If it's just a bare mixed or generic array from foreach, we don't narrow the entire variable
                // since that would incorrectly affect other array accesses (issue #5295).
                $hasExplicitArrayShapeTypes = $var_node_union_type->hasTopLevelArrayShapeTypeInstances();

                // Check if the type is ONLY MixedType (not wrapped in null or other types)
                // MixedType often comes from foreach iteration variables
                $isBareArrayOrMixed = $var_node_union_type->isType(MixedType::instance(false)) ||
                                      $var_node_union_type->isType(MixedType::instance(true));

                if ($hasExplicitArrayShapeTypes) {
                    // Has specific array shape, narrow the specific key
                    $context = $this->withNonFalseyArrayShapeTypes($variable, $parent_node->children['dim'], $context, true);
                } elseif (!$isBareArrayOrMixed) {
                    // Not just bare mixed, so it's explicitly typed (e.g., ?array), narrow the variable
                    $context = $this->removeFalseyFromVariable($expr_node, $context, true);
                }
                // If it's just bare mixed/array, don't narrow the variable itself
                $this->context = $context;
                if ($hasExplicitArrayShapeTypes && $parent_node === $var_node) {
                    // The offset of the array shape was already narrowed.
                    return $context;
                }
            }
            $this->context = $this->withNonFalseyArrayElement($var_node, $this->context);
        }
        return $this->context;
    }

    /**
     * `!empty($x['a']['b'])` implies that the element `$x['a']['b']` is non-falsey, the same way as `if ($x['a']['b'])`.
     * This is done for elements of lists and generic arrays, nested elements, and elements of properties,
     * when all offsets are literals, the container is an array, and the element type is known (not mixed).
     *
     * @param Node $node a node of kind ast\AST_DIM
     */
    private function withNonFalseyArrayElement(Node $node, Context $context): Context
    {
        $container_node = $node;
        do {
            $dim = $container_node->children['dim'];
            if (!\is_int($dim) && !\is_string($dim)) {
                // Not done for !empty($x[$i]): that would make every element of $x non-falsey.
                return $context;
            }
            $container_node = $container_node->children['expr'];
            if (!$container_node instanceof Node) {
                return $context;
            }
        } while ($container_node->kind === ast\AST_DIM);
        if (!\in_array($container_node->kind, [ast\AST_VAR, ast\AST_PROP, ast\AST_STATIC_PROP], true)) {
            return $context;
        }
        // empty() reports nothing about its operand, so nothing found while computing the types of the container or the element is reported.
        $was_discarding_issues = Issue::$is_discarding_issues;
        Issue::$is_discarding_issues = true;
        try {
            $container_type = UnionTypeVisitor::unionTypeFromNode($this->code_base, $context, $node->children['expr'], true);
            if (!$container_type->nonNullableClone()->isExclusivelyArray()) {
                // Strings, ArrayAccess, mixed, etc.
                return $context;
            }
            return $this->updateDimExpressionWithConditionalFilter(
                $node,
                $context,
                static function (UnionType $type): bool {
                    return !$type->isEmpty() && !$type->hasMixedOrNonEmptyMixedType() && $type->containsFalsey();
                },
                static function (UnionType $type): UnionType {
                    return $type->nonFalseyClone();
                },
                true,
                false
            );
        } finally {
            Issue::$is_discarding_issues = $was_discarding_issues;
        }
    }

    /**
     * @param Variable $variable the variable being modified by inferences from !empty
     * @param Node|string|float|int|bool $dim_node represents the dimension being accessed. (E.g. can be a literal or an AST_CONST, etc.
     * @param Context $context the context with inferences made prior to this condition
     *
     * @param bool $non_nullable if an offset is created, will it be non-nullable?
     */
    private function withNonFalseyArrayShapeTypes(Variable $variable, Node|bool|float|int|string $dim_node, Context $context, bool $non_nullable): Context
    {
        $dim_value = $dim_node instanceof Node ? (new ContextNode($this->code_base, $this->context, $dim_node))->getEquivalentPHPScalarValue() : $dim_node;
        // TODO: detect and warn about null
        if (!\is_scalar($dim_value)) {
            return $context;
        }

        $union_type = $variable->getUnionType();
        $dim_union_type = UnionTypeVisitor::resolveArrayShapeElementTypesForOffset($union_type, $dim_value, false, $this->code_base);
        if ($dim_union_type === null || $dim_union_type === false) {
            // There are other types, this dimension does not exist yet
            if (!$union_type->hasTopLevelArrayShapeTypeInstances()) {
                return $context;
            }
            $new_union_type = ArrayType::combineArrayShapeTypesWithNewField($union_type, $dim_value, MixedType::instance(false)->asPHPDocUnionType());
            $variable = clone($variable);
            $variable->setUnionType($new_union_type);
            return $context->withScopeVariable(
                $variable
            );
            // TODO finish
        }
        // At this point, $dim_union_type must be UnionType
        if (!($dim_union_type instanceof UnionType)) {
            // This should not happen, but handle it safely
            return $context;
        }
        if ($dim_union_type->containsNullableOrUndefined() || $dim_union_type->containsFalsey()) {
            if (!$non_nullable) {
                // The offset in question already exists in the array shape type, and we won't be changing it.
                // (E.g. array_key_exists('key', $x) where $x is array{key:?int,other:string})
                return $context;
            }

            $variable = clone($variable);

            $variable->setUnionType(
                ArrayType::combineArrayShapeTypesWithField($union_type, $dim_value, $dim_union_type->nonFalseyClone())
            );

            // Overwrite the variable with its new type in this
            // scope without overwriting other scopes
            return $context->withScopeVariable(
                $variable
            );
            // TODO finish
        }
        return $context;
    }

    /**
     * @param Node $node
     * A node to parse
     * (Should be useful when analyzing for loops with no breaks (`for (; !is_string($x); ){...}, in the future))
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
        // Only analyze the last expression in the expression list for (negation of) conditions.
        $last_expression = \end($node->children);
        if ($last_expression instanceof Node) {
            return $this($last_expression);
        } else {
            // TODO: emit no-op warning
            return $this->context;
        }
    }

    /**
     * Useful for analyzing `if ($x = foo() && $x->method())`
     *
     * TODO: Convert $x to empty/false/null types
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
     * Useful for analyzing `if ($x =& foo() && $x->method())`
     * TODO: Convert $x to empty/false/null types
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
            // Other code should warn about this invalid AST
            return $context;
        }
        return (new self($this->code_base, $context))->__invoke($left);
    }
}
