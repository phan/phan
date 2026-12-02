<?php

declare(strict_types=1);

namespace Phan\Analysis;

use ast;
use ast\Node;
use Exception;
use Phan\CodeBase;
use Phan\Language\Context;
use Phan\Language\Element\Flags;
use Phan\Language\Element\Variable;
use Phan\Language\Scope;
use Phan\Language\Type;
use Phan\Language\Type\ArrayType;
use Phan\Language\Type\BoolType;
use Phan\Language\Type\FalseType;
use Phan\Language\Type\FloatType;
use Phan\Language\Type\IntRangeType;
use Phan\Language\Type\IntType;
use Phan\Language\Type\LiteralIntType;
use Phan\Language\Type\LiteralStringType;
use Phan\Language\Type\NegativeIntType;
use Phan\Language\Type\NonEmptyStringType;
use Phan\Language\Type\NonFalsyStringType;
use Phan\Language\Type\NonZeroIntType;
use Phan\Language\Type\NullType;
use Phan\Language\Type\ObjectType;
use Phan\Language\Type\PositiveIntType;
use Phan\Language\Type\StringType;
use Phan\Language\Type\TrueType;
use Phan\Language\UnionType;
use WeakMap;

/**
 * Tracks when a variable that is possibly undefined after an `if` statement is defined,
 * in terms of the values of the variables that the conditions of that statement tested:
 *
 *     if ($event === 'push') { $branch = ...; }
 *     if ($event === 'pull_request') { $branch = ...; $action = ...; }
 *     if (!in_array($event, ['push', 'pull_request'])) { return; }
 *     use($branch);                                   // $event is 'push' or 'pull_request': $branch is defined
 *     if ($event === 'pull_request') { use($action); } // $action is defined
 *
 * For each variable that some of the branches of an `if` statement leave undefined, this records the cases in which it is
 * undefined after the statement: for each such branch, the tests of the variables in the conditions that lead to it
 * (e.g. `$event !== 'pull_request'` for the code after the second `if`, without its `else`).
 * When the variable is read where every one of those cases is impossible for the current types of the tested variables
 * (e.g. `$event` is `'pull_request'`), it is not reported as possibly undeclared.
 *
 * A test is about the value of a variable when the condition was evaluated. It is only used while the variable still has
 * that value: each value has a "lineage" token, which the narrowed copies of the variable (by conditions) and the merges
 * of branches that all have that value keep, and which an assignment (a new Variable object) does not have.
 * The tokens of the variables that a loop may write are invalidated when the loop is entered, since Phan analyzes the body
 * of a loop once, with the variables from before the loop.
 *
 * Only plain local variables of functions and methods are tracked (not the global scope, properties, or calls).
 */
final class CorrelatedDefinedness
{
    /** The variable was truthy */
    private const TRUTHY = 1;
    /** The variable was falsey */
    private const FALSEY = 2;
    /** The variable was identical to the value */
    private const IDENTICAL = 3;
    /** The variable was not identical to the value */
    private const NOT_IDENTICAL = 4;

    /** The maximum number of cases recorded for a variable */
    private const MAX_CASES = 8;
    /** The maximum number of tests in a case */
    private const MAX_TESTS = 12;

    /** @var ?WeakMap<Node,array{node:Node,all:bool,references:array<string,true>,calls:array<string,list<Node>>}> see getUntrackableInfo(), for each declaration node */
    private static $untrackable_info = null;

    /** @var ?WeakMap<Node,array<string,bool>> for each declaration node, whether the calls that a variable is passed to may modify it */
    private static $untrackable_resolved = null;

    /** @var ?Context the context of the condition whose tests are collected (to resolve the names of called functions) */
    private static $scan_context = null;

    /** @var ?CodeBase */
    private static $scan_code_base = null;

    /** @var ?WeakMap<Variable,LineageToken> the value (lineage) of each variable object that has one */
    private static $lineage = null;

    /** @var ?WeakMap<Variable,list<list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}>>> the cases in which a possibly undefined variable is undefined */
    private static $records = null;

    /** @var ?WeakMap<Node,array{written:array<string,true>,unset:array<string,true>,references:array<string,true>,calls:array<string,list<Node>>,all:bool}> what each loop may modify */
    private static $loop_scans = null;

    /**
     * Forgets what was cached about the declarations and loops, and the lineages and records of variables.
     * Called before an analysis, since a daemon or language server that does not fork may have parsed other versions
     * of the files that declare the functions that a scanned function calls (whose reference parameters may have changed).
     */
    public static function reset(): void
    {
        self::$untrackable_info = null;
        self::$untrackable_resolved = null;
        self::$loop_scans = null;
        self::$lineage = null;
        self::$records = null;
    }

    /**
     * Called when $new replaces the variable with the same name in $scope as a narrowed copy of it (by a condition):
     * it has the same value.
     */
    public static function onNarrow(Scope $scope, Variable $new): void
    {
        $lineage = self::$lineage;
        if ($lineage === null) {
            return;
        }
        $old = $scope->getVariableByNameOrNull($new->getName());
        if (!$old || $old === $new) {
            return;
        }
        if (isset($lineage[$old])) {
            $lineage[$new] = $lineage[$old];
        }
        $records = self::$records;
        if ($records !== null && isset($records[$old]) && $new->getUnionType()->isPossiblyUndefined()) {
            $records[$new] = $records[$old];
        }
    }

    private static function tokenOf(Variable $variable): LineageToken
    {
        $lineage = self::$lineage ??= new WeakMap();
        return $lineage[$variable] ??= new LineageToken();
    }

    /**
     * @return list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}>
     * the tests of variables that are true when $cond_node is truthy (if $truthy) or falsey (if !$truthy),
     * for the variables of $context before the condition is evaluated. (An empty list if there are none)
     */
    public static function testsForCondition(Node|int|string|float|null $cond_node, bool $truthy, Context $context, CodeBase $code_base): array
    {
        if (!$cond_node instanceof Node || $context->isInGlobalScope()) {
            return [];
        }
        $tests = [];
        self::$scan_context = $context;
        self::$scan_code_base = $code_base;
        try {
            self::collectTests($cond_node, $truthy, $tests);
        } finally {
            self::$scan_context = null;
            self::$scan_code_base = null;
        }
        if (!$tests) {
            return [];
        }
        if (self::isUntrackable($context, $code_base, null)) {
            return [];
        }
        $scan = VariableWriteScanner::scan($cond_node, $context, $code_base);
        $scope = $context->getScope();
        $result = [];
        foreach ($tests as [$name, $kind, $value]) {
            $name = (string)$name;
            if (VariableWriteScanner::mayWrite($scan, $name, $context, $code_base) || self::isUntrackable($context, $code_base, $name)) {
                // E.g. `($x = f()) && $x === 'a'`: the test is not about the value before the condition.
                continue;
            }
            $variable = $scope->getVariableByNameOrNull($name);
            if (!$variable || !self::canTrack($variable, $context)) {
                continue;
            }
            $result[] = [$name, self::tokenOf($variable), $kind, $value];
        }
        return $result;
    }

    private static function canTrack(Variable $variable, Context $context): bool
    {
        if ($variable->getPhanFlagsHasState(Flags::HAS_REFERENCE) || Variable::isHardcodedGlobalVariableWithName($variable->getName())) {
            // (A reference, or a superglobal such as `$_GET` or `$GLOBALS`)
            return false;
        }
        $type = $variable->getUnionType();
        if ($type->isPossiblyUndefined() || $type->isEmpty()) {
            return false;
        }
        return !$context->isVariablePossiblyDefinedByUnknownVariables($variable->getName());
    }

    /**
     * @param ?string $name the name of a variable, or null to check whether all variables are untrackable
     * @return bool true if the variable $name of the function-like scope of $context may change
     * in ways that the analysis of its statements does not see:
     *
     * - parameters passed by reference, `global` and `static` variables, and superglobals (checked in canTrack())
     * - variables that are references or that something refers to (`=&`, `foreach (... as &$v)`, `[&$a] = ...`, `use (&$x)` of a closure)
     * - variables passed to a call that may take them by reference: a method call, `new`, a call of a closure or of
     *   a function that Phan does not know, or of a function with a reference parameter (Phan does not always see what it assigns)
     * - all variables, for `$$name`, `extract()`, `parse_str()`, `eval()`, `include`/`require`, `goto`, or a function returning a reference
     */
    private static function isUntrackable(Context $context, CodeBase $code_base, ?string $name): bool
    {
        $info = self::getUntrackableInfo($context, $code_base);
        if ($info === null || $info['all']) {
            return true;
        }
        if ($name === null) {
            return false;
        }
        if (isset($info['references'][$name])) {
            return true;
        }
        $calls = $info['calls'][$name] ?? null;
        if (!$calls) {
            return false;
        }
        // Resolve the calls that the variable is passed to only when it is needed
        $node = $info['node'];
        $resolved = self::$untrackable_resolved ??= new WeakMap();
        $names = $resolved[$node] ?? [];
        if (!isset($names[$name])) {
            $names[$name] = VariableWriteScanner::mayCallsWrite($calls, $context, $code_base);
            $resolved[$node] = $names;
        }
        return $names[$name];
    }

    /**
     * @return ?array{node:Node,all:bool,references:array<string,true>,calls:array<string,list<Node>>}
     * what the declaration of the function-like scope of $context shows about its variables (null if it is not known)
     */
    private static function getUntrackableInfo(Context $context, CodeBase $code_base): ?array
    {
        if (!$context->isInFunctionLikeScope()) {
            return null;
        }
        try {
            $function = $context->getFunctionLikeInScope($code_base);
        } catch (Exception) {
            return null;
        }
        // (--quick does not keep the nodes of functions, but the node of the function being analyzed is known)
        $node = $function->getNode() ?? FallbackMethodTypesVisitor::getNodeBeingAnalyzed($function);
        if (!$node instanceof Node) {
            return null;
        }
        // (Cached for the declaration node, which a new parse of the file in the language server or daemon replaces)
        $cache = self::$untrackable_info ??= new WeakMap();
        $info = $cache[$node] ?? null;
        if ($info !== null) {
            return $info;
        }
        $stmts = $node->children['stmts'] ?? null;
        $info = ['node' => $node, 'all' => true, 'references' => [], 'calls' => []];
        if ($stmts instanceof Node && !($node->flags & ast\flags\FUNC_RETURNS_REF)) {
            // (A generator that returns by reference yields references to its variables: `function &gen() { yield $x; }`)
            $scan = VariableWriteScanner::scan($stmts, $context, $code_base);
            $references = $scan['references'];
            foreach ($node->children['params']->children ?? [] as $param) {
                if ($param instanceof Node && ($param->flags & ast\flags\PARAM_REF)) {
                    $param_name = $param->children['name'];
                    if (\is_string($param_name)) {
                        $references[$param_name] = true;
                    }
                }
            }
            // The variables that a closure uses by reference are references to variables of the scope that declares it.
            $uses = $node->kind === ast\AST_CLOSURE ? $node->children['uses'] : null;
            if ($uses instanceof Node) {
                foreach ($uses->children as $use) {
                    if ($use instanceof Node && ($use->flags & ast\flags\CLOSURE_USE_REF)) {
                        $use_name = $use->children['name'];
                        if (\is_string($use_name)) {
                            $references[$use_name] = true;
                        }
                    }
                }
            }
            $info = ['node' => $node, 'all' => $scan['all'], 'references' => $references, 'calls' => $scan['calls']];
        }
        $cache[$node] = $info;
        return $info;
    }

    /**
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $tests
     */
    private static function collectTests(Node $node, bool $truthy, array &$tests): void
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                if (\is_string($name) && $name !== 'this') {
                    $tests[] = [$name, $truthy ? self::TRUTHY : self::FALSEY, null];
                }
                return;
            case ast\AST_UNARY_OP:
                if ($node->flags === ast\flags\UNARY_BOOL_NOT) {
                    $expr = $node->children['expr'];
                    if ($expr instanceof Node) {
                        self::collectTests($expr, !$truthy, $tests);
                    }
                }
                return;
            case ast\AST_BINARY_OP:
                self::collectTestsOfBinaryOp($node, $truthy, $tests);
                return;
            case ast\AST_CALL:
                // `in_array($x, ['a', 'b'])` is false: $x is neither 'a' nor 'b' (also for a loose comparison)
                if ($truthy) {
                    return;
                }
                $context = self::$scan_context;
                $code_base = self::$scan_code_base;
                if (!$context || !$code_base || ConditionVisitor::getGlobalFunctionName($node, $context, $code_base) !== 'in_array') {
                    // (Not for another function named in_array() of the namespace)
                    return;
                }
                $args = $node->children['args']->children ?? [];
                $var = $args[0] ?? null;
                $array = $args[1] ?? null;
                if (!$var instanceof Node || $var->kind !== ast\AST_VAR || !\is_string($var->children['name']) || !$array instanceof Node || $array->kind !== ast\AST_ARRAY) {
                    return;
                }
                $values = [];
                foreach ($array->children as $elem) {
                    if (!$elem instanceof Node || $elem->kind !== ast\AST_ARRAY_ELEM || $elem->children['key'] !== null || ($elem->flags & ast\flags\ARRAY_ELEM_REF)) {
                        return;
                    }
                    $value = self::literalValue($elem->children['value']);
                    if ($value === false) {
                        return;
                    }
                    $values[] = $value[0];
                }
                foreach ($values as $value) {
                    $tests[] = [$var->children['name'], self::NOT_IDENTICAL, $value];
                }
                return;
        }
    }

    /**
     * @param list<array{0:string,1:int,2:int|string|bool|null}> $tests
     */
    private static function collectTestsOfBinaryOp(Node $node, bool $truthy, array &$tests): void
    {
        $left = $node->children['left'];
        $right = $node->children['right'];
        switch ($node->flags) {
            case ast\flags\BINARY_BOOL_AND:
                // Only `A && B` being true says something about both
                if ($truthy) {
                    if ($left instanceof Node) {
                        self::collectTests($left, true, $tests);
                    }
                    if ($right instanceof Node) {
                        self::collectTests($right, true, $tests);
                    }
                }
                return;
            case ast\flags\BINARY_BOOL_OR:
                // Only `A || B` being false says something about both
                if (!$truthy) {
                    if ($left instanceof Node) {
                        self::collectTests($left, false, $tests);
                    }
                    if ($right instanceof Node) {
                        self::collectTests($right, false, $tests);
                    }
                }
                return;
            case ast\flags\BINARY_IS_IDENTICAL:
            case ast\flags\BINARY_IS_NOT_IDENTICAL:
            case ast\flags\BINARY_IS_EQUAL:
            case ast\flags\BINARY_IS_NOT_EQUAL:
                break;
            default:
                return;
        }
        $value = self::literalValue($right);
        $var = $left;
        if ($value === false) {
            $value = self::literalValue($left);
            $var = $right;
        }
        if ($value === false || !$var instanceof Node || $var->kind !== ast\AST_VAR) {
            return;
        }
        $name = $var->children['name'];
        if (!\is_string($name) || $name === 'this') {
            return;
        }
        $value = $value[0];
        switch ($node->flags) {
            case ast\flags\BINARY_IS_IDENTICAL:
                $tests[] = [$name, $truthy ? self::IDENTICAL : self::NOT_IDENTICAL, $value];
                return;
            case ast\flags\BINARY_IS_NOT_IDENTICAL:
                $tests[] = [$name, $truthy ? self::NOT_IDENTICAL : self::IDENTICAL, $value];
                return;
            case ast\flags\BINARY_IS_EQUAL:
                // `$x == 'a'` being false implies `$x !== 'a'`. (Being true does not imply `$x === 'a'`)
                if (!$truthy) {
                    $tests[] = [$name, self::NOT_IDENTICAL, $value];
                }
                return;
            case ast\flags\BINARY_IS_NOT_EQUAL:
                if ($truthy) {
                    $tests[] = [$name, self::NOT_IDENTICAL, $value];
                }
                return;
        }
    }

    /**
     * @return array{0:int|string|bool|null}|false the value of a literal int, string, `true`, `false` or `null`
     */
    private static function literalValue(Node|int|string|float|null $node): array|false
    {
        if (\is_int($node) || \is_string($node)) {
            return [$node];
        }
        if ($node instanceof Node && $node->kind === ast\AST_CONST) {
            $name = $node->children['name']->children['name'] ?? null;
            if (\is_string($name)) {
                switch (\strtolower(\ltrim($name, '\\'))) {
                    case 'null':
                        return [null];
                    case 'true':
                        return [true];
                    case 'false':
                        return [false];
                }
            }
        }
        return false;
    }

    /**
     * Phan analyzes the body of a loop once, starting with the variables from before the loop.
     * The values that the loop may modify are different in the later iterations: forget their lineage,
     * and what is known about when the variables that the loop may modify or unset are defined.
     */
    public static function forgetVariablesWrittenInLoop(Context $context, Node $loop_node, CodeBase $code_base): void
    {
        if (self::$lineage === null || $context->isInGlobalScope()) {
            return;
        }
        $map = self::$loop_scans ??= new WeakMap();
        $scan = $map[$loop_node] ?? null;
        if ($scan === null) {
            $scan = VariableWriteScanner::scan($loop_node, $context, $code_base);
            $map[$loop_node] = $scan;
        }
        $scope = $context->getScope();
        $lineage = self::$lineage;
        $records = self::$records;
        if ($scan['all']) {
            // The loop may modify or unset any variable
            foreach ($scope->getVariableMap() as $variable) {
                if (isset($lineage[$variable])) {
                    $lineage[$variable]->dead = true;
                }
                if ($records !== null) {
                    unset($records[$variable]);
                }
            }
            return;
        }
        // The loop may modify the variable: forget its value.
        foreach ($scan['written'] + $scan['calls'] as $name => $_) {
            $variable = $scope->getVariableByNameOrNull((string)$name);
            if (!$variable || !isset($lineage[$variable])) {
                continue;
            }
            // (Only resolve the calls for a variable whose value is tracked)
            if (isset($scan['written'][$name]) || VariableWriteScanner::mayCallsWrite($scan['calls'][$name] ?? [], $context, $code_base)) {
                $lineage[$variable]->dead = true;
            }
        }
        // The loop may unset the variable: forget when it is defined.
        if ($records !== null) {
            foreach ($scan['unset'] as $name => $_) {
                $variable = $scope->getVariableByNameOrNull((string)$name);
                if ($variable) {
                    unset($records[$variable]);
                }
            }
        }
    }

    /**
     * Called by ContextMergeVisitor for the variable $merged that it created for the variable $name of the scopes in $scope_list.
     *
     * @param list<Scope> $scope_list
     * @param ?list<?list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}>> $branch_tests
     * for each scope of $scope_list, the tests that are true on that branch (null if unknown)
     */
    public static function recordMerge(Variable $merged, string $name, array $scope_list, ?array $branch_tests): void
    {
        $lineage = self::$lineage;
        if ($lineage === null) {
            return;
        }
        // The lineage: if each branch has the same value
        $token = null;
        foreach ($scope_list as $scope) {
            $variable = $scope->getVariableByNameOrNull($name);
            if (!$variable || !isset($lineage[$variable])) {
                $token = null;
                break;
            }
            $variable_token = $lineage[$variable];
            if ($token === null) {
                $token = $variable_token;
            } elseif ($token !== $variable_token) {
                $token = null;
                break;
            }
        }
        if ($token !== null) {
            $lineage[$merged] = $token;
        }
        $type = $merged->getUnionType();
        if (!$type->isPossiblyUndefined() || $type->isDefinitelyUndefined()) {
            return;
        }
        $records = self::$records ??= new WeakMap();
        // If the variable is not assigned on any of the branches (e.g. a merge of the branches of another `if` statement),
        // the cases in which it is undefined do not change.
        $same_cases = null;
        foreach ($scope_list as $scope) {
            $variable = $scope->getVariableByNameOrNull($name);
            $variable_cases = $variable ? ($records[$variable] ?? null) : null;
            if ($variable_cases === null || ($same_cases !== null && $same_cases !== $variable_cases)) {
                $same_cases = null;
                break;
            }
            $same_cases = $variable_cases;
        }
        if ($same_cases !== null) {
            $records[$merged] = $same_cases;
            return;
        }
        $cases = [];
        foreach ($scope_list as $i => $scope) {
            $variable = $scope->getVariableByNameOrNull($name);
            if ($variable) {
                $variable_type = $variable->getUnionType();
                if (!$variable_type->isPossiblyUndefined()) {
                    continue;
                }
                if (!$variable_type->isDefinitelyUndefined()) {
                    if (LoopCarriedVariables::isSeedType($variable_type)) {
                        return;
                    }
                    $previous_cases = $records[$variable] ?? null;
                    if ($previous_cases === null) {
                        return;
                    }
                    $tests = $branch_tests[$i] ?? [];
                    foreach ($previous_cases as $case) {
                        if ($tests) {
                            $case = self::combineTests($case, $tests);
                            if ($case === null) {
                                // This branch is impossible when the variable is undefined
                                continue;
                            }
                            if (\count($case) > self::MAX_TESTS) {
                                return;
                            }
                        }
                        if (!\in_array($case, $cases, true)) {
                            $cases[] = $case;
                        }
                    }
                    continue;
                }
            }
            // Undefined on this branch
            $tests = $branch_tests[$i] ?? null;
            if (!$tests) {
                return;
            }
            $tests = self::combineTests([], $tests);
            if ($tests === null) {
                // This branch can't be taken
                continue;
            }
            if (\count($tests) > self::MAX_TESTS) {
                return;
            }
            if (!\in_array($tests, $cases, true)) {
                $cases[] = $tests;
            }
        }
        if (!$cases || \count($cases) > self::MAX_CASES) {
            return;
        }
        $records[$merged] = $cases;
    }

    /**
     * @param list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}> $case
     * @param list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}> $tests
     * @return ?list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}> the tests of both, or null if they contradict each other
     */
    private static function combineTests(array $case, array $tests): ?array
    {
        foreach ($tests as $test) {
            foreach ($case as $other) {
                if ($other[0] !== $test[0] || $other[1] !== $test[1]) {
                    continue;
                }
                if ($other[2] === $test[2] && $other[3] === $test[3]) {
                    // A duplicate
                    continue 2;
                }
                if (self::areContradictory($test, $other) || self::areContradictory($other, $test)) {
                    return null;
                }
            }
            $case[] = $test;
        }
        return $case;
    }

    /**
     * @param array{0:string,1:LineageToken,2:int,3:int|string|bool|null} $test
     * @param array{0:string,1:LineageToken,2:int,3:int|string|bool|null} $other a test of the same value
     */
    private static function areContradictory(array $test, array $other): bool
    {
        switch ($test[2]) {
            case self::IDENTICAL:
                return !self::valuePassesTest($test[3], $other[2], $other[3]);
            case self::TRUTHY:
                return $other[2] === self::FALSEY;
        }
        return false;
    }

    /**
     * @return ?list<array{0:string,1:LineageToken}> the values of $assigned and of the variables of $cond_node,
     * if $cond_node only tests the truthiness, nullness or class of local variables
     * (null if it is anything else, or if one of those variables can't be tracked)
     */
    public static function lineageOfCondition(Node $cond_node, Node $expr_node, Variable $assigned, Context $context, CodeBase $code_base): ?array
    {
        if ($context->isInGlobalScope()) {
            return null;
        }
        $names = [];
        if (!self::collectConditionVariables($cond_node, $names)) {
            return null;
        }
        // The lineage is taken after the ternary $expr_node was evaluated:
        // decline if it may have modified a variable of the condition (e.g. `$d ? ($d = null) : null`)
        $scan = VariableWriteScanner::scan($expr_node, $context, $code_base);
        foreach ($names as $name => $_) {
            if (VariableWriteScanner::mayWrite($scan, (string)$name, $context, $code_base)) {
                return null;
            }
        }
        if (self::isUntrackable($context, $code_base, $assigned->getName())) {
            return null;
        }
        $scope = $context->getScope();
        $result = [[$assigned->getName(), self::tokenOf($assigned)]];
        foreach ($names as $name => $_) {
            $name = (string)$name;
            $variable = $scope->getVariableByNameOrNull($name);
            if (!$variable || self::isUntrackable($context, $code_base, $name) || !self::canTrack($variable, $context)) {
                return null;
            }
            $result[] = [$name, self::tokenOf($variable)];
        }
        return $result;
    }

    /**
     * @param array<string,true> $names
     * @return bool false if $node is not `$x`, `!$x`, `$x !== null`, `isset($x)`, `$x instanceof C` or `&&` of those
     */
    private static function collectConditionVariables(Node $node, array &$names): bool
    {
        switch ($node->kind) {
            case ast\AST_VAR:
                $name = $node->children['name'];
                if (!\is_string($name) || $name === 'this') {
                    return false;
                }
                $names[$name] = true;
                return true;
            case ast\AST_UNARY_OP:
                $expr = $node->children['expr'];
                return $node->flags === ast\flags\UNARY_BOOL_NOT && $expr instanceof Node && self::collectConditionVariables($expr, $names);
            case ast\AST_ISSET:
                $var = $node->children['var'];
                return $var instanceof Node && $var->kind === ast\AST_VAR && self::collectConditionVariables($var, $names);
            case ast\AST_INSTANCEOF:
                $expr = $node->children['expr'];
                $class = $node->children['class'];
                return $expr instanceof Node && $expr->kind === ast\AST_VAR && $class instanceof Node && $class->kind === ast\AST_NAME
                    && self::collectConditionVariables($expr, $names);
            case ast\AST_BINARY_OP:
                $left = $node->children['left'];
                $right = $node->children['right'];
                switch ($node->flags) {
                    case ast\flags\BINARY_BOOL_AND:
                        return $left instanceof Node && $right instanceof Node
                            && self::collectConditionVariables($left, $names) && self::collectConditionVariables($right, $names);
                    case ast\flags\BINARY_IS_NOT_IDENTICAL:
                    case ast\flags\BINARY_IS_NOT_EQUAL:
                        if (self::literalValue($right) === [null]) {
                            return $left instanceof Node && $left->kind === ast\AST_VAR && self::collectConditionVariables($left, $names);
                        }
                        if (self::literalValue($left) === [null]) {
                            return $right instanceof Node && $right->kind === ast\AST_VAR && self::collectConditionVariables($right, $names);
                        }
                        return false;
                }
                return false;
        }
        return false;
    }

    /**
     * @return LineageToken the value of $variable, for a condition expression recorded for it (see ConditionVisitor::visitVar())
     */
    public static function lineageOfAssignedVariable(Variable $variable): LineageToken
    {
        return self::tokenOf($variable);
    }

    /**
     * @return bool true if $variable still has the value $token
     */
    public static function hasLineage(Variable $variable, LineageToken $token): bool
    {
        return !$token->dead && self::$lineage !== null && (self::$lineage[$variable] ?? null) === $token;
    }

    /**
     * @param list<array{0:string,1:LineageToken}> $lineage from lineageOfCondition()
     * @return bool true if each of those variables still has the value it had
     */
    public static function isLineageOfConditionCurrent(array $lineage, Context $context): bool
    {
        $tokens = self::$lineage;
        if ($tokens === null) {
            return false;
        }
        $scope = $context->getScope();
        foreach ($lineage as [$name, $token]) {
            $variable = $scope->getVariableByNameOrNull($name);
            if (!$variable || $token->dead || ($tokens[$variable] ?? null) !== $token || !self::canTrack($variable, $context)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return bool true if the possibly undefined variable $variable is known to be defined in $context:
     * each of the cases in which it is undefined is impossible for the current types of the variables that were tested.
     */
    public static function isDefined(Variable $variable, Context $context, CodeBase $code_base): bool
    {
        $records = self::$records;
        if ($records === null) {
            return false;
        }
        $cases = $records[$variable] ?? null;
        if ($cases === null) {
            return false;
        }
        $scope = $context->getScope();
        if (self::isUntrackable($context, $code_base, null)) {
            return false;
        }
        foreach ($cases as $case) {
            if (!self::isImpossibleCase($case, $scope, $context, $code_base)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}> $case
     */
    private static function isImpossibleCase(array $case, Scope $scope, Context $context, CodeBase $code_base): bool
    {
        $by_name = [];
        foreach ($case as $test) {
            $by_name[$test[0]][] = $test;
        }
        $lineage = self::$lineage;
        if ($lineage === null) {
            return false;
        }
        foreach ($by_name as $name => $tests) {
            $variable = $scope->getVariableByNameOrNull((string)$name);
            if (!$variable || !isset($lineage[$variable]) || !self::canTrack($variable, $context) || self::isUntrackable($context, $code_base, (string)$name)) {
                continue;
            }
            $token = $lineage[$variable];
            if ($token->dead) {
                continue;
            }
            $known_tests = [];
            foreach ($tests as $test) {
                if ($test[1] === $token) {
                    $known_tests[] = $test;
                }
            }
            if ($known_tests && self::areTestsImpossible($known_tests, $variable->getUnionType())) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param non-empty-list<array{0:string,1:LineageToken,2:int,3:int|string|bool|null}> $tests
     * @return bool true if no value of $type can pass all of $tests
     */
    private static function areTestsImpossible(array $tests, UnionType $type): bool
    {
        $values = self::finiteValues($type);
        if ($values !== null) {
            foreach ($values as $value) {
                $passes_all = true;
                foreach ($tests as $test) {
                    if (!self::valuePassesTest($value, $test[2], $test[3])) {
                        $passes_all = false;
                        break;
                    }
                }
                if ($passes_all) {
                    return false;
                }
            }
            return true;
        }
        foreach ($tests as $test) {
            switch ($test[2]) {
                case self::TRUTHY:
                    if (!$type->containsTruthy()) {
                        return true;
                    }
                    break;
                case self::FALSEY:
                    if (!$type->containsFalsey()) {
                        return true;
                    }
                    break;
                case self::IDENTICAL:
                    if (!self::canBeIdentical($type, $test[3])) {
                        return true;
                    }
                    break;
            }
        }
        return false;
    }

    private static function valuePassesTest(int|string|bool|null $value, int $kind, int|string|bool|null $test_value): bool
    {
        switch ($kind) {
            case self::TRUTHY:
                return (bool)$value;
            case self::FALSEY:
                return !$value;
            case self::IDENTICAL:
                return $value === $test_value;
            default:
                return $value !== $test_value;
        }
    }

    /**
     * @return ?list<int|string|bool|null> the values of $type if it is a union of literal types (and true, false and null)
     */
    private static function finiteValues(UnionType $type): ?array
    {
        $type_set = $type->getTypeSet();
        if (!$type_set) {
            return null;
        }
        $values = [];
        foreach ($type_set as $t) {
            if ($t instanceof LiteralIntType || $t instanceof LiteralStringType) {
                $values[] = $t->getValue();
            } elseif ($t instanceof TrueType) {
                $values[] = true;
            } elseif ($t instanceof FalseType) {
                $values[] = false;
            } elseif ($t instanceof NullType) {
                $values[] = null;
            } elseif ($t instanceof BoolType) {
                $values[] = true;
                $values[] = false;
            } else {
                return null;
            }
            if ($t->isNullable()) {
                $values[] = null;
            }
        }
        return $values;
    }

    private static function canBeIdentical(UnionType $type, int|string|bool|null $value): bool
    {
        foreach ($type->getTypeSet() as $t) {
            if (self::typeCanBeIdentical($t, $value)) {
                return true;
            }
        }
        return false;
    }

    private static function typeCanBeIdentical(Type $type, int|string|bool|null $value): bool
    {
        if ($value === null && $type->isNullable()) {
            return true;
        }
        if ($type instanceof LiteralIntType || $type instanceof LiteralStringType) {
            return $type->getValue() === $value;
        }
        if ($type instanceof NullType) {
            return $value === null;
        }
        if ($type instanceof TrueType) {
            return $value === true;
        }
        if ($type instanceof FalseType) {
            return $value === false;
        }
        if ($type instanceof BoolType) {
            return \is_bool($value);
        }
        if ($type instanceof IntType) {
            if (!\is_int($value)) {
                return false;
            }
            if ($type instanceof NonZeroIntType) {
                return $value !== 0;
            }
            if ($type instanceof PositiveIntType) {
                return $value > 0;
            }
            if ($type instanceof NegativeIntType) {
                return $value < 0;
            }
            if ($type instanceof IntRangeType) {
                return $type->containsValue($value);
            }
            return true;
        }
        if ($type instanceof StringType) {
            if (!\is_string($value)) {
                return false;
            }
            if ($type instanceof NonFalsyStringType) {
                return (bool)$value;
            }
            if ($type instanceof NonEmptyStringType) {
                return $value !== '';
            }
            return true;
        }
        if ($type instanceof FloatType) {
            // (The tested values are not floats)
            return false;
        }
        if ($type instanceof ArrayType || $type instanceof ObjectType || $type->isObjectWithKnownFQSEN()) {
            return false;
        }
        return true;
    }
}

